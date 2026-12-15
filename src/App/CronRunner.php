<?php

declare(strict_types=1);

namespace P1Bot\App;

use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\TournamentService;
use P1Bot\Repository\ChatRepository;
use P1Bot\Repository\ConversationRepository;
use P1Bot\Repository\GroupNoticeRepository;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Support\RuPlural;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\TelegramError;
use P1Bot\View\DeepLink;
use P1Bot\View\Html;
use Throwable;

/**
	Runs every minute: reminders, automatic status changes, cleanup.

	Tournaments are global. With REMIND_ALL_GROUPS=1 (default) the largest REMINDER_MINUTES
	mark (60 by default — the hour-before notice) posts the short notice with the deep-link
	button into every active group. Later marks (e.g. 15) do not broadcast to groups.
	group_notices (tournament, chat, minutes) dedupes. REMIND_ALL_GROUPS=0 turns broadcasts off.
	There is no private DM reminder path yet. REMINDER_MINUTES itself is unchanged.
*/
class CronRunner {
	public const GROUP_BUTTON = Announcer::BUTTON;

	/**
		@param list<int> $reminder_minutes
	*/
	public function __construct(
		protected TournamentService $tournaments,
		protected ConversationRepository $conversations,
		protected PlayerRepository $players,
		protected Announcer $announcer,
		protected TelegramApi $api,
		protected Clock $clock,
		protected Logger $logger,
		protected array $reminder_minutes,
		protected int $finish_after_hours,
		protected ?ChatRepository $chats = null,
		protected ?GroupNoticeRepository $notices = null,
		protected bool $remind_all_groups = false,
		protected string $bot_username = '',
		protected ?TournamentImages $images = null,
		protected ?TeamListSync $list_sync = null,
		protected ?RoomCode $room_code = null,
		protected ?GroupMessageDeleter $group_deleter = null,
	) {
	}

	/**
		@return array{reminders: int, status_changes: int, conversations_deleted: int}
	*/
	public function run(): array {
		$reminders = 0;
		foreach ($this->tournaments->dueReminders($this->reminder_minutes) as [$t, $minutes]) {
			try {
				$this->remind($t, $minutes);
				$reminders++;
			} catch (Throwable $e) {
				$this->logger->exception($e, 'reminder ' . $t->id);
			} finally {
				// Mark even on failure so a broken chat does not get retried every minute.
				$this->tournaments->markReminded($t->id);
			}
		}

		$changed = $this->tournaments->autoAdvance($this->finish_after_hours);
		foreach ($changed as $t) {
			$this->announcer->refresh($t->id);
		}
		if ($changed !== []) {
			$this->announcer->renumber();
		}

		$purged = $this->tournaments->purgeExpiredDrafts();
		foreach ($purged as $snap) {
			$this->logger->info(sprintf('purged expired draft #%d «%s»', $snap['id'], $snap['title']));
		}

		// Pictures of forms that were never saved (and files nobody uses) go away after a day.
		$images_swept = $this->images?->sweep($this->clock->now()->getTimestamp()) ?? 0;

		// Tournaments that started or finished: the tracked organizer lists show their final state.
		$this->list_sync?->flush();

		// Room codes that were not sent to everyone yet (a long send, or Telegram asked to wait).
		try {
			$this->room_code?->processPending();
		} catch (Throwable $e) {
			$this->logger->exception($e, 'room code queue');
		}

		// Queued group replies: checked every few seconds until the end of this minute.
		$group_deleted = $this->group_deleter?->runLoop() ?? 0;

		return [
			'images_swept' => $images_swept,
			'reminders' => $reminders,
			'status_changes' => count($changed),
			'drafts_purged' => count($purged),
			'conversations_deleted' => $this->conversations->deleteExpired($this->clock->now()),
			'group_messages_deleted' => $group_deleted,
		];
	}

	protected function remind(Tournament $t, int $minutes): void {
		if (!$this->remind_all_groups || $this->chats === null || $this->notices === null) {
			return;
		}
		// Only the hour-before mark (largest REMINDER_MINUTES) goes to groups.
		if ($this->reminder_minutes === [] || $minutes !== max($this->reminder_minutes)) {
			return;
		}
		$this->notifyAllGroups($t, $minutes);
	}

	/**
		Short notice for every active group; failures are logged and skipped,
		a group the bot was removed from is marked inactive.
	*/
	protected function notifyAllGroups(Tournament $t, int $minutes): void {
		$text = $this->groupNotice($t, $minutes);
		$markup = DeepLink::button(self::GROUP_BUTTON, DeepLink::tournament($this->bot_username, $t->id));
		$sent = 0;
		foreach (array_keys($this->chats->listActiveGroups()) as $chat_id) {
			if (!$this->notices->claim($t->id, $chat_id, $this->clock->now(), $minutes)) {
				continue;
			}
			try {
				$this->api->sendMessage($chat_id, $text, null, $markup);
				$this->notices->setResult($t->id, $chat_id, 'sent', $minutes);
				$sent++;
			} catch (Throwable $e) {
				$this->notices->setResult($t->id, $chat_id, 'error: ' . $e->getMessage(), $minutes);
				if (self::isGone($e)) {
					$this->chats->deactivate($chat_id);
					$this->logger->info(sprintf(
						'group notice %d: bot is not in group %d any more, marked inactive',
						$t->id,
						$chat_id,
					));
				} else {
					$this->logger->exception($e, sprintf('group notice %d to %d', $t->id, $chat_id));
				}
			}
		}
		$this->logger->info(sprintf(
			'group notice %d «%s» −%d min: sent to %d group(s)',
			$t->id,
			$t->title,
			$minutes,
			$sent,
		));
	}

	/**
		«Tournament in an hour / in N minutes» for every active group (HTML).
	*/
	public function groupNotice(Tournament $t, int $minutes): string {
		$lineup = $this->tournaments->lineup($t->id);
		$when = $minutes === 60
			? 'Через час'
			: sprintf('Через %d %s', $minutes, RuPlural::choose($minutes, ['минуту', 'минуты', 'минут']));
		$lines = [
			sprintf('⏰ %s стартует турнир %s!', $when, Html::b($t->title)),
			'🗓 ' . MoscowTime::format($t->starts_at, 'd.m.Y ⏰ H:i'),
			sprintf('👥 Команды по %d %s', $t->team_size, RuPlural::choose($t->team_size, ['игроку', 'игрока', 'игроков'])),
			'⚖️ ' . Html::e($t->levelLabel()),
			sprintf('🎟 Занято %d/%d', $lineup->occupied(), $t->max_players),
			'',
			$this->tournaments->isUserRegistrationOpen($t)
				? 'Ещё можно успеть! Записаться соло или командой — у меня в личке 👇'
				: 'Регистрация уже закрыта, но вопросы можно задать мне в личке 👇',
		];
		return implode("\n", $lines);
	}

	/**
		The bot was kicked / removed, or the group became a supergroup: stop writing there.
	*/
	protected static function isGone(Throwable $e): bool {
		if (!$e instanceof TelegramError) {
			return false;
		}
		$message = mb_strtolower($e->getMessage());
		return $e->getCode() === 403
			|| str_contains($message, 'chat not found')
			|| str_contains($message, 'upgraded to a supergroup');
	}
}
