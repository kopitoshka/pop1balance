<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateTimeImmutable;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Exception\DomainError;
use P1Bot\Domain\Exception\NotFound;
use P1Bot\Domain\Levels;
use P1Bot\Domain\Lineup;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\SoloPlayer;
use P1Bot\Domain\Model\TeamEntry;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\SoloPlayerRepository;
use P1Bot\Repository\TeamListRepository;
use P1Bot\Repository\TeamRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\TelegramError;
use P1Bot\View\AnnouncementView;
use P1Bot\View\DeepLink;
use P1Bot\View\Html;
use P1Bot\View\Messages;
use Throwable;

/**
	Organizer/owner private list «👥 Команды» of a tournament. Each team button opens the team
	form (TeamForm) in edit mode, «➕ Добавить команду» opens it in new mode. Renaming,
	captain change, letters and disbanding all happen inside the form.
*/
class OrganizerTeams {
	/**
		Telegram allows 100 buttons in one inline keyboard.
	*/
	public const MAX_BUTTONS = 100;
	public const SOLO_PER_ROW = 3;


	public function __construct(
		protected TelegramApi $api,
		protected TournamentService $tournaments,
		protected TeamService $teams,
		protected TeamRepository $team_repo,
		protected AccessPolicy $access,
		protected PlayerRepository $players,
		protected ?TeamForm $form = null,
		protected ?TeamListRepository $lists = null,
		protected ?Clock $clock = null,
		protected ?TelegramApi $screen_api = null,
		protected ?SoloPlayerRepository $solos = null,
		protected ?Logger $logger = null,
		protected string $bot_username = '',
	) {
	}

	public function setForm(?TeamForm $form): void {
		$this->form = $form;
	}

	protected function membersLine(TeamEntry $entry): string {
		$captain = [];
		$others = [];
		foreach ($entry->members as $member) {
			$player = $this->players->find($member->player_id);
			$label = $player !== null ? $player->lineupLabel() : ('#' . $member->player_id);
			if ($member->player_id === $entry->team->captain_id) {
				$captain[] = '👑 ' . $label;
			} else {
				$others[] = $label;
			}
		}
		return implode(', ', array_merge($captain, $others));
	}

	protected function soloLabel(int $player_id): string {
		$player = $this->players->find($player_id);
		return $player !== null ? $player->lineupLabel() : ('#' . $player_id);
	}

	/**
		«12.12 18:40» in Moscow time, the zone of every date the bot shows.
	*/
	protected static function timeLabel(?DateTimeImmutable $time): string {
		if ($time === null) {
			return '';
		}
		return DateTimeImmutable::createFromInterface($time)->setTimezone(MoscowTime::zone())->format('d.m H:i');
	}

	public function canManage(Tournament $t, Player $actor): bool {
		return in_array($t->status, [TournamentStatus::REGISTRATION, TournamentStatus::CLOSED], true)
			&& $this->access->canManageTournament($t, $actor->id);
	}

	/**
		Sends the list and makes that message the user's tracked list, the only one kept up to date.
	*/
	public function sendList(int $chat_id, Tournament $t, Player $actor, ?int $reply_to = null): void {
		if (!$this->canManage($t, $actor)) {
			throw new DomainError('Команды турнира правит только организатор или главный админ.');
		}
		$view = $this->view($t);
		$message_id = $this->api->sendMessage(
			$chat_id,
			$view['text'],
			$reply_to,
			['reply_markup' => ['inline_keyboard' => $this->keyboard($view, $actor, $chat_id, $t->id)]],
		);
		if ($this->lists !== null && $this->clock !== null && $message_id > 0) {
			$this->lists->replace($actor->id, $t->id, $chat_id, $message_id, $this->signature($view, $actor), $this->clock->now());
		}
	}

