<?php

declare(strict_types=1);

namespace P1Bot\Tests\Unit;

use DateTimeImmutable;
use P1Bot\Domain\Lineup;
use P1Bot\Domain\Model\SoloPlayer;
use P1Bot\Domain\Model\Team;
use P1Bot\Domain\Model\TeamEntry;
use P1Bot\Domain\Model\TeamMember;
use P1Bot\Domain\TeamStatus;
use PHPUnit\Framework\TestCase;

class LineupTest extends TestCase {
	protected int $next_player = 1;

	public function testTeamsFirstThenSoloFillRemainingPlaces(): void {
		// 7 places: teams of 3 and 3 take 6, a third team of 3 starts on the last place and plays
		// as a whole (main is 9 of 7), and every solo player is запас: teams have priority.
		$teams = [$this->team(1, 3), $this->team(2, 3), $this->team(3, 3), $this->team(4, 3)];
		$solo = [$this->solo(), $this->solo()];

		$lineup = Lineup::compute(7, $teams, $solo);

		self::assertSame([1, 2, 3], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->main_teams));
		self::assertSame([4], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->reserve_teams));
		self::assertCount(0, $lineup->main_solo);
		self::assertCount(2, $lineup->reserve_solo);
		self::assertSame(9, $lineup->occupied());
		self::assertSame(5, $lineup->reserveCount());
		self::assertSame(0, $lineup->freePlaces(), 'never below zero');
		self::assertSame('занято 9/7, запас 5', $lineup->summary());
	}

	public function testSoloPlayersTakeThePlacesTheTeamsLeave(): void {
		$lineup = Lineup::compute(8, [$this->team(1, 3), $this->team(2, 3)], [$this->solo(), $this->solo(), $this->solo()]);
		self::assertCount(2, $lineup->main_solo);
		self::assertCount(1, $lineup->reserve_solo);
		self::assertSame('занято 8/8, запас 1', $lineup->summary());
	}

	public function testTeamThatFitsPartiallyIsAParticipantAsAWhole(): void {
		$lineup = Lineup::compute(5, [$this->team(1, 3), $this->team(2, 3), $this->team(3, 2)], []);

		self::assertSame([1, 2], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->main_teams));
		self::assertSame([3], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->reserve_teams));
		self::assertSame('занято 6/5, запас 2', $lineup->summary());
	}

	public function testTeamWithNoPlaceLeftIsReserveEvenIfSmall(): void {
		$lineup = Lineup::compute(3, [$this->team(1, 3), $this->team(2, 1)], []);
		self::assertSame([1], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->main_teams));
		self::assertSame([2], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->reserve_teams));
	}

	public function testManuallyMarkedSoloIsReserveAndTakesNoPlace(): void {
		$marked = $this->solo(true);
		$next = $this->solo();
		$lineup = Lineup::compute(1, [], [$marked, $next]);

		self::assertSame([$next->player_id], array_map(static fn (SoloPlayer $s): int => $s->player_id, $lineup->main_solo));
		self::assertSame([$marked->player_id], array_map(static fn (SoloPlayer $s): int => $s->player_id, $lineup->reserve_solo));
		self::assertSame('reserve', $lineup->placementOf($marked->player_id));
		self::assertTrue($lineup->isManualReserve($marked->player_id));
		self::assertFalse($lineup->isManualReserve($next->player_id));
		self::assertSame('main', $lineup->placementOf($next->player_id));
	}

	public function testReserveSoloKeepsSignUpOrderWhetherMarkedOrOverflowing(): void {
		$first = $this->solo();
		$marked = $this->solo(true);
		$third = $this->solo();
		$lineup = Lineup::compute(1, [], [$first, $marked, $third]);
		self::assertSame([$marked->player_id, $third->player_id], array_map(static fn (SoloPlayer $s): int => $s->player_id, $lineup->reserve_solo));
		self::assertSame(1, $lineup->reservePosition($marked->player_id));
		self::assertSame(2, $lineup->reservePosition($third->player_id));
	}

	public function testNotFullTeamTakesPlacesLikeAnyTeam(): void {
		$small = $this->team(9, 1, TeamStatus::FORMING);
		$lineup = Lineup::compute(2, [$small], [$this->solo()]);
		self::assertSame('main', $lineup->placementOf($small->members[0]->player_id));
		self::assertSame('main', $lineup->placementOf($lineup->main_solo[0]->player_id));
		self::assertSame('занято 2/2, запас 0', $lineup->summary());
	}

	public function testEmptyTournament(): void {
		$lineup = Lineup::compute(24, [], []);
		self::assertSame('занято 0/24, запас 0', $lineup->summary());
		self::assertSame(24, $lineup->freePlaces());
	}

	public function testPlacementOf(): void {
		$main = $this->team(1, 2);
		$reserve = $this->team(2, 2);
		$forming = $this->team(3, 1, TeamStatus::FORMING);
		$solo = $this->solo();
		$lineup = Lineup::compute(2, [$main, $reserve, $forming], [$solo]);

		self::assertSame('main', $lineup->placementOf($main->members[0]->player_id));
		self::assertSame('reserve', $lineup->placementOf($reserve->members[1]->player_id));
		self::assertSame('reserve', $lineup->placementOf($forming->members[0]->player_id));
		self::assertSame('reserve', $lineup->placementOf($solo->player_id));
		self::assertNull($lineup->placementOf(9999));
	}

	public function testSortByLetterPutsUnletteredLast(): void {
		$c = $this->team(1, 2, TeamStatus::REGISTERED, 'C');
		$none = $this->team(2, 2, TeamStatus::REGISTERED, null);
		$a = $this->team(3, 2, TeamStatus::REGISTERED, 'A');
		$z = $this->team(4, 2, TeamStatus::REGISTERED, 'Z');
		$sorted = Lineup::sortByLetter([$c, $none, $a, $z]);
		self::assertSame(
			['A', 'C', 'Z', null],
			array_map(static fn (TeamEntry $e): ?string => $e->team->letter, $sorted),
		);
		// Queue assignment stays in the original order, not letter order.
		$lineup = Lineup::compute(2, [$c, $none], []);
		self::assertSame([1], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->main_teams));
		self::assertSame([2], array_map(static fn (TeamEntry $e): int => $e->team->id, $lineup->reserve_teams));
	}

	protected function team(int $id, int $size, string $status = TeamStatus::REGISTERED, ?string $letter = null): TeamEntry {
		$now = new DateTimeImmutable('2026-11-09 12:00:00');
		$team = new Team($id, 1, $this->next_player, "Team $id", $status, $now, $now, $letter);
		$members = [];
		for ($i = 0; $i < $size; $i++) {
			$members[] = new TeamMember($id, 1, $this->next_player++);
		}
		return new TeamEntry($team, $members);
	}

	protected function solo(bool $reserve = false): SoloPlayer {
		return new SoloPlayer(1, $this->next_player++, new DateTimeImmutable('2026-11-09 12:00:00'), $reserve);
	}
}
