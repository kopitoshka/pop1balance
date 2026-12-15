<?php

declare(strict_types=1);

namespace P1Bot\Repository;

use DateTimeImmutable;
use P1Bot\Support\Database;
use P1Bot\Support\DateFormat;

/**
	Self sign-up time of a player in a tournament (tournament_signups).
	Kept while the player stays in the tournament, whatever team they are in.
*/
class SignupRepository {

	public function __construct(protected Database $db) {
	}

	public function find(int $tournament_id, int $player_id): ?DateTimeImmutable {
		$value = $this->db->fetchValue(
			'SELECT signed_up_at FROM tournament_signups WHERE tournament_id = :t AND player_id = :p',
			['t' => $tournament_id, 'p' => $player_id],
		);
		return $value === null ? null : DateFormat::fromDb((string) $value);
	}

	/**
		Records the time only when the player has none yet: an earlier sign-up is never overwritten.
	*/
	public function remember(int $tournament_id, int $player_id, DateTimeImmutable $now): void {
		if ($this->find($tournament_id, $player_id) !== null) {
			return;
		}
		$this->db->run(
			'INSERT INTO tournament_signups (tournament_id, player_id, signed_up_at) VALUES (:t, :p, :s)',
			['t' => $tournament_id, 'p' => $player_id, 's' => DateFormat::toDb($now)],
		);
	}

	/**
		Sets the time even if one is stored: a fresh sign-up after leaving the tournament.
	*/
	public function restart(int $tournament_id, int $player_id, DateTimeImmutable $now): void {
		$this->forget($tournament_id, $player_id);
		$this->remember($tournament_id, $player_id, $now);
	}

	public function forget(int $tournament_id, int $player_id): void {
		$this->db->run(
			'DELETE FROM tournament_signups WHERE tournament_id = :t AND player_id = :p',
			['t' => $tournament_id, 'p' => $player_id],
		);
	}

	/**
		@return array<int, DateTimeImmutable> player_id => sign-up time, only players with a known time
	*/
	public function listByTournament(int $tournament_id): array {
		$rows = $this->db->fetchAll(
			'SELECT player_id, signed_up_at FROM tournament_signups WHERE tournament_id = :t',
			['t' => $tournament_id],
		);
		$out = [];
		foreach ($rows as $row) {
			$out[(int) $row['player_id']] = DateFormat::fromDb((string) $row['signed_up_at']);
		}
		return $out;
	}
}
