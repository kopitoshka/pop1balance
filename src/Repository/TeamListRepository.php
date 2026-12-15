<?php

declare(strict_types=1);

namespace P1Bot\Repository;

use DateTimeImmutable;
use P1Bot\Support\Database;
use P1Bot\Support\DateFormat;

/**
	The last «👥 Команды» list message sent to each user (team_list_messages), one row per user.
*/
class TeamListRepository {

	public function __construct(protected Database $db) {
	}

	/**
		Makes this message the user's tracked list; the previous one is forgotten.
	*/
	public function replace(int $player_id, int $tournament_id, int $chat_id, int $message_id, string $signature, DateTimeImmutable $now): void {
		$this->forget($player_id);
		$this->db->run(
			'INSERT INTO team_list_messages (player_id, tournament_id, chat_id, message_id, signature, updated_at)
			VALUES (:p, :t, :c, :m, :s, :u)',
			['p' => $player_id, 't' => $tournament_id, 'c' => $chat_id, 'm' => $message_id, 's' => $signature, 'u' => DateFormat::toDb($now)],
		);
	}

	public function forget(int $player_id): void {
		$this->db->run('DELETE FROM team_list_messages WHERE player_id = :p', ['p' => $player_id]);
	}

	/**
		Forgets whoever tracks this exact message, e.g. because another screen was edited into it.
	*/
	public function forgetMessage(int $chat_id, int $message_id): void {
		$this->db->run('DELETE FROM team_list_messages WHERE chat_id = :c AND message_id = :m', ['c' => $chat_id, 'm' => $message_id]);
	}

	/**
		Remembers which screen the user's tracked message shows ('list' or a solo card).
	*/
	public function setScreen(int $player_id, int $chat_id, int $message_id, string $screen): void {
		$this->db->run(
			'UPDATE team_list_messages SET screen = :s WHERE player_id = :p AND chat_id = :c AND message_id = :m',
			['s' => $screen, 'p' => $player_id, 'c' => $chat_id, 'm' => $message_id],
		);
	}

	public function isTracked(int $chat_id, int $message_id): bool {
		return $this->db->fetchValue(
			'SELECT 1 FROM team_list_messages WHERE chat_id = :c AND message_id = :m',
			['c' => $chat_id, 'm' => $message_id],
		) !== null;
	}

	public function touch(int $player_id, string $signature, DateTimeImmutable $now): void {
		$this->db->run(
			'UPDATE team_list_messages SET signature = :s, updated_at = :u WHERE player_id = :p',
			['s' => $signature, 'u' => DateFormat::toDb($now), 'p' => $player_id],
		);
	}

	/**
		@return list<array{player_id: int, tournament_id: int, chat_id: int, message_id: int, signature: string, updated_at: DateTimeImmutable, screen: string}>
	*/
	public function all(): array {
		$rows = $this->db->fetchAll('SELECT player_id, tournament_id, chat_id, message_id, signature, updated_at, screen FROM team_list_messages ORDER BY player_id');
		$list = [];
		foreach ($rows as $row) {
			$list[] = [
				'player_id' => (int) $row['player_id'],
				'tournament_id' => (int) $row['tournament_id'],
				'chat_id' => (int) $row['chat_id'],
				'message_id' => (int) $row['message_id'],
				'signature' => (string) $row['signature'],
				'updated_at' => DateFormat::fromDb((string) $row['updated_at']),
				'screen' => (string) ($row['screen'] ?? 'list'),
			];
		}
		return $list;
	}

	/**
		@return array{player_id: int, tournament_id: int, chat_id: int, message_id: int, signature: string, updated_at: DateTimeImmutable, screen: string}|null
	*/
	public function find(int $player_id): ?array {
		foreach ($this->all() as $row) {
			if ($row['player_id'] === $player_id) {
				return $row;
			}
		}
		return null;
	}
}
