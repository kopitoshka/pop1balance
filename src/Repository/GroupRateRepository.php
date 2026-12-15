<?php

declare(strict_types=1);

namespace P1Bot\Repository;

use DateTimeImmutable;
use P1Bot\Support\Database;
use P1Bot\Support\DateFormat;

/**
	Handled group requests per user (group_rate_hits) and the one over-limit notice (group_rate_notices).
*/
class GroupRateRepository {

	public function __construct(protected Database $db) {
	}

	public function addHit(int $player_id, DateTimeImmutable $now): void {
		$this->db->run(
			'INSERT INTO group_rate_hits (player_id, created_at) VALUES (:p, :t)',
			['p' => $player_id, 't' => DateFormat::toDb($now)],
		);
	}

	/**
		@return list<DateTimeImmutable> times of the user's requests after $since, oldest first
	*/
	public function hitsSince(int $player_id, DateTimeImmutable $since): array {
		$rows = $this->db->fetchAll(
			'SELECT created_at FROM group_rate_hits WHERE player_id = :p AND created_at > :s ORDER BY created_at, id',
			['p' => $player_id, 's' => DateFormat::toDb($since)],
		);
		return array_map(static fn (array $r): DateTimeImmutable => DateFormat::fromDb((string) $r['created_at']), $rows);
	}

	public function notifiedAt(int $player_id): ?DateTimeImmutable {
		$value = $this->db->fetchValue('SELECT notified_at FROM group_rate_notices WHERE player_id = :p', ['p' => $player_id]);
		return $value === null ? null : DateFormat::fromDb((string) $value);
	}

	public function setNotified(int $player_id, DateTimeImmutable $now): void {
		$this->db->run('DELETE FROM group_rate_notices WHERE player_id = :p', ['p' => $player_id]);
		$this->db->run(
			'INSERT INTO group_rate_notices (player_id, notified_at) VALUES (:p, :t)',
			['p' => $player_id, 't' => DateFormat::toDb($now)],
		);
	}

	public function clearNotice(int $player_id): void {
		$this->db->run('DELETE FROM group_rate_notices WHERE player_id = :p', ['p' => $player_id]);
	}

	/**
		Drops requests and notices older than the window, for everyone.
	*/
	public function purgeBefore(DateTimeImmutable $before): void {
		$this->db->run('DELETE FROM group_rate_hits WHERE created_at <= :b', ['b' => DateFormat::toDb($before)]);
		$this->db->run('DELETE FROM group_rate_notices WHERE notified_at <= :b', ['b' => DateFormat::toDb($before)]);
	}
}
