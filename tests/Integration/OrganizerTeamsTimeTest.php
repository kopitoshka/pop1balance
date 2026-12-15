<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Times in the organizer list «👥 Команды»: team registration time, solo sign-up time, chronological order,
	and the stored sign-up time of a player that survives team changes.
*/
class OrganizerTeamsTimeTest extends IntegrationTestCase {

	/**
		@return array{0: string, 1: list<string>} last message text and its button texts
	*/
	protected function openList(int $tournament_id): array {
		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'oteams:' . $tournament_id));
		$sent = $this->http->sent('sendMessage');
		$last = end($sent);
		$buttons = [];
		foreach ($last['reply_markup']['inline_keyboard'] ?? [] as $row) {
			foreach ($row as $button) {
				if ($button['text'] !== '🔑 Отправить код') {
					$buttons[] = $button['text'];
				}
			}
		}
		return [(string) $last['text'], $buttons];
	}

	protected function signupOf(int $tournament_id, int $player_id): ?string {
		return $this->app->signup_repo->find($tournament_id, $player_id)?->format('Y-m-d H:i:s');
	}

	public function testTeamsThenSoloBlockEachOldestFirstWithMoscowTimes(): void {
		$t = $this->openTournament(2, '3,3', 20);
		// 12:00 UTC = 15:00 MSK
		$early_solo = $this->player('earlysolo');
		$this->app->teams->joinSolo($t->id, $early_solo->id);

		$this->clock->advance('+10 minutes');
		$cap = $this->player('cap');
		$this->app->teams->createTeam($t->id, $cap->id, 'Первая', [$this->player('mate')->id]);

		$this->clock->advance('+10 minutes');
		$late_solo = $this->player('latesolo');
		$this->app->teams->joinSolo($t->id, $late_solo->id);

		$this->clock->advance('+10 minutes');
		$cap2 = $this->player('cap2');
		$this->app->teams->createTeam($t->id, $cap2->id, 'Вторая', [$this->player('mate2')->id]);

		[$text, $buttons] = $this->openList($t->id);
		// Teams first (by creation time), then the solo block (by sign-up time).
		$positions = [
			strpos($text, 'Первая'),
			strpos($text, 'Вторая'),
			strpos($text, '🙋 <b>Соло игроки:</b>'),
			strpos($text, '@earlysolo'),
			strpos($text, '@latesolo'),
		];
		self::assertNotContains(false, $positions, $text);
		$sorted = $positions;
		sort($sorted);
		self::assertSame($sorted, $positions, $text);
		self::assertStringContainsString('🙋 <a href="https://t.me/earlysolo">@earlysolo</a> · lvl.3 · 09.11 15:00', $text);
		self::assertStringContainsString('Первая · 2/2 · lvl.6 · 09.11 15:10', $text);
		self::assertStringContainsString('🙋 <a href="https://t.me/latesolo">@latesolo</a> · lvl.3 · 09.11 15:20', $text);
		self::assertStringContainsString('Вторая · 2/2 · lvl.6 · 09.11 15:30', $text);
		// Buttons stay in team creation order and are not reordered by the text.
		self::assertCount(4, $buttons, 'two teams and two solo players');
		self::assertStringStartsWith('A. 🛡 Первая', $buttons[0]);
		self::assertStringStartsWith('B. 🛡 Вторая', $buttons[1]);
	}

	public function testFormingTeamShowsItsCountWithoutTheWordAndItsCreationTime(): void {
		$t = $this->openTournament(3);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Секта');
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('Секта · 1/3 · lvl.3 · 09.11 15:00', $text);
	}

	public function testSignupTimeIsKeptWhenASoloPlayerJoinsATeamAndWhenMovedByTheOrganizer(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$solo = $this->player('solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		self::assertSame('2026-11-09 12:00:00', $this->signupOf($t->id, $solo->id));

		$this->clock->advance('+1 hour');
		$cap = $this->player('cap');
		$team_a = $this->app->teams->createTeam($t->id, $cap->id, 'Первая');
		$this->app->teams->addPlayer($cap->id, $team_a->team->id, $solo->id);
		self::assertSame('2026-11-09 12:00:00', $this->signupOf($t->id, $solo->id), 'solo -> team keeps the solo time');

		// Organizer moves the player to another team: remove, then add.
		$this->clock->advance('+1 hour');
		$team_b = $this->app->teams->createTeam($t->id, $this->player('cap2')->id, 'Вторая');
		$this->app->teams->removePlayer($this->owner->id, $team_a->team->id, $solo->id);
		$this->app->teams->addPlayer($this->owner->id, $team_b->team->id, $solo->id);
		self::assertSame('2026-11-09 12:00:00', $this->signupOf($t->id, $solo->id), 'moved between teams');
		self::assertSame($team_b->team->id, $this->app->team_repo->findMembership($t->id, $solo->id)?->team_id);
	}

	public function testCaptainAddedPlayerHasNoSignupTime(): void {
		$t = $this->openTournament(3);
		$cap = $this->player('cap');
		$added = $this->player('added');
		$team = $this->app->teams->createTeam($t->id, $cap->id, 'Секта', [$added->id]);
		self::assertSame('2026-11-09 12:00:00', $this->signupOf($t->id, $cap->id), 'the captain signed the team up');
		self::assertNull($this->signupOf($t->id, $added->id));

		$this->clock->advance('+5 minutes');
		$later = $this->player('later');
		$this->app->teams->addPlayer($cap->id, $team->team->id, $later->id);
		self::assertNull($this->signupOf($t->id, $later->id));
	}

	public function testLeavingTheTournamentClearsTheSignupTime(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->app->teams->leaveSolo($t->id, $solo->id);

		$this->clock->advance('+2 hours');
		$this->app->teams->joinSolo($t->id, $solo->id);
		self::assertSame('2026-11-09 14:00:00', $this->signupOf($t->id, $solo->id), 'a new sign-up after leaving gets a new time');
	}

	public function testOrganizerCreatedTeamDoesNotInventTimesForItsPlayers(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$cap = $this->player('cap');
		$this->app->teams->createTeamAsOrganizer($this->owner->id, $t->id, $cap->id, 'Чужая', [$this->player('mate')->id]);
		self::assertNull($this->signupOf($t->id, $cap->id));
	}

	public function testTeamIsSortedAndShownByItsCreationTimeNotItsRegistrationTime(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$cap = $this->player('cap');
		$team = $this->app->teams->createTeam($t->id, $cap->id, 'Поздняя');
		$this->clock->advance('+10 minutes');
		$solo = $this->player('solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->clock->advance('+10 minutes');
		$this->app->teams->addPlayer($cap->id, $team->team->id, $this->player('mate')->id);

		[$text] = $this->openList($t->id);
		self::assertStringContainsString('Поздняя · 2/2 · lvl.6 · 09.11 15:00', $text);
		self::assertLessThan(strpos($text, '@solo'), strpos($text, 'Поздняя'), $text);
	}

	public function testSoloPlayersShowTheirLevelIncludingHalfAndUnratedAsDefault(): void {
		$t = $this->openTournament(3);
		$half = $this->player('half');
		$this->rate($half, 3.5);
		$tank = $this->player('tank');
		$this->rate($tank, 5);
		$this->app->teams->joinSolo($t->id, $half->id);
		$this->clock->advance('+10 minutes');
		$this->app->teams->joinSolo($t->id, $tank->id);
		$this->clock->advance('+10 minutes');
		$this->app->teams->joinSolo($t->id, $this->player('unrated')->id);

		[$text, $buttons] = $this->openList($t->id);
		self::assertStringContainsString('@half</a> · lvl.3,5 · 09.11 15:00', $text);
		self::assertStringContainsString('@tank</a> · lvl.5 · 09.11 15:10', $text);
		self::assertStringContainsString('@unrated</a> · lvl.3 · 09.11 15:20', $text);
		self::assertSame(['🙋 @half', '🙋 @tank', '🙋 @unrated'], $buttons);
	}
}
