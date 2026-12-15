<?php

declare(strict_types=1);

namespace P1Bot\Repository;

use DateTimeImmutable;
use P1Bot\Support\Database;
use P1Bot\Support\DateFormat;

/**
	Room code sends (room_code_sends: the log) and their recipients (room_code_deliveries: the queue).
*/
class RoomCodeRepository {
	public const PENDING = 'pending';
	public const SENDING = 'sending';
	public const SENT = 'sent';
	public const FAILED = 'failed';

	public const QUEUED = 'queued';
	public const DONE = 'done';

	public function __construct(protected Database $db) {
	}

	/**
		@param array<int, bool> $recipients player_id => is_reserve
		@return int send id
	*/
	public function create(
		int $tournament_id,
		int $actor_id,
		string $code,
		bool $is_repeat,
		array $recipients,
		DateTimeImmutable $now,
	): int {
		$send_id = $this->db->insert(
			'INSERT INTO room_code_sends (tournament_id, actor_player_id, code, is_repeat, status, total, created_at)
			VALUES (:t, :a, :c, :r, :s, :n, :now)',
			[
				't' => $tournament_id,
				'a' => $actor_id,
				'c' => $code,
				'r' => $is_repeat ? 1 : 0,
				's' => self::QUEUED,
				'n' => count($recipients),
				'now' => DateFormat::toDb($now),
			],
		);
		foreach ($recipients as $player_id => $reserve) {
			$this->db->run(
				'INSERT INTO room_code_deliveries (send_id, player_id, is_reserve, status) VALUES (:s, :p, :r, :st)',
				['s' => $send_id, 'p' => $player_id, 'r' => $reserve ? 1 : 0, 'st' => self::PENDING],
			);
		}
		return $send_id;
	}

	/**
		@return array<string, mixed>|null
	*/
	public function find(int $send_id): ?array {
		return $this->db->fetchOne('SELECT * FROM room_code_sends WHERE id = :id', ['id' => $send_id]);
	}

	public function hasSent(int $tournament_id): bool {
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM room_code_sends WHERE tournament_id = :t',
			['t' => $tournament_id],
		) > 0;
	}

	/**
		@return list<int> ids of the sends that are not finished yet, oldest first
	*/
	public function unfinished(): array {
		$rows = $this->db->fetchAll('SELECT id FROM room_code_sends WHERE status = :s ORDER BY id', ['s' => self::QUEUED]);
		return array_map(static fn (array $r): int => (int) $r['id'], $rows);
	}

	/**
		Takes up to $limit recipients that are waiting (or were taken more than $stale_seconds ago by a
		run that died), marking them «sending». Another run cannot take the same rows.

		@return list<array{player_id: int, is_reserve: bool}>
	*/
	public function claim(int $send_id, int $limit, DateTimeImmutable $now, int $stale_seconds = 120): array {
		$stale = DateFormat::toDb($now->modify('-' . $stale_seconds . ' seconds'));
		$rows = $this->db->fetchAll(
			'SELECT player_id, is_reserve FROM room_code_deliveries
			WHERE send_id = :s AND (status = :p OR (status = :g AND claimed_at < :stale))
			ORDER BY player_id LIMIT ' . max(1, $limit),
			['s' => $send_id, 'p' => self::PENDING, 'g' => self::SENDING, 'stale' => $stale],
		);
		$claimed = [];
		foreach ($rows as $row) {
			$took = $this->db->run(
				'UPDATE room_code_deliveries SET status = :g, claimed_at = :now
				WHERE send_id = :s AND player_id = :p AND (status = :pending OR (status = :g2 AND claimed_at < :stale))',
				[
					'g' => self::SENDING,
					'now' => DateFormat::toDb($now),
					's' => $send_id,
					'p' => (int) $row['player_id'],
					'pending' => self::PENDING,
					'g2' => self::SENDING,
					'stale' => $stale,
				],
			)->rowCount();
			if ($took > 0) {
				$claimed[] = ['player_id' => (int) $row['player_id'], 'is_reserve' => (int) $row['is_reserve'] === 1];
			}
		}
		return $claimed;
	}

	/**
		Puts a claimed recipient back in the queue (Telegram asked to wait).
	*/
	public function release(int $send_id, int $player_id): void {
		$this->db->run(
			'UPDATE room_code_deliveries SET status = :p, claimed_at = NULL WHERE send_id = :s AND player_id = :pl',
			['p' => self::PENDING, 's' => $send_id, 'pl' => $player_id],
		);
	}

	public function mark(int $send_id, int $player_id, bool $sent, ?string $reason, DateTimeImmutable $now): void {
		$this->db->run(
			'UPDATE room_code_deliveries SET status = :st, reason = :r, sent_at = :now WHERE send_id = :s AND player_id = :p',
			[
				'st' => $sent ? self::SENT : self::FAILED,
				'r' => $reason !== null ? mb_substr($reason, 0, 120) : null,
				'now' => DateFormat::toDb($now),
				's' => $send_id,
				'p' => $player_id,
			],
		);
	}

	public function remaining(int $send_id): int {
		return (int) $this->db->fetchValue(
			'SELECT COUNT(*) FROM room_code_deliveries WHERE send_id = :s AND status IN (:p, :g)',
			['s' => $send_id, 'p' => self::PENDING, 'g' => self::SENDING],
		);
	}

	/**
		Closes the send with its counts. Only one caller gets true, so the report goes out once.
	*/
	public function finish(int $send_id, DateTimeImmutable $now): bool {
		$counts = $this->db->fetchOne(
			'SELECT SUM(CASE WHEN status = :sent THEN 1 ELSE 0 END) AS ok, SUM(CASE WHEN status = :failed THEN 1 ELSE 0 END) AS bad
			FROM room_code_deliveries WHERE send_id = :s',
			['sent' => self::SENT, 'failed' => self::FAILED, 's' => $send_id],
		);
		return $this->db->run(
			'UPDATE room_code_sends SET status = :done, delivered = :ok, failed = :bad, finished_at = :now
			WHERE id = :id AND status = :queued',
			[
				'done' => self::DONE,
				'ok' => (int) ($counts['ok'] ?? 0),
				'bad' => (int) ($counts['bad'] ?? 0),
				'now' => DateFormat::toDb($now),
				'id' => $send_id,
				'queued' => self::QUEUED,
			],
		)->rowCount() > 0;
	}

	/**
		@return list<int> player ids whose delivery failed
	*/
	public function failedPlayers(int $send_id): array {
		$rows = $this->db->fetchAll(
			'SELECT player_id FROM room_code_deliveries WHERE send_id = :s AND status = :f ORDER BY player_id',
			['s' => $send_id, 'f' => self::FAILED],
		);
		return array_map(static fn (array $r): int => (int) $r['player_id'], $rows);
	}

	/**
		@return list<array<string, mixed>>
	*/
	public function deliveries(int $send_id): array {
		return $this->db->fetchAll('SELECT * FROM room_code_deliveries WHERE send_id = :s ORDER BY player_id', ['s' => $send_id]);
	}
}
