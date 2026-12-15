<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Totals footer of the organizer list «👥 Команды».
*/
class OrganizerTeamsTotalsTest extends IntegrationTestCase {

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

	protected static function footer(string $text): string {
		$parts = explode("\n\n", $text);
		return (string) end($parts);
	}

	public function testFooterCountsFullAndNotFullTeamsMainAndReservePlayers(): void {
		// 2 places per team, 4 places in all: two full teams fit, the third full team is in запас.
		$t = $this->openTournament(2, '3,3', 4);
		$this->app->teams->createTeam($t->id, $this->player('cap1')->id, 'Первая', [$this->player('m1')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap2')->id, 'Вторая', [$this->player('m2')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap3')->id, 'Третья', [$this->player('m3')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap4')->id, 'Неполная');
		$this->app->teams->joinSolo($t->id, $this->player('solo')->id);

		[$text, $buttons] = $this->openList($t->id);
		self::assertStringContainsString('Третья · запас', $text);
		self::assertSame(
			"Записано полных команд: 3\nЗаписано неполных команд: 1\nЗаписано игроков: 8 из 4\nСоло игроков: 1",
			self::footer($text),
			$text,
		);
		self::assertCount(5, $buttons, 'one per team plus the solo player');
	}

	public function testFormingTeamMembersAreCountedAsSignedUpPlayers(): void {
		$t = $this->openTournament(3, '3,3,3', 12);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Секта', [$this->player('mate')->id]);
		$this->app->teams->joinSolo($t->id, $this->player('solo')->id);
		[$text] = $this->openList($t->id);
		self::assertSame(
			"Записано полных команд: 0\nЗаписано неполных команд: 1\nЗаписано игроков: 3 из 12\nСоло игроков: 1",
			self::footer($text),
			$text,
		);
	}

	public function testOnePlayerTeamsHideTheTeamCounters(): void {
		$t = $this->openTournament(1, '3', 8);
		$this->app->teams->joinSolo($t->id, $this->player('a')->id);
		$this->app->teams->joinSolo($t->id, $this->player('b')->id);
		[$text] = $this->openList($t->id);
		self::assertStringNotContainsString('команд:', $text);
		self::assertSame("Записано игроков: 2 из 8\nСоло игроков: 2", self::footer($text), $text);
	}

	public function testNoFooterWhenNobodySignedUp(): void {
		$t = $this->openTournament(2, '3,3', 20);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('Пока нет ни одной команды.', $text);
		self::assertStringNotContainsString('Записано', $text);
	}

	public function testAutoUpdateIncludesTheFooter(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$solo = $this->player('solo');
		$this->http->reset();
		$this->dispatch($this->press($solo, 'psolo:' . $t->id));
		$edits = array_values(array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID));
		self::assertCount(1, $edits, 'a solo sign-up changes only the footer, and the list is still edited');
		self::assertSame(
			"Записано полных команд: 0\nЗаписано неполных команд: 0\nЗаписано игроков: 1 из 20\nСоло игроков: 1",
			self::footer((string) $edits[0]['text']),
		);
	}

	public function testSignedUpPlayersCountEveryoneEvenAboveTheLimit(): void {
		// 3 per team, 3 places: one full team fills the main lineup.
		$t = $this->openTournament(3, '3,3,3', 3);
		$this->app->teams->createTeam($t->id, $this->player('cap1')->id, 'Первая', [$this->player('m1')->id, $this->player('m2')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap2')->id, 'Запасная', [$this->player('r1')->id, $this->player('r2')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap3')->id, 'Неполная', [$this->player('f1')->id]);
		$this->app->teams->joinSolo($t->id, $this->player('solo')->id);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('Запасная · запас', $text);
		self::assertStringContainsString("Записано игроков: 9 из 3\nСоло игроков: 1", $text, $text);
	}

	public function testReserveLineIsGoneAndSoloLineCountsMainAndReserveSolo(): void {
		$t = $this->openTournament(2, '3,3', 2);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$this->app->teams->joinSolo($t->id, $this->player('s1')->id);
		$this->app->teams->joinSolo($t->id, $this->player('s2')->id);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('@s1</a>', $text);
		self::assertStringNotContainsString('Запасных игроков', $text);
		self::assertSame(
			"Записано полных команд: 1\nЗаписано неполных команд: 0\nЗаписано игроков: 4 из 2\nСоло игроков: 2",
			self::footer($text),
			$text,
		);
	}
}
