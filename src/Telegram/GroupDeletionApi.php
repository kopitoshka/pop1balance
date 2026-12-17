<?php

declare(strict_types=1);

namespace P1Bot\Telegram;

use P1Bot\Repository\GroupDeletionRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use Throwable;

/**
	TelegramApi decorator for auto-delete of bot replies in groups (allow-list).

	While a group reply scope is open (begin() ... end(), nested scopes allowed), every message the
	bot SENDS into a group (chat_id < 0) is queued for deletion GROUP_AUTO_DELETE_SECONDS after it
	was sent, so every part of a multi-part reply is caught. Outside a scope nothing is queued:
	announcements, the greeting and reminders stay. Only UpdateRouter opens scopes, and only around
	group messages, edited group messages and group button presses. seconds = 0 turns it off.
*/
class GroupDeletionApi implements TelegramApi {
	protected int $depth = 0;

	/**
		Nesting of keep() sections: sends inside them are not queued.
	*/
	protected int $kept = 0;

	public function __construct(
		protected TelegramApi $api,
		protected GroupDeletionRepository $queue,
		protected Clock $clock,
		protected int $seconds = 30,
		protected ?Logger $logger = null,
	) {
	}

	public function enabled(): bool {
		return $this->seconds > 0;
	}

	/**
		Opens a scope: messages sent to groups from now on are queued. Call end() in a finally.
	*/
	public function begin(): void {
		if ($this->enabled()) {
			$this->depth++;
		}
	}

	/**
		Runs $send without queueing what it sends to groups: messages that must stay
		(the tournament list in a group).
	*/
	public function keep(callable $send): mixed {
		$this->kept++;
		try {
			return $send();
		} finally {
			$this->kept--;
		}
	}

	public function end(): void {
		if ($this->depth > 0) {
			$this->depth--;
		}
	}

	public function getMe(): array {
		return $this->api->getMe();
	}

	public function sendMessage(int $chat_id, string $text, ?int $reply_to_message_id = null, array $options = []): int {
		$message_id = $this->api->sendMessage($chat_id, $text, $reply_to_message_id, $options);
		if ($this->depth > 0 && $this->kept === 0 && $chat_id < 0 && $message_id > 0) {
			try {
				$now = $this->clock->now();
				$this->queue->queue($chat_id, $message_id, $now->modify('+' . $this->seconds . ' seconds'), $now);
			} catch (Throwable $e) {
				$this->logger?->exception($e, 'queue group message deletion');
			}
		}
		return $message_id;
	}

	public function editMessageText(int $chat_id, int $message_id, string $text, array $options = []): void {
		$this->api->editMessageText($chat_id, $message_id, $text, $options);
	}

	public function answerCallbackQuery(
		string $callback_query_id,
		string $text = '',
		bool $show_alert = false,
		?string $url = null,
	): void {
		$this->api->answerCallbackQuery($callback_query_id, $text, $show_alert, $url);
	}

	public function getChat(int $chat_id): array {
		return $this->api->getChat($chat_id);
	}

	public function getChatMember(int $chat_id, int $user_id): array {
		return $this->api->getChatMember($chat_id, $user_id);
	}

	public function getChatAdministrators(int $chat_id): array {
		return $this->api->getChatAdministrators($chat_id);
	}

	public function setWebhook(string $url, string $secret_token, array $allowed_updates): void {
		$this->api->setWebhook($url, $secret_token, $allowed_updates);
	}

	public function setMyCommands(array $commands, ?array $scope = null): void {
		$this->api->setMyCommands($commands, $scope);
	}

	public function deleteMyCommands(?array $scope = null): void {
		$this->api->deleteMyCommands($scope);
	}

	public function deleteMessage(int $chat_id, int $message_id): void {
		$this->api->deleteMessage($chat_id, $message_id);
	}

	public function deleteMessages(int $chat_id, array $message_ids): void {
		$this->api->deleteMessages($chat_id, $message_ids);
	}
}
