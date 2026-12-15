<?php

declare(strict_types=1);

namespace P1Bot\Telegram;

use P1Bot\Repository\TeamListRepository;

/**
	TelegramApi decorator: when any part of the bot edits a message that is the tracked «👥 Команды»
	list of a user into another screen, that message stops being tracked, so the auto-update never
	overwrites a different screen. The list's own updates (TeamListSync) go around this decorator.
*/
class TeamListTrackingApi implements TelegramApi {

	public function __construct(protected TelegramApi $api, protected TeamListRepository $lists) {
	}

	public function getMe(): array {
		return $this->api->getMe();
	}

	public function sendMessage(int $chat_id, string $text, ?int $reply_to_message_id = null, array $options = []): int {
		return $this->api->sendMessage($chat_id, $text, $reply_to_message_id, $options);
	}

	public function editMessageText(int $chat_id, int $message_id, string $text, array $options = []): void {
		$this->api->editMessageText($chat_id, $message_id, $text, $options);
		$this->lists->forgetMessage($chat_id, $message_id);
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
