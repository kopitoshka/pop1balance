<?php

declare(strict_types=1);

namespace P1Bot\App;

use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\RoomCodeRepository;
use P1Bot\Repository\TeamRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Support\RuPlural;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\TelegramError;
use P1Bot\View\Html;
use Throwable;

/**
	The room code of a tournament: when it may be sent, who gets it, the texts, the queue.

	The organizer (anyone who manages the tournament) sends a 6-character code. Everyone in the
	tournament gets it by DM: members of every team (full or not, запас too) and every solo player
	(main, запас and marked «Запасной»), each once. Players who are запас get one more line.
	People without a Telegram account, or who never started the bot, cannot get it and are listed
	for the organizer.

	Sending is a queue (room_code_deliveries). RoomCode::send() only fills it and answers at once;
	process() sends in batches of $batch_size with a pause so a batch takes at least $batch_pause_ms
	(Telegram allows about 30 messages a second), within a time budget. bin/cron.php calls
	processPending() every minute for whatever is left, so a long send never has to fit into one
	request. When the last recipient is done the sender gets a report by DM.
*/
class RoomCode {
	public const OPEN = 'open';
	public const EARLY = 'early';
	public const OVER = 'over';

	public const BUTTON = '🔑 Отправить код';
	public const EARLY_TEXT = 'Код можно отправить не раньше чем за %s до начала.';
	public const OVER_TEXT = 'Турнир уже завершён или отменён, код отправить нельзя.';
	public const DRAFT_TEXT = 'Турнир ещё не опубликован, код отправить нельзя.';
	public const INVALID_TEXT = 'Код комнаты — ровно 6 символов: латинские буквы и цифры.';
	public const RESERVE_TEXT = 'Вы являетесь запасным. Ожидайте отдельного приглашения организатора.';
	public const TIME_BUDGET_SECONDS = 45;

	public function __construct(
		protected RoomCodeRepository $sends,
		protected PlayerRepository $players,
		protected TeamRepository $team_repo,
		protected TeamService $teams,
		protected TournamentService $tournaments,
		protected AccessPolicy $access,
		protected TelegramApi $api,
		protected Clock $clock,
		protected Logger $logger,
		protected string $bot_username,
		protected int $before_minutes = 60,
		protected int $batch_size = 25,
		protected int $batch_pause_ms = 1000,
	) {
		$this->before_minutes = max(0, $this->before_minutes);
		$this->batch_size = max(1, $this->batch_size);
	}

	/**
		Who may send the code: whoever manages the tournament (organizer, owner, superadmin).
	*/
	public function canSend(Tournament $t, Player $actor): bool {
		return $this->access->canManageTournament($t, $actor->id);
	}

	/**
		Where the tournament is for sending: from «before» minutes ahead of the start until it is
		finished or cancelled. A draft is not published yet, so it counts as «early».
	*/
	public function window(Tournament $t): string {
		if (in_array($t->status, TournamentStatus::past(), true)) {
			return self::OVER;
		}
		if ($t->status === TournamentStatus::DRAFT) {
			return self::EARLY;
		}
		return $this->clock->now() >= $t->starts_at->modify('-' . $this->before_minutes . ' minutes') ? self::OPEN : self::EARLY;
	}

	/**
		The alert or popup error for a window that is not open; null when it is open.
	*/
	public function windowError(Tournament $t): ?string {
		$window = $this->window($t);
		if ($window === self::OPEN) {
			return null;
		}
		if ($window === self::OVER) {
			return self::OVER_TEXT;
		}
		if ($t->status === TournamentStatus::DRAFT) {
			return self::DRAFT_TEXT;
		}
		return sprintf(self::EARLY_TEXT, $this->beforeLabel());
	}