	/**
		What the list shows, without anything tied to one viewer: its text, the team buttons and the
		solo player buttons.
		A closing note (the tournament no longer takes changes) goes to the end of the text.

		@return array{text: string, teams: list<array{team_id: int, text: string}>, solos: list<array{player_id: int, text: string}>, room: string}
	*/
	public function view(Tournament $t, ?string $note = null): array {
		$lineup = $this->tournaments->lineup($t->id);
		$teams = $this->team_repo->listByTournament($t->id);
		$lines = ['👥 <b>Команды</b> · ' . Html::e($t->title) . ' · №' . $t->id];
		$buttons = [];
		if ($teams === []) {
			$lines[] = '';
			$lines[] = 'Пока нет ни одной команды.';
		}

		// Two blocks: teams by creation time, then solo players by sign-up time, each oldest first.
		// Entries without a time go last. Team buttons keep the team order by id.
		$entries = [];
		$solo_entries = [];
		foreach ($teams as $team) {
			$entry = $this->teams->get($team->id);
			$place = $lineup->placementOf($team->captain_id) ?? 'forming';
			// A full team in the main lineup shows its count, like a team that is not full yet.
			$status = $place === 'reserve' ? 'запас' : $entry->size() . '/' . $t->team_size;
			$points = $this->teams->pointsOf($entry);
			$limit = $t->hasLevelLimit() ? $t->max_points : null;
			$over = $limit !== null && $points > $limit;
			$letter = $team->letter ?? '?';
			if ($place === 'forming') {
				// Not full yet: only the count, without the word «собирается».
				$status = $entry->size() . '/' . $t->team_size;
			}
			// The time a team was created, whether or not it is full yet.
			$when = $team->created_at;
			$head = sprintf(
				'%s. %s · %s · %s',
				$letter,
				Html::e($team->name),
				Html::e($status),
				Html::e(AnnouncementView::pointsLabel($points, $limit, $over)),
			);
			if ($when !== null) {
				$head .= ' · ' . self::timeLabel($when);
			}
			$entries[] = [
				'time' => $when?->getTimestamp(),
				'order' => count($entries),
				'lines' => [$head, $this->membersLine($entry)],
			];
			$btn = $letter . '. 🛡 ' . $team->name . ' · ' . $entry->size() . '/' . $t->team_size;
			if ($over) {
				$btn .= ' ⚠️';
			}
			$buttons[] = ['team_id' => $team->id, 'text' => mb_substr($btn, 0, 64)];
		}
		foreach ([[$lineup->main_solo, false], [$lineup->reserve_solo, true]] as [$solos, $reserve]) {
			foreach ($solos as $solo) {
				$line = '🙋 ' . $this->soloLabel($solo->player_id);
				if ($reserve) {
					$line .= ' · запас';
				}
				// The live level used for team points; an unrated player counts as the default level.
				$line .= ' · lvl.' . Levels::format($this->teams->liveLevel($solo->player_id));
				$line .= ' · ' . self::timeLabel($solo->created_at);
				$solo_player = $this->players->find($solo->player_id);
				$solo_entries[] = [
					'time' => $solo->created_at->getTimestamp(),
					'order' => count($solo_entries),
					'lines' => [$line],
					'solo' => [
						'player_id' => $solo->player_id,
						'text' => mb_substr('🙋 ' . ($solo_player !== null ? $solo_player->name() : '#' . $solo->player_id), 0, 64),
					],
				];
			}
		}
		$by_time = static function (array $a, array $b): int {
			if (($a['time'] === null) !== ($b['time'] === null)) {
				return $a['time'] === null ? 1 : -1;
			}
			return ($a['time'] <=> $b['time']) ?: ($a['order'] <=> $b['order']);
		};
		usort($entries, $by_time);
		usort($solo_entries, $by_time);
		foreach ($entries as $i => $entry) {
			if ($i > 0 || $teams === []) {
				$lines[] = '';
			}
			foreach ($entry['lines'] as $line) {
				$lines[] = $line;
			}
		}
		if ($solo_entries !== []) {
			$lines[] = '';
			$lines[] = '🙋 <b>Соло игроки:</b>';
			foreach ($solo_entries as $entry) {
				foreach ($entry['lines'] as $line) {
					$lines[] = $line;
				}
			}
		}

		// Solo buttons follow the text order (chronological).
		$solo_buttons = [];
		foreach ($solo_entries as $entry) {
			if (isset($entry['solo'])) {
				$solo_buttons[] = $entry['solo'];
			}
		}

		foreach ($this->totalsLines($t, $lineup, $teams === []) as $i => $line) {
			if ($i === 0) {
				$lines[] = '';
			}
			$lines[] = $line;
		}
		if ($note !== null) {
			$lines[] = '';
			$lines[] = Html::e($note);
		}
		return [
			'text' => implode("\n", $lines),
			'teams' => $buttons,
			'solos' => $solo_buttons,
			'room' => $this->room_code?->window($t) ?? RoomCode::OVER,
		];
	}

