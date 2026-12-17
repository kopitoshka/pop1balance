<?php

declare(strict_types=1);

namespace P1Bot\Domain;

use P1Bot\Domain\Model\SoloPlayer;
use P1Bot\Domain\Model\TeamEntry;

/**
	Computed main/reserve split of a tournament. Nothing here is stored in the DB.

	The only place that decides who is in the main lineup and who is in запас (reserve):
	 1. Solo players the organizer marked «Запасной» are always запас and take no place.
	 2. All teams, full or not, in creation (created_at) order take places. A team whose turn comes while
	    at least one place is left is a participant as a whole, even when it does not fit entirely
	    (the main lineup may then be above the limit). When the places have run out, the teams that
	    are left are запас.
	 3. The other solo players in created_at order fill the places that are left; the rest is запас.
	Teams have priority over solo players.
*/
class Lineup {

	/**
		@param list<TeamEntry>  $main_teams
		@param list<TeamEntry>  $reserve_teams
		@param list<SoloPlayer> $main_solo
		@param list<SoloPlayer> $reserve_solo
		@param list<TeamEntry>  $forming_teams always empty (kept so older callers keep working)
		@param list<int>        $manual_reserve ids of solo players marked «Запасной» by the organizer
	*/
	protected function __construct(
		public int $max_players,
		public array $main_teams,
		public array $reserve_teams,
		public array $main_solo,
		public array $reserve_solo,
		public array $forming_teams,
		public array $manual_reserve = [],
	) {
	}

	/**
		@param list<TeamEntry>  $registered_teams all teams, already in created_at order
		@param list<SoloPlayer> $solo_players     already in created_at order
		@param list<TeamEntry>  $forming_teams
	*/
	public static function compute(
		int $max_players,
		array $registered_teams,
		array $solo_players,
		array $forming_teams = [],
	): self {
		$free = $max_players;
		$main_teams = $reserve_teams = $main_solo = $reserve_solo = $manual_reserve = [];
		// Older callers may still pass teams separately; they take part like the others.
		$registered_teams = array_merge($registered_teams, $forming_teams);
		$forming_teams = [];

		foreach ($registered_teams as $entry) {
			// Some place is left: the team plays as a whole, even if it takes more than is left.
			if ($free > 0) {
				$main_teams[] = $entry;
				$free -= $entry->size();
			} else {
				$reserve_teams[] = $entry;
			}
		}
		foreach ($solo_players as $solo) {
			if ($solo->reserve) {
				$reserve_solo[] = $solo;
				$manual_reserve[] = $solo->player_id;
			} elseif ($free > 0) {
				$main_solo[] = $solo;
				$free--;
			} else {
				$reserve_solo[] = $solo;
			}
		}

		return new self($max_players, $main_teams, $reserve_teams, $main_solo, $reserve_solo, $forming_teams, $manual_reserve);
	}

	/**
		Players in the main lineup.
	*/
	public function occupied(): int {
		return self::teamPlayers($this->main_teams) + count($this->main_solo);
	}

	/**
		Players in reserve (teams counted by members).
	*/
	public function reserveCount(): int {
		return self::teamPlayers($this->reserve_teams) + count($this->reserve_solo);
	}

	/**
		Places left; never below zero, although a team that started on the last place may take more.
	*/
	public function freePlaces(): int {
		return max(0, $this->max_players - $this->occupied());
	}

	/**
		Whether the organizer marked this solo player «Запасной».
	*/
	public function isManualReserve(int $player_id): bool {
		return in_array($player_id, $this->manual_reserve, true);
	}

	/**
		"занято 18/24, запас 2"
	*/
	public function summary(): string {
		return sprintf('занято %d/%d, запас %d', $this->occupied(), $this->max_players, $this->reserveCount());
	}

	/**
		'main' | 'reserve' | null — where the player is in this tournament.
	*/
	public function placementOf(int $player_id): ?string {
		foreach ([
			'main' => $this->main_teams,
			'reserve' => $this->reserve_teams,
		] as $place => $teams) {
			foreach ($teams as $entry) {
				foreach ($entry->members as $member) {
					if ($member->player_id === $player_id) {
						return $place;
					}
				}
			}
		}
		foreach (['main' => $this->main_solo, 'reserve' => $this->reserve_solo] as $place => $solos) {
			foreach ($solos as $solo) {
				if ($solo->player_id === $player_id) {
					return $place;
				}
			}
		}
		return null;
	}

	/**
		@param list<TeamEntry> $teams
	*/
	/**
		1-based position among reserve players (solo + team members in reserve order), or null.
	*/
	public function reservePosition(int $player_id): ?int {
		$n = 0;
		foreach ($this->reserve_teams as $entry) {
			foreach ($entry->members as $member) {
				$n++;
				if ($member->player_id === $player_id) {
					return $n;
				}
			}
		}
		foreach ($this->reserve_solo as $solo) {
			$n++;
			if ($solo->player_id === $player_id) {
				return $n;
			}
		}
		return null;
	}

	/**
		Display order: assigned letter A–Z, teams without a letter last.
		Does not change who is in the main lineup or the reserve queue.

		@param list<TeamEntry> $teams
		@return list<TeamEntry>
	*/
	public static function sortByLetter(array $teams): array {
		$entries = array_values($teams);
		usort($entries, static function (TeamEntry $a, TeamEntry $b): int {
			$la = strtoupper((string) ($a->team->letter ?? ''));
			$lb = strtoupper((string) ($b->team->letter ?? ''));
			$a_empty = $la === '';
			$b_empty = $lb === '';
			if ($a_empty !== $b_empty) {
				return $a_empty ? 1 : -1;
			}
			if ($la !== $lb) {
				return $la <=> $lb;
			}
			return $a->team->id <=> $b->team->id;
		});
		return $entries;
	}

	protected static function teamPlayers(array $teams): int {
		return array_sum(array_map(static fn (TeamEntry $e): int => $e->size(), $teams));
	}
}