	/**
		«часа» for 60 minutes, otherwise «N минут».
	*/
	public function beforeLabel(): string {
		if ($this->before_minutes === 60) {
			return 'час';
		}
		if ($this->before_minutes % 60 === 0 && $this->before_minutes > 0) {
			$hours = intdiv($this->before_minutes, 60);
			return $hours . ' ' . RuPlural::choose($hours, ['час', 'часа', 'часов']);
		}
		return $this->before_minutes . ' ' . RuPlural::choose($this->before_minutes, ['минуту', 'минуты', 'минут']);
	}

	/**
		Trimmed, upper case; null when it is not exactly 6 of A–Z and 0–9.
	*/
	public static function normalize(string $code): ?string {
		$code = mb_strtoupper(trim($code));
		return preg_match('/^[A-Z0-9]{6}$/D', $code) === 1 ? $code : null;
	}

	/**
		Whether a code was already sent for this tournament (the next one is «обновлён»).
	*/
	public function sentBefore(Tournament $t): bool {
		return $this->sends->hasSent($t->id);
	}

	/**
		Everyone who gets the code, once: player_id => is запас.

		@return array<int, bool>
	*/
	public function recipients(Tournament $t): array {
		$lineup = $this->tournaments->lineup($t->id);
		$ids = [];
		foreach ($this->team_repo->listByTournament($t->id) as $team) {
			foreach ($this->teams->get($team->id)->members as $member) {
				$ids[$member->player_id] = true;
			}
		}
		foreach (array_merge($lineup->main_solo, $lineup->reserve_solo) as $solo) {
			$ids[$solo->player_id] = true;
		}
		$out = [];
		foreach (array_keys($ids) as $player_id) {
			$out[$player_id] = $lineup->placementOf($player_id) === 'reserve';
		}
		return $out;
	}

	/**
		Queues the code for everyone in the tournament. The caller checks the permission.

		@return array{send_id: int, total: int, repeat: bool}
	*/
	public function send(Player $actor, Tournament $t, string $code): array {
		$recipients = $this->recipients($t);
		$repeat = $this->sentBefore($t);
		$send_id = $this->sends->create($t->id, $actor->id, $code, $repeat, $recipients, $this->clock->now());
		$this->logger->info(sprintf(
			'room code: player %d sent %s for tournament %d (%s), %d recipient(s), send %d',
			$actor->id,
			$code,
			$t->id,
			$repeat ? 'repeat' : 'first',
			count($recipients),
			$send_id,
		));
		return ['send_id' => $send_id, 'total' => count($recipients), 'repeat' => $repeat];
	}

	/**
		The DM for one recipient (HTML).
	*/
	public function text(Tournament $t, string $code, bool $repeat, bool $reserve): string {
		$title = Html::e($t->title);
		$organizer = $this->players->find($t->organizer_id);
		$lines = [
			$repeat
				? sprintf('🔔 Код комнаты турнира «%s» №%d обновлён!', $title, $t->id)
				: sprintf('🔔 Комната турнира «%s» №%d открыта!', $title, $t->id),
			'Код комнаты: <code>' . Html::e($code) . '</code>',
			'Организатор: ' . Html::e($organizer !== null ? $organizer->plainLabel() : '—'),
			'Старт в ' . MoscowTime::format($t->starts_at, 'H:i') . '. Удачи!',
		];
		if ($reserve) {
			$lines[] = '';
			$lines[] = self::RESERVE_TEXT;
		}
		return implode("\n", $lines);
	}

	/**
		Sends what is queued for every unfinished send (cron, and after a Mini App request).
	*/
	public function processPending(): int {
		$sent = 0;
		$deadline = time() + self::TIME_BUDGET_SECONDS;
		foreach ($this->sends->unfinished() as $send_id) {
			$sent += $this->process($send_id, $deadline);
		}
		return $sent;
	}