	/**
		Totals under the list, from the same lineup that decides «запас» and the counts shown above:
		 - full / not full teams: all teams of the tournament, запас teams included (they are full);
		   left out when team_size is 1;
		 - «Записано игроков: N из M»: N = everyone signed up or added: members of all teams (full,
		   not full, запас) + all solo players (main and запас). N may be above M;
		 - «Соло игроков»: all solo players, main and запас.
		Empty when the tournament has no teams and no solo players.

		@return list<string>
	*/
	protected function totalsLines(Tournament $t, Lineup $lineup, bool $no_teams): array {
		if ($no_teams && $lineup->main_solo === [] && $lineup->reserve_solo === []) {
			return [];
		}
		$lines = [];
		if ($t->team_size > 1) {
			$full = 0;
			$not_full = 0;
			foreach ($this->team_repo->listByTournament($t->id) as $team) {
				if ($this->teams->get($team->id)->size() >= $t->team_size) {
					$full++;
				} else {
					$not_full++;
				}
			}
			$lines[] = 'Записано полных команд: ' . $full;
			$lines[] = 'Записано неполных команд: ' . $not_full;
		}
		$lines[] = sprintf('Записано игроков: %d из %d', $this->signedUpPlayers($t, $lineup), $t->max_players);
		$lines[] = 'Соло игроков: ' . (count($lineup->main_solo) + count($lineup->reserve_solo));
		return $lines;
	}

	/**
		Everyone in the tournament: members of every team plus every solo player.
	*/
	protected function signedUpPlayers(Tournament $t, Lineup $lineup): int {
		$n = count($lineup->main_solo) + count($lineup->reserve_solo);
		foreach ($this->team_repo->listByTournament($t->id) as $team) {
			$n += $this->teams->get($team->id)->size();
		}
		return $n;
	}

	protected ?SoloForm $solo_form = null;
	protected ?RoomCode $room_code = null;
	protected ?RoomCodeForm $room_form = null;

	public function setRoomCode(RoomCode $room_code, RoomCodeForm $room_form): void {
		$this->room_code = $room_code;
		$this->room_form = $room_form;
	}

	public function setSoloForm(SoloForm $solo_form): void {
		$this->solo_form = $solo_form;
	}

