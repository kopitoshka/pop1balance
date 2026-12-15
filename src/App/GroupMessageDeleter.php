<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateTimeImmutable;
use P1Bot\Repository\GroupDeletionRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\TelegramError;
use Throwable;

/**
	Deletes queued group replies (group_message_deletions) whose time has come. Only queued
	messages are ever deleted.

	bin/cron.php runs once a minute, so runLoop() checks the queue every few seconds for most of
	the minute: a reply is deleted between $seconds and about $seconds + interval after it was sent.
	Messages are deleted with deleteMessages (up to 100 ids per chat), or one by one with
	deleteMessage when the batch call fails. A message that is already gone counts as deleted.
	Rows older than 48 hours are dropped: Telegram does not let bots delete older messages.
*/
class GroupMessageDeleter {
	public const MAX_AGE_HOURS = 48;
	public const BATCH = 100;

	public function __construct(
		protected GroupDeletionRepository $queue,
		protected TelegramApi $api,
		protected Clock $clock,
		protected Logger $logger,
		protected int $seconds = 30,
		protected int $interval_seconds = 5,
		protected int $loop_seconds = 55,
	) {
	}

	/**
		One pass: drop old rows, delete due ones.

		@return int messages deleted (or already gone)
	*/
	public function runOnce(): int {
		if ($this->seconds <= 0) {
			return 0;
		}
		$now = $this->clock->now();
		$this->queue->dropOlderThan($now->modify('-' . self::MAX_AGE_HOURS . ' hours'));
		$deleted = 0;
		$by_chat = [];
		foreach ($this->queue->due($now) as $row) {
			$by_chat[$row['chat_id']][] = $row;
		}
		foreach ($by_chat as $chat_id => $rows) {
			foreach (array_chunk($rows, self::BATCH) as $chunk) {
				$deleted += $this->deleteChunk((int) $chat_id, $chunk);
			}
		}
		return $deleted;
	}

	/**
		Passes every $interval_seconds until $loop_seconds have passed since the start (wall clock).
		In tests $loop_seconds is 0: one pass, no sleeping.

		@return int messages deleted over all passes
	*/
	public function runLoop(): int {
		if ($this->seconds <= 0) {
			return 0;
		}
		$started = microtime(true);
		$deleted = 0;
		while (true) {
			try {
				$deleted += $this->runOnce();
			} catch (Throwable $e) {
				$this->logger->exception($e, 'group message deletions');
			}
			$next = microtime(true) + $this->interval_seconds;
			if ($this->loop_seconds <= 0 || $next - $started > $this->loop_seconds) {
				break;
			}
			$wait = $next - microtime(true);
			if ($wait > 0) {
				usleep((int) ($wait * 1_000_000));
			}
		}
		return $deleted;
	}

	/**
		@param list<array{id: int, chat_id: int, message_id: int}> $rows
	*/
	protected function deleteChunk(int $chat_id, array $rows): int {
		$ids = array_map(static fn (array $r): int => $r['id'], $rows);
		try {
			$this->api->deleteMessages($chat_id, array_map(static fn (array $r): int => $r['message_id'], $rows));
			$this->queue->remove($ids);
			return count($rows);
		} catch (TelegramError $e) {
			if ($this->isGone($e)) {
				// One of them is gone: check each message separately.
			} else {
				$this->logger->exception($e, 'deleteMessages in ' . $chat_id);
			}
		} catch (Throwable $e) {
			$this->logger->exception($e, 'deleteMessages in ' . $chat_id);
		}
		$deleted = 0;
		foreach ($rows as $row) {
			try {
				$this->api->deleteMessage($chat_id, $row['message_id']);
				$this->queue->remove([$row['id']]);
				$deleted++;
			} catch (TelegramError $e) {
				if ($this->isGone($e)) {
					$this->queue->remove([$row['id']]);
					$deleted++;
					continue;
				}
				$this->queue->bumpAttempts([$row['id']]);
				$this->logger->exception($e, 'deleteMessage in ' . $chat_id);
				if ($e->retryAfter() !== null) {
					break;
				}
			} catch (Throwable $e) {
				$this->queue->bumpAttempts([$row['id']]);
				$this->logger->exception($e, 'deleteMessage in ' . $chat_id);
			}
		}
		return $deleted;
	}

	/**
		The message cannot be deleted because it is gone, or the bot may not delete it: done.
	*/
	protected function isGone(TelegramError $e): bool {
		$text = strtolower($e->getMessage());
		foreach ([
			'message to delete not found',
			'message not found',
			"message can't be deleted",
			'message_id_invalid',
			'chat not found',
			'bot was kicked',
			'bot is not a member',
			'not enough rights',
		] as $needle) {
			if (str_contains($text, $needle)) {
				return true;
			}
		}
		return false;
	}
}