	/**
		Delivers the queue of one send in batches until it is empty or the deadline (a unix time)
		comes; then, if nobody is left, reports to the sender.

		@return int messages sent in this run
	*/
	public function process(int $send_id, ?int $deadline = null): int {
		$send = $this->sends->find($send_id);
		if ($send === null || $send['status'] !== RoomCodeRepository::QUEUED) {
			return 0;
		}
		$t = $this->tournaments->get((int) $send['tournament_id']);
		$sent = 0;
		$wait = false;
		while (true) {
			$batch_start = microtime(true);
			$batch = $this->sends->claim($send_id, $this->batch_size, $this->clock->now());
			if ($batch === []) {
				break;
			}
			foreach ($batch as $item) {
				if (!$this->deliver($send, $t, $item['player_id'], $item['is_reserve'])) {
					// Telegram asked to wait: the rest stays queued for the next run.
					$this->sends->release($send_id, $item['player_id']);
					$wait = true;
					continue;
				}
				$sent++;
			}
			if ($wait || ($deadline !== null && time() >= $deadline)) {
				break;
			}
			$elapsed_ms = (int) ((microtime(true) - $batch_start) * 1000);
			if ($this->batch_pause_ms > $elapsed_ms) {
				usleep(($this->batch_pause_ms - $elapsed_ms) * 1000);
			}
		}
		if ($this->sends->remaining($send_id) === 0 && $this->sends->finish($send_id, $this->clock->now())) {
			$this->report($send_id, $t);
		}
		return $sent;
	}

	/**
		@param array<string, mixed> $send
		@return bool false when Telegram asked to wait (nothing was recorded for this player)
	*/
	protected function deliver(array $send, Tournament $t, int $player_id, bool $reserve): bool {
		$now = $this->clock->now();
		$player = $this->players->find($player_id);
		if ($player === null || $player->tg_user_id === null) {
			$this->sends->mark((int) $send['id'], $player_id, false, 'нет аккаунта Telegram', $now);
			return true;
		}
		if (!$this->players->dmOk($player_id)) {
			$this->sends->mark((int) $send['id'], $player_id, false, 'не запускал бота', $now);
			return true;
		}
		try {
			$this->api->sendMessage(
				$player->tg_user_id,
				$this->text($t, (string) $send['code'], (int) $send['is_repeat'] === 1, $reserve),
			);
		} catch (TelegramError $e) {
			$wait = $e->retryAfter();
			if ($e->getCode() === 429 && $wait !== null && $wait <= 5) {
				sleep($wait);
				return false;
			}
			if ($e->getCode() === 429) {
				return false;
			}
			$this->sends->mark((int) $send['id'], $player_id, false, 'Telegram: ' . $e->getMessage(), $now);
			return true;
		} catch (Throwable $e) {
			$this->logger->exception($e, sprintf('room code send %d to player %d', (int) $send['id'], $player_id));
			$this->sends->mark((int) $send['id'], $player_id, false, 'ошибка отправки', $now);
			return true;
		}
		$this->sends->mark((int) $send['id'], $player_id, true, null, $now);
		return true;
	}

	/**
		«Код отправлен: N из M.» and «Не дошло: …» to the one who sent the code.
	*/
	protected function report(int $send_id, Tournament $t): void {
		$send = $this->sends->find($send_id);
		if ($send === null) {
			return;
		}
		$lines = [sprintf('Код отправлен: %d из %d.', (int) $send['delivered'], (int) $send['total'])];
		$names = [];
		foreach ($this->sends->failedPlayers($send_id) as $player_id) {
			$player = $this->players->find($player_id);
			$names[] = Html::e($player !== null ? $player->mention() : '#' . $player_id);
		}
		if ($names !== []) {
			$lines[] = 'Не дошло: ' . implode(', ', $names);
		}
		$this->logger->info(sprintf(
			'room code: send %d for tournament %d done: %d of %d delivered',
			$send_id,
			$t->id,
			(int) $send['delivered'],
			(int) $send['total'],
		));
		try {
			$actor = $this->players->find((int) $send['actor_player_id']);
			if ($actor !== null && $actor->tg_user_id !== null) {
				$this->api->sendMessage($actor->tg_user_id, implode("\n", $lines));
			}
		} catch (Throwable $e) {
			$this->logger->exception($e, 'room code report ' . $send_id);
		}
	}
}