	/**
		The keyboard of a list for one viewer: a button per team (Mini App form, or the team card
		when the form is not available), then one button per solo player, 3 per row (Mini App popup,
		or the inline solo card when the form is not available), and
		«➕ Добавить команду» last when the form is.

		Telegram allows 100 buttons in a keyboard. When there are more solo players than fit, only the
		first ones (in text order) get a button; the text still lists them all.

		@param array{text: string, teams: list<array{team_id: int, text: string}>, solos: list<array{player_id: int, text: string}>, room: string} $view
		@return list<list<array<string, mixed>>>
	*/
	public function keyboard(array $view, Player $actor, int $chat_id, int $tournament_id): array {
		$rows = [];
		foreach ($view['teams'] as $team) {
			$button = $this->form?->button($actor, $chat_id, $tournament_id, $team['team_id'], null, $team['text']);
			$rows[] = [$button ?? ['text' => $team['text'], 'callback_data' => 'tcard:' . $team['team_id']]];
		}
		$add = $this->form?->button($actor, $chat_id, $tournament_id, null, null, '➕ Добавить команду');
		$room_button = $this->roomButton($view['room'] ?? RoomCode::OVER, $actor, $chat_id, $tournament_id);
		$free = self::MAX_BUTTONS - count($rows) - ($add !== null ? 1 : 0) - ($room_button !== null ? 1 : 0);
		$solo_row = [];
		foreach (array_slice($view['solos'], 0, max(0, $free)) as $solo) {
			$button = $this->solo_form?->button($actor, $chat_id, $tournament_id, $solo['player_id'], $solo['text']);
			$solo_row[] = $button ?? ['text' => $solo['text'], 'callback_data' => 'osolo:' . $tournament_id . ':' . $solo['player_id']];
			if (count($solo_row) === self::SOLO_PER_ROW) {
				$rows[] = $solo_row;
				$solo_row = [];
			}
		}
		if ($solo_row !== []) {
			$rows[] = $solo_row;
		}
		if ($room_button !== null) {
			$rows[] = [$room_button];
		}
		if ($add !== null) {
			$rows[] = [$add];
		}
		return $rows;
	}

	/**
		«🔑 Отправить код»: a Mini App button while the sending window is open, a plain button before
		it (it answers with the alert), none when the tournament is over.

		@return array<string, mixed>|null
	*/
	protected function roomButton(string $window, Player $actor, int $chat_id, int $tournament_id): ?array {
		if ($this->room_code === null || $window === RoomCode::OVER) {
			return null;
		}
		if ($window === RoomCode::OPEN) {
			$button = $this->room_form?->button($actor, $chat_id, $tournament_id);
			if ($button !== null) {
				return $button;
			}
		}
		return ['text' => RoomCode::BUTTON, 'callback_data' => 'rcode:' . $tournament_id];
	}

	/**
		Fingerprint of what the viewer sees: the text, the team and solo buttons and whether the add
		button is there.
		Mini App links carry a fresh token every time, so the links themselves are left out.

		@param array{text: string, teams: list<array{team_id: int, text: string}>, solos: list<array{player_id: int, text: string}>, room: string} $view
	*/
	public function signature(array $view, Player $actor): string {
		$with_form = $this->form !== null && $this->form->isAvailable() && $actor->tg_user_id !== null;
		return sha1($view['text'] . "\n" . json_encode([$view['teams'], $view['solos']], JSON_UNESCAPED_UNICODE) . "\n" . ($with_form ? 'form' : 'cards') . "\n" . ($view['room'] ?? ''));
	}

	/**
		The tracked list message of this user, if the pressed message is it.
	*/
	protected function trackedHere(Player $actor, int $chat_id, ?int $message_id): ?array {
		if ($this->lists === null || $message_id === null) {
			return null;
		}
		$row = $this->lists->find($actor->id);
		if ($row === null || $row['chat_id'] !== $chat_id || $row['message_id'] !== $message_id) {
			return null;
		}
		return $row;
	}

	/**
		Edits the pressed message. When it is the user's tracked list, the edit does not stop the
		tracking, and the message remembers which screen it shows now.
	*/
	protected function showScreen(
		Player $actor,
		int $chat_id,
		?int $message_id,
		string $text,
		array $rows,
		string $screen,
	): void {
		$tracked = $this->trackedHere($actor, $chat_id, $message_id);
		$options = ['reply_markup' => ['inline_keyboard' => $rows]];
		if ($message_id === null) {
			$this->api->sendMessage($chat_id, $text, null, $options);
			return;
		}
		$api = $tracked !== null && $this->screen_api !== null ? $this->screen_api : $this->api;
		try {
			$api->editMessageText($chat_id, $message_id, $text, $options);
		} catch (TelegramError $e) {
			if (!$e->isNotModified()) {
				throw $e;
			}
		}
		if ($tracked !== null && $this->lists !== null) {
			$this->lists->setScreen($actor->id, $chat_id, $message_id, $screen);
		}
	}

