<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateTimeImmutable;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Model\Player;
use P1Bot\Repository\GroupRateRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Telegram\BotIdentity;
use P1Bot\Telegram\Message;
use P1Bot\Telegram\TelegramApi;
use P1Bot\View\DeepLink;
use P1Bot\View\Messages;
use Throwable;

/**
	Limits how often one user may ask the bot something in groups: max_requests handled group
	messages (commands, mentions, replies to the bot) per window_minutes, sliding, counted per user
	across all groups. Private chat is not limited. The first over-limit request in a window gets one
	notice with a link to the private chat; later ones are ignored silently. Over-limit requests are
	not executed. The bot owner, superadmins (/su right) and admins of that group are exempt.
*/
class GroupRateLimit {
	public const NOTICE = '⏳ Слишком много запросов. Попробуй через %d мин. В личке можно без ограничений 👇';

	public function __construct(
		protected TelegramApi $api,
		protected GroupRateRepository $hits,
		protected AccessPolicy $access,
		protected BotIdentity $bot,
		protected Clock $clock,
		protected Logger $logger,
		protected int $max_requests = 3,
		protected int $window_minutes = 5,
	) {
	}

	public function enabled(): bool {
		return $this->max_requests > 0 && $this->window_minutes > 0;
	}

	/**
		True when this group request may go on (and is counted). False when it is over the limit:
		the caller must not handle it; the notice, if due, is sent here.
	*/
	public function allow(Message $message, Player $actor): bool {
		if (!$this->enabled() || $this->exempt($message->chat_id, $actor)) {
			return true;
		}
		try {
			$now = $this->clock->now();
			$window_start = $now->modify('-' . $this->window_minutes . ' minutes');
			$this->hits->purgeBefore($window_start);
			$hits = $this->hits->hitsSince($actor->id, $window_start);
			if (count($hits) < $this->max_requests) {
				$this->hits->addHit($actor->id, $now);
				$this->hits->clearNotice($actor->id);
				return true;
			}
			$notified_at = $this->hits->notifiedAt($actor->id);
			if ($notified_at === null || $notified_at <= $window_start) {
				$this->hits->setNotified($actor->id, $now);
				$this->notify($message, $hits[0], $now);
			}
			return false;
		} catch (Throwable $e) {
			// A broken limiter must not silence the bot.
			$this->logger->exception($e, 'group rate limit');
			return true;
		}
	}

	protected function exempt(int $chat_id, Player $actor): bool {
		return $this->access->isBotOwner($actor->id)
			|| $this->access->hasSuRight($actor->id)
			|| $this->access->isChatAdmin($chat_id, $actor->id);
	}

	/**
		@param DateTimeImmutable $oldest the oldest request still inside the window: it leaves the
		                                 window window_minutes after it was made
	*/
	protected function notify(Message $message, DateTimeImmutable $oldest, DateTimeImmutable $now): void {
		$free_at = $oldest->getTimestamp() + $this->window_minutes * 60;
		$minutes = max(1, (int) ceil(($free_at - $now->getTimestamp()) / 60));
		$payload = 'g_' . $message->chat_id;
		$this->api->sendMessage(
			$message->chat_id,
			sprintf(self::NOTICE, $minutes),
			$message->message_id,
			DeepLink::button(Messages::GROUP_REDIRECT_BUTTON, DeepLink::url($this->bot->username, $payload)),
		);
	}
}
