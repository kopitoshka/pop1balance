<?php

declare(strict_types=1);

namespace P1Bot\Repository;

use DateTimeImmutable;
use P1Bot\Support\Database;
use P1Bot\Support\DateFormat;
use PDOException;

/**
	Queue of group messages the bot will delete (group_message_deletions). Only messages put here
	by GroupDeletionApi are ever deleted.
*/
class GroupDeletionRepository {

	public function __construct(protected Database $db) {
	}

	public function queue(int $chat_id, int $message_id, DateTimeImmutable $delete_after, DateTimeImmutable $now): void {
		try {
			$this->db->run(
				'INSERT INTO group_message_deletions (chat_id, message_id, delete_after, created_at)
					VALUES (:c, :m, :d, :n)',
				['c' => $chat_id, 'm' => $message_id, 'd' => DateFormat::toDb($delete_after), 'n' => DateFormat::toDb($now)],
			);
		} catch (PDOException $e) {
			// Already queued.
		}
	}

	/**
		Rows whose time has come, oldest first.

		@return list<array{id: int, chat_id: int, message_id: int}>
	*/
	public function due(DateTimeImmutable $now, int $limit = 1000): array {
		$rows = $this->db->fetchAll(
			'SELECT id, chat_id, message_id FROM group_message_deletions
				WHERE delete_after <= :n ORDER BY delete_after, id LIMIT ' . max(1, $limit),
			['n' => DateFormat::toDb($now)],
		);
		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'chat_id' => (int) $r['chat_id'],
			'message_id' => (int) $r['message_id'],
		], $rows);
	}

	/**
		@param list<int> $ids
	*/
	public function remove(array $ids): void {
		if ($ids === []) {
			return;
		}
		$this->db->run('DELETE FROM group_message_deletions WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
	}

	/**
		@param list<int> $ids
	*/
	public function bumpAttempts(array $ids): void {
		if ($ids === []) {
			return;
		}
		$this->db->run('UPDATE group_message_deletions SET attempts = attempts + 1 WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
	}

	/**
		Drops rows queued before $before (older than 48 h: Telegram refuses to delete them).
	*/
	public function dropOlderThan(DateTimeImmutable $before): int {
		return $this->db->run('DELETE FROM group_message_deletions WHERE created_at < :b', ['b' => DateFormat::toDb($before)])->rowCount();
	}

	/**
		All queued rows (tests, diagnostics).

		@return list<array<string, mixed>>
	*/
	public function all(): array {
		return $this->db->fetchAll('SELECT * FROM group_message_deletions ORDER BY id');
	}
}