	/**
		«◀️ К списку»: the pressed message shows the list again and is tracked as the user's list.
	*/
	public function showListInPlace(int $chat_id, ?int $message_id, Tournament $t, Player $actor): void {
		if (!$this->canManage($t, $actor)) {
			throw new DomainError('Команды турнира правит только организатор или главный админ.');
		}
		$view = $this->view($t);
		$rows = $this->keyboard($view, $actor, $chat_id, $t->id);
		if ($message_id === null || $this->lists === null || $this->clock === null) {
			$this->sendList($chat_id, $t, $actor, $message_id);
			return;
		}
		$api = $this->screen_api ?? $this->api;
		try {
			$api->editMessageText($chat_id, $message_id, $view['text'], ['reply_markup' => ['inline_keyboard' => $rows]]);
		} catch (TelegramError $e) {
			if (!$e->isNotModified()) {
				throw $e;
			}
		}
		$this->lists->replace($actor->id, $t->id, $chat_id, $message_id, $this->signature($view, $actor), $this->clock->now());
	}

	/**
		The solo player of this tournament, or null when they are not solo there any more.
	*/
	protected function soloOf(Tournament $t, int $player_id): ?SoloPlayer {
		return $this->solos?->find($t->id, $player_id);
	}

	protected function assertManager(Tournament $t, Player $actor): void {
		if (!$this->canManage($t, $actor)) {
			throw new DomainError('Соло игроков турнира правит только организатор или главный админ.');
		}
	}

	/**
		Solo card: who, level, sign-up time, main or запас, and the tournament.
	*/
	public function showSoloCard(int $chat_id, ?int $message_id, Tournament $t, int $player_id, Player $actor): bool {
		$this->assertManager($t, $actor);
		$solo = $this->soloOf($t, $player_id);
		if ($solo === null) {
			return false;
		}
		$player = $this->players->find($player_id);
		$level = $this->teams->liveLevel($player_id);
		$who = $player !== null ? Html::e($player->name()) : '#' . $player_id;
		if ($player !== null && $player->hasIgn() && $player->username !== null && $player->username !== '') {
			$who .= ' (' . $player->link('@' . Html::e($player->username)) . ')';
		} elseif ($player !== null) {
			$who = $player->lineupLabel();
		}
		$lines = [
			'🙋 ' . $who . ' · lvl.' . Html::e(Levels::format($level)) . ' · ' . Html::e(Levels::name($level)),
			'',
		];
		if ($solo->created_at !== null) {
			$lines[] = 'Записался: ' . DateTimeImmutable::createFromInterface($solo->created_at)
				->setTimezone(MoscowTime::zone())->format('d.m H:i') . ' МСК';
		}
		$lineup = $this->tournaments->lineup($t->id);
		$manual = $lineup->isManualReserve($player_id);
		$reserve = $lineup->placementOf($player_id) === 'reserve';
		$lines[] = 'Статус: ' . ($manual ? 'запас (отмечен вручную)' : ($reserve ? 'запас' : 'в основе'));
		$lines[] = '';
		$lines[] = '🏆 ' . Html::e($t->title) . ' · №' . $t->id;
		$this->showScreen($actor, $chat_id, $message_id, implode("\n", $lines), [
			[[
				'text' => ($manual ? '☑️' : '⬜') . ' Запасной',
				'callback_data' => 'osoloresv:' . $t->id . ':' . $player_id . ':' . ($manual ? '0' : '1'),
			]],
			[['text' => '❌ Удалить из турнира', 'callback_data' => 'osolodel:' . $t->id . ':' . $player_id]],
			[['text' => '◀️ К списку', 'callback_data' => 'olist:' . $t->id]],
		], 'solo');
		return true;
	}

