<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateTimeImmutable;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Exception\DomainError;
use P1Bot\Domain\Levels;
use P1Bot\Domain\Lineup;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\TeamEntry;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\TeamListRepository;
use P1Bot\Repository\TeamRepository;
use P1Bot\Support\Clock;
use P1Bot\Telegram\TelegramApi;
use P1Bot\View\AnnouncementView;
use P1Bot\View\Html;

/**
	Organizer/owner private list «👥 Команды» of a tournament. Each team button opens the team
	form (TeamForm) in edit mode, «➕ Добавить команду» opens it in new mode. Renaming,
	captain change, letters and disbanding all happen inside the form.
*/
class OrganizerTeams {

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
		What the list shows, without anything tied to one viewer: its text and the team buttons.
		A closing note (the tournament no longer takes changes) goes to the end of the text.

		@return array{text: string, teams: list<array{team_id: int, text: string}>}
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

		// One chronological list: teams by their creation time, solo players by their sign-up time.
		// Entries without a time go last. Buttons keep the team order by id.
		$entries = [];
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
				$entries[] = [
					'time' => $solo->created_at->getTimestamp(),
					'order' => count($entries),
					'lines' => [$line],
				];
			}
		}
		usort($entries, static function (array $a, array $b): int {
			if (($a['time'] === null) !== ($b['time'] === null)) {
				return $a['time'] === null ? 1 : -1;
			}
			return ($a['time'] <=> $b['time']) ?: ($a['order'] <=> $b['order']);
		});
		foreach ($entries as $i => $entry) {
			if ($i > 0 || $teams === []) {
				$lines[] = '';
			}
			foreach ($entry['lines'] as $line) {
				$lines[] = $line;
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
		return ['text' => implode("\n", $lines), 'teams' => $buttons];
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

	/**
		The keyboard of a list for one viewer: a button per team (Mini App form, or the team card
		when the form is not available) and «➕ Добавить команду» when the form is.

		@param array{text: string, teams: list<array{team_id: int, text: string}>} $view
		@return list<list<array<string, mixed>>>
	*/
	public function keyboard(array $view, Player $actor, int $chat_id, int $tournament_id): array {
		$rows = [];
		foreach ($view['teams'] as $team) {
			$button = $this->form?->button($actor, $chat_id, $tournament_id, $team['team_id'], null, $team['text']);
			$rows[] = [$button ?? ['text' => $team['text'], 'callback_data' => 'tcard:' . $team['team_id']]];
		}
		$add = $this->form?->button($actor, $chat_id, $tournament_id, null, null, '➕ Добавить команду');
		if ($add !== null) {
			$rows[] = [$add];
		}
		return $rows;
	}

	/**
		Fingerprint of what the viewer sees: the text, the buttons and whether the add button is there.
		Mini App links carry a fresh token every time, so the links themselves are left out.

		@param array{text: string, teams: list<array{team_id: int, text: string}>} $view
	*/
	public function signature(array $view, Player $actor): string {
		$with_form = $this->form !== null && $this->form->isAvailable() && $actor->tg_user_id !== null;
		return sha1($view['text'] . "\n" . json_encode($view['teams'], JSON_UNESCAPED_UNICODE) . "\n" . ($with_form ? 'form' : 'cards'));
	}
}
