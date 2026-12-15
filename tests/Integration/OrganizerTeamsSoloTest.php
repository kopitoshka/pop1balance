<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Tests\Support\IntegrationTestCase;

/**
	The organizer list «👥 Команды» in private also shows players signed up solo, without changing its buttons.
*/
class OrganizerTeamsSoloTest extends IntegrationTestCase {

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

	public function testSoloPlayersAreListedAfterTheTeams(): void {
		$t = $this->openTournament(3);
		$cap = $this->player('cap');
		$mate = $this->player('mate');
		$entry = $this->app->teams->createTeam($t->id, $cap->id, 'Секта', [$mate->id]);
		[$text_before, $buttons_before] = $this->openList($t->id);
		self::assertStringNotContainsString('Ищут команду', $text_before);
		self::assertStringNotContainsString('Соло игроки', $text_before, 'no solo header without solo players');

		$solo = $this->player('soloone');
		$solo2 = $this->player('solotwo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->app->teams->joinSolo($t->id, $solo2->id);

		[$text, $buttons] = $this->openList($t->id);
		self::assertStringNotContainsString('Ищут команду', $text);
		self::assertStringContainsString("\n\n🙋 <b>Соло игроки:</b>\n🙋 ", $text, 'solo players are a separate block after the teams');
		self::assertStringContainsString('🙋 <a href="https://t.me/soloone">@soloone</a> · ', $text);
		self::assertStringContainsString('@solotwo', $text);
		self::assertStringNotContainsString('запас', $text);
		self::assertLessThan(strpos($text, '@soloone'), strpos($text, 'Секта'), 'the forming team was started before the solo players signed up');
		self::assertSame([$buttons[0]], $buttons_before);
		self::assertSame([$buttons[0], '🙋 @soloone', '🙋 @solotwo'], $buttons, 'team buttons stay, solo players get buttons');
		self::assertStringStartsWith('A. 🛡 Секта', $buttons[0]);
		unset($entry);
	}

	public function testSoloPlayersInReserveAreMarkedAsReserve(): void {
		$t = $this->openTournament(2, '3,3', 2);
		[$cap, $mate] = [$this->player('cap'), $this->player('mate')];
		$this->app->teams->createTeam($t->id, $cap->id, 'Пара', [$mate->id]);
		$main_solo = $this->player('mainsolo');
		$reserve_solo = $this->player('reservesolo');
		// The team takes both places, so both solo players are in reserve: check a partly free case first.
		$this->app->teams->joinSolo($t->id, $reserve_solo->id);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('>@reservesolo</a> · запас', $text);
		self::assertStringNotContainsString('@mainsolo', $text);
		unset($main_solo);
	}

	public function testMainAndReserveSoloAreSeparatedByTheReserveMark(): void {
		$t = $this->openTournament(3, '3,3,3', 4);
		$cap = $this->player('cap');
		$this->app->teams->createTeam($t->id, $cap->id, 'Тройка', [$this->player('mate')->id, $this->player('third')->id]);
		$a = $this->player('firstsolo');
		$b = $this->player('secondsolo');
		$this->app->teams->joinSolo($t->id, $a->id);
		$this->app->teams->joinSolo($t->id, $b->id);
		[$text] = $this->openList($t->id);
		self::assertMatchesRegularExpression('/>@firstsolo<\/a> · lvl.3 · \d\d\.\d\d \d\d:\d\d\n🙋 .*@secondsolo<\/a> · запас · /u', $text);
		self::assertStringNotContainsString('@firstsolo · запас', $text);
	}

	public function testSoloOnlyTournamentStillListsTheSoloPlayers(): void {
		$t = $this->openTournament(3);
		$this->app->teams->joinSolo($t->id, $this->player('loner')->id);
		[$text, $buttons] = $this->openList($t->id);
		self::assertStringContainsString('Пока нет ни одной команды.', $text);
		self::assertStringContainsString('🙋 <a href="https://t.me/loner">@loner</a> · ', $text);
		self::assertSame(['🙋 @loner'], $buttons, 'no team buttons, the solo player gets a button');
	}

	public function testOnePlayerFormatUsesTheSoloTitle(): void {
		$t = $this->openTournament(1, '3');
		$this->app->teams->joinSolo($t->id, $this->player('loner')->id);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('🙋 <a href="https://t.me/loner">@loner</a>', $text);
		self::assertStringNotContainsString('Ищут команду', $text);
	}

	public function testReserveTeamKeepsItsStatusAndButtons(): void {
		$t = $this->openTournament(2, '3,3', 2);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->app->teams->createTeam($t->id, $this->player('cap2')->id, 'Вторая', [$this->player('mate2')->id]);
		[$text] = $this->openList($t->id);
		self::assertStringContainsString('Вторая · запас', $text);
		self::assertStringNotContainsString('Ищут команду', $text);
	}
}