	/**
		The «Запасной» button of the solo card: sets or clears the mark, then shows the card again.

		@return bool false when the player is not solo any more
	*/
	public function setSoloReserve(
		int $chat_id,
		?int $message_id,
		Tournament $t,
		int $player_id,
		Player $actor,
		bool $reserve,
	): bool {
		$this->assertManager($t, $actor);
		try {
			$this->teams->setSoloReserveByOrganizer($actor->id, $t->id, $player_id, $reserve);
		} catch (NotFound $e) {
			return false;
		}
		$this->logger?->info(sprintf(
			'organizer %d %s solo player %d reserve mark in tournament %d',
			$actor->id,
			$reserve ? 'set' : 'cleared',
			$player_id,
			$t->id,
		));
		return $this->showSoloCard($chat_id, $message_id, $t, $player_id, $actor);
	}

	/**
		Confirmation of solo removal. The admin chooses whether to tell the player: a checkbox,
		off by default, whose state is carried in callback_data. No checkbox for a player without a
		linked Telegram account, who cannot get a DM.
	*/
	public function showSoloRemoveConfirm(
		int $chat_id,
		?int $message_id,
		Tournament $t,
		int $player_id,
		Player $actor,
		bool $notify = false,
	): bool {
		$this->assertManager($t, $actor);
		if ($this->soloOf($t, $player_id) === null) {
			return false;
		}
		$player = $this->players->find($player_id);
		$name = $player !== null ? $player->name() : '#' . $player_id;
		$text = 'Удалить ' . Html::e($name) . ' из турнира «' . Html::e($t->title) . '»?';
		$linked = $player !== null && $player->tg_user_id !== null;
		$notify = $notify && $linked;
		$flag = $notify ? '1' : '0';
		$rows = [];
		if ($linked) {
			$rows[] = [[
				'text' => $notify ? '☑️ Сообщить игроку об удалении' : '⬜ Сообщить игроку об удалении',
				'callback_data' => 'osolodel:' . $t->id . ':' . $player_id . ':' . ($notify ? '0' : '1'),
			]];
		}
		$rows[] = [
			['text' => 'Да, удалить', 'callback_data' => 'osoloyes:' . $t->id . ':' . $player_id . ':' . $flag],
			['text' => 'Отмена', 'callback_data' => 'osolo:' . $t->id . ':' . $player_id],
		];
		$this->showScreen($actor, $chat_id, $message_id, $text, $rows, 'solo');
		return true;
	}

	/**
		Removes the solo player (permission and lineup rules in TeamService), tells them by DM when
		the admin asked for it and they can receive it, and shows the list again in the same message.

		@return bool false when the player is not solo any more
	*/
	public function removeSolo(
		int $chat_id,
		?int $message_id,
		Tournament $t,
		int $player_id,
		Player $actor,
		bool $notify = false,
	): bool {
		$this->assertManager($t, $actor);
		try {
			$this->teams->removeSoloByOrganizer($actor->id, $t->id, $player_id);
		} catch (NotFound $e) {
			return false;
		}
		$this->logger?->info(sprintf(
			'organizer %d removed solo player %d from tournament %d',
			$actor->id,
			$player_id,
			$t->id,
		));
		if ($notify) {
			$this->dmRemovedSolo($t, $player_id);
		}
		$this->showListInPlace($chat_id, $message_id, $this->tournaments->get($t->id), $actor);
		return true;
	}

	/**
		«Организатор убрал тебя из турнира …» to the removed player, only if they can get DMs.
		Never throws.
	*/
	protected function dmRemovedSolo(Tournament $t, int $player_id): void {
		try {
			$player = $this->players->find($player_id);
			if ($player === null || $player->tg_user_id === null || !$this->players->dmOk($player_id)) {
				return;
			}
			$this->api->sendMessage(
				$player->tg_user_id,
				'Организатор убрал тебя из турнира «' . Html::e($t->title) . '».',
				null,
				DeepLink::button(Messages::GROUP_REDIRECT_BUTTON, DeepLink::tournament($this->bot_username, $t->id)),
			);
		} catch (Throwable $e) {
			$this->logger?->exception($e, sprintf('solo removed DM to player %d (tournament %d)', $player_id, $t->id));
		}
	}
}
