<?php

declare(strict_types=1);

namespace P1Bot\App;

use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Telegram\TelegramApi;
use P1Bot\View\Html;

/**
	What the private chat shows: a tournament with buttons for the player's state and the list of
	tournaments with «open» buttons (+ «➕ Создать турнир» for creators). Tournament card: psolo/punsolo/pteam, «✏️ Редактировать команду» (team form),
	«👥 Команды» (oteams), «❌ Отменить турнир» (tcancel) for author/owner. Team manage on TeamCards.
*/
class PrivateViews {

	public function __construct(
		protected TelegramApi $api,
		protected TournamentService $tournaments,
		protected TeamService $teams,
		protected Announcer $announcer,
		protected TournamentListing $listing,
		protected PrivateGroups $groups,
		protected AccessPolicy $access,
		protected ?TeamCards $team_cards = null,
		protected ?CreateTournamentForm $create_form = null,
	) {
	}

	public function setCreateForm(?CreateTournamentForm $create_form): void {
		$this->create_form = $create_form;
	}

	public function setImages(?TournamentImages $images): void {
		$this->images = $images;
	}

	protected ?TournamentImages $images = null;

	/**
		Sends the full tournament view; the last message carries the buttons.

		@return int id of the last message
	*/
	public function tournament(int $chat_id, Tournament $t, Player $player, ?int $reply_to = null): int {
		$messages = $this->announcer->infoMessages($t);
		if (count($this->groups->all()) > 1) {
			$messages[0] = '👥 Группа <b>' . Html::e($this->groups->title($t->chat_id))
				. "</b>\n\n" . $messages[0];
		}
		$message_id = 0;
		foreach ($messages as $i => $text) {
			$last = $i === count($messages) - 1;
			// The picture is the preview of the first message only.
			$options = ($last ? $this->buttons($t, $player) : []) + ($i === 0 ? $this->announcer->previewOptions($t) : []);
			$message_id = $this->api->sendMessage($chat_id, $text, $reply_to, $options);
		}
		return $message_id;
	}

	protected ?TeamForm $team_form = null;
	protected ?RoomCode $room_code = null;
	protected ?RoomCodeForm $room_form = null;

	public function setRoomCode(?RoomCode $room_code, ?RoomCodeForm $room_form): void {
		$this->room_code = $room_code;
		$this->room_form = $room_form;
	}

	public function setTeamForm(?TeamForm $form): void {
		$this->team_form = $form;
	}

	/**
		Buttons for the player's state in the tournament.

		@return array<string, mixed>
	*/
	public function buttons(Tournament $t, Player $player): array {
		return self::keyboard($this->rows($t, $player));
	}

	/**
		@return list<list<array<string, string>>>
	*/
	public function rows(Tournament $t, Player $player): array {
		if (in_array($t->status, TournamentStatus::past(), true)) {
			return [];
		}
		$can_manage = $this->access->canManageTournament($t, $player->id);
		$rows = [];
		if (in_array($t->status, TournamentStatus::active(), true)) {
			$time_locked = $this->tournaments->isRegistrationTimeLocked($t);
			// Time lock: regular players cannot change lineups; organizer/owner still can.
			if (!($time_locked && !$can_manage)) {
				// Tournament info card: only tournament-level actions. Team manage lives on team cards.
				$team = $this->teams->teamOf($t->id, $player->id);
				$chat_id = (int) $player->tg_user_id;
				if ($team !== null) {
					$text = '✏️ Редактировать команду «' . mb_substr($team->team->name, 0, 40) . '»';
					$rows[] = [$this->team_form?->button($player, $chat_id, $t->id, $team->team->id, null, $text)
						?? ['text' => $text, 'callback_data' => 'tcard:' . $team->team->id]];
				} elseif (($placement = $this->tournaments->lineup($t->id)->placementOf($player->id)) !== null) {
					$rows[] = [['text' => '❌ Отписаться', 'callback_data' => 'punsolo:' . $t->id]];
				} elseif ($this->tournaments->isUserRegistrationOpen($t)) {
					$rows[] = [$this->team_form?->button($player, $chat_id, $t->id, null)
						?? ['text' => TeamForm::NEW_BUTTON, 'callback_data' => 'pteam:' . $t->id]];
					$rows[] = [['text' => '🙋 Участвовать соло', 'callback_data' => 'psolo:' . $t->id]];
				}
			}
			if (
				$can_manage
				&& in_array($t->status, [TournamentStatus::REGISTRATION, TournamentStatus::CLOSED], true)
			) {
				$rows[] = [['text' => '👥 Команды', 'callback_data' => 'oteams:' . $t->id]];
			}
		}
		if ($can_manage) {
			// «🔑 Отправить код»: a Mini App button in the sending window, a plain one before it (alert).
			if ($this->room_code !== null && in_array($t->status, TournamentStatus::active(), true)) {
				$window = $this->room_code->window($t);
				$room = $window === RoomCode::OPEN ? $this->room_form?->button($player, (int) $player->tg_user_id, $t->id) : null;
				$rows[] = [$room ?? ['text' => RoomCode::BUTTON, 'callback_data' => 'rcode:' . $t->id]];
			}
			if ($t->status !== TournamentStatus::DRAFT && in_array($t->status, CreateTournamentForm::EDITABLE, true)) {
				$edit = $this->create_form?->editButton($t, (int) $player->tg_user_id, $player->id);
				if ($edit !== null) {
					$rows[] = [$edit];
				}
			}
			$rows[] = [['text' => '❌ Отменить турнир', 'callback_data' => 'tcancel:' . $t->id]];
		}
		return $rows;
	}

	/**
		The list of all groups' tournaments with «open» buttons; $intro goes first (greeting).
		One active tournament and nothing else in the list: the full card (same as /tournaments N).

		@return int id of the last message
	*/
	public function list(int $chat_id, Player $player, bool $is_super, string $intro = '', ?int $reply_to = null): int {
		$groups = $this->groups->all();
		$listed = $this->listing->privateTournaments($groups, $player->id, $is_super);
		$single = TournamentListing::soleActive($listed);
		if ($single !== null) {
			if ($intro !== '') {
				$this->api->sendMessage($chat_id, $intro, $reply_to);
			}
			return $this->tournament($chat_id, $single, $player, $reply_to);
		}
		$messages = $this->listing->privateMessages($groups, $player->id, $is_super);
		if ($messages === []) {
			$messages = [($intro !== '' ? $intro . "\n\n" : '') . 'Сейчас активных турниров нет. Как только появятся — анонс будет в группе.'];
		} elseif ($intro !== '') {
			array_unshift($messages, $intro);
		}
		$buttons = TournamentListing::openButtons($listed, $groups);
		if ($this->create_form !== null) {
			// «➕ Создать турнир» opens the Mini App form; only for those who may create.
			$buttons = $this->create_form->appendListButton($buttons, $player, true);
		}
		$message_id = 0;
		foreach ($messages as $i => $text) {
			$last = $i === count($messages) - 1;
			$message_id = $this->api->sendMessage($chat_id, $text, $reply_to, $last ? $buttons : []);
		}
		return $message_id;
	}

	/**
		@param list<list<array<string, string>>> $rows
		@return array<string, mixed>
	*/
	public static function keyboard(array $rows): array {
		return $rows === [] ? [] : ['reply_markup' => ['inline_keyboard' => $rows]];
	}
}
