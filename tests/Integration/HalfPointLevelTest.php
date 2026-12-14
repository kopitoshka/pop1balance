<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Domain\Exception\LevelLimitExceeded;
use P1Bot\Domain\Exception\ValidationError;
use P1Bot\Domain\Levels;
use P1Bot\Domain\PlayersImport;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	The level between БТР and Полутанк: «Тяжёлый БТР» is worth 3.5 points (stored with one decimal).
*/
class HalfPointLevelTest extends IntegrationTestCase {

	protected function say(string $text): string {
		$this->http->reset();
		$this->dispatch($this->privateMessage($this->owner, $text));
		return $this->http->lastText();
	}

	protected function scaleId(): int {
		return $this->app->balances->findDefault()->id;
	}

	public function testLevelCommandAcceptsDotCommaAndName(): void {
		$vasya = $this->player('vasya');
		foreach (['3.5', '3,5', 'Тяжёлый БТР', 'тяжелый бтр'] as $input) {
			$this->app->balances->resetLevel(self::CHAT_ID, $this->owner->id, $vasya->id, $this->scaleId());
			self::assertSame(
				'Записала: @vasya — Тяжёлый БТР (3,5).',
				$this->say('/level @vasya ' . $input),
				$input,
			);
			self::assertSame(3.5, $this->app->balances->explicitLevel($this->scaleId(), $vasya->id), $input);
		}
		self::assertStringContainsString('@vasya — Тяжёлый БТР (3,5)', $this->say('/level @vasya'));
		self::assertStringContainsString('• <a href="https://t.me/vasya">@vasya</a> — Тяжёлый БТР (3,5)', $this->say('/level all'));
	}

	public function testPlainBtrAndHeavyTankAreNotConfusedWithIt(): void {
		$vasya = $this->player('vasya');
		self::assertStringContainsString('БТР (3).', $this->say('/level @vasya БТР'));
		self::assertSame(3, $this->app->balances->explicitLevel($this->scaleId(), $vasya->id));
		self::assertStringContainsString('Тяжёлый танк (6).', $this->say('/level @vasya тяжёлый танк'));
		self::assertSame(6, $this->app->balances->explicitLevel($this->scaleId(), $vasya->id));
	}

	public function testLevelOutsideTheScaleIsRefused(): void {
		$this->player('vasya');
		self::assertStringContainsString('Уровень от 1 до 6', $this->say('/level @vasya 4.5'));
		self::assertStringContainsString('Уровень от 1 до 6', $this->say('/level @vasya 2,5'));
		$this->expectException(ValidationError::class);
		$this->rate($this->player('petya'), 2.5);
	}

	public function testRatingKeepsTheHalfPointInTheDatabase(): void {
		$vasya = $this->player('vasya');
		$this->rate($vasya, 3.5);
		self::assertSame(3.5, $this->app->balances->levelOf($this->scaleId(), $vasya->id));
		$this->rate($vasya, 4);
		self::assertSame(4, $this->app->balances->levelOf($this->scaleId(), $vasya->id), 'a whole level comes back as int');
		$ratings = $this->app->balances->effectiveRatings($this->scaleId());
		self::assertSame(4, $ratings[$vasya->id]['level']);
	}

	public function testPlayersListHasASeparateGroupInOrder(): void {
		$a = $this->player('anna');
		$b = $this->player('boris');
		$c = $this->player('clara');
		$d = $this->player('dima');
		$this->rate($a, 4);
		$this->rate($b, 3.5);
		$this->rate($c, 3);
		$this->rate($d, 5);
		$text = $this->say('/players');
		$order = [];
		foreach (['Танк (5)', 'Полутанк (4)', 'Тяжёлый БТР (3,5)', 'БТР (3)'] as $title) {
			$pos = strpos($text, '<blockquote><b>' . $title . '</b></blockquote>');
			self::assertNotFalse($pos, $title);
			$order[] = $pos;
		}
		$sorted = $order;
		sort($sorted);
		self::assertSame($sorted, $order, 'groups go from the strongest to the weakest');
		self::assertMatchesRegularExpression('/Тяжёлый БТР \(3,5\)<\/b><\/blockquote>\n[^\n]*boris/i', $text);
	}

	public function testTeamSumWithHalfLevelsAndCap(): void {
		$t = $this->openTournament(3, '3.5,3.5,3.5');
		self::assertSame(10.5, $t->max_points);
		self::assertSame('3.5,3.5,3.5', $t->reference_team);
		self::assertSame('Макс. уровень: 10,5', $t->levelLabel());

		$people = [$this->player('cap'), $this->player('a'), $this->player('b')];
		foreach ($people as $p) {
			$this->rate($p, 3.5);
		}
		$entry = $this->app->teams->createTeam($t->id, $people[0]->id, 'Halves', [$people[1]->id, $people[2]->id]);
		self::assertSame(10.5, $this->app->teams->pointsOf($entry));
		self::assertSame('registered', $entry->team->status);
	}

	public function testHalfLevelsOverTheCapSayByHowMuchWithAComma(): void {
		$t = $this->openTournament(3, '10');
		[$cap, $a, $b] = [$this->player('cap'), $this->player('a'), $this->player('b')];
		foreach ([$cap, $a, $b] as $p) {
			$this->rate($p, 3.5);
		}
		try {
			$this->app->teams->createTeam($t->id, $cap->id, 'Too heavy', [$a->id, $b->id]);
			self::fail('Expected LevelLimitExceeded');
		} catch (LevelLimitExceeded $e) {
			self::assertSame(0.5, $e->excess());
			self::assertStringContainsString('Команда набирает 10,5 балла', $e->getMessage());
			self::assertStringContainsString('лимит турнира 10', $e->getMessage());
			self::assertStringContainsString('@cap 3,5', $e->getMessage());
		}
	}

	public function testHalfLevelBelowPairBonusThresholdGivesNoBonus(): void {
		$t = $this->openTournament(2, '4,4'); // 4+4 and a pair bonus of 1 -> 9
		self::assertSame(9, $t->max_points);
		[$cap, $a] = [$this->player('cap'), $this->player('a')];
		$this->rate($cap, 4);
		$this->rate($a, 3.5);
		$entry = $this->app->teams->createTeam($t->id, $cap->id, 'Mixed', [$a->id]);
		self::assertSame(7.5, $this->app->teams->pointsOf($entry), '3.5 is below the pair bonus level 4');
	}

	public function testCapTypedAsAHalfSum(): void {
		$t = $this->openTournament(3, '10.5');
		self::assertNull($t->reference_team);
		self::assertSame(10.5, $t->max_points);
		self::assertSame('Макс. уровень: 10,5', $t->levelLabel());
		$again = $this->app->tournament_repo->find($t->id);
		self::assertSame(10.5, $again->max_points, 'stored and read back with the half');
	}

	public function testListingAndLineupShowTheHalfSum(): void {
		$t = $this->openTournament(3, '3.5,3.5,3.5');
		$people = [$this->player('cap'), $this->player('a'), $this->player('b')];
		foreach ($people as $p) {
			$this->rate($p, 3.5);
		}
		$this->app->teams->createTeam($t->id, $people[0]->id, 'Halves', [$people[1]->id, $people[2]->id]);
		$info = implode("\n", $this->app->announcer->infoMessages($this->app->tournament_repo->find($t->id)));
		self::assertStringContainsString('Макс. уровень: 10,5', $info);
		self::assertStringContainsString('lvl.10,5', $info);
		self::assertStringNotContainsString('выше уровня', $info);
	}

	public function testDraftCardNamesTheHalfLevels(): void {
		$t = $this->app->tournaments->create(new \P1Bot\Domain\CreateTournament(
			self::CHAT_ID,
			$this->owner->id,
			'Полки',
			'2026-11-14 19:00',
			3,
			'БТР, Тяжёлый БТР, Полутанк',
		));
		self::assertSame('3,3.5,4', $t->reference_team);
		$card = \P1Bot\View\TournamentCard::render($t, $this->owner, null);
		self::assertStringContainsString('Макс. уровень: 10,5', $card);
		self::assertStringContainsString('По игрокам: БТР, Тяжёлый БТР, Полутанк', $card);
	}

	public function testCreateFormTakesHalfLevelsAndHalfSum(): void {
		self::assertNull($this->submitForm($this->owner, [
			'title' => 'Полки',
			'date' => '2026-11-23',
			'time' => '20:00',
			'team_size' => 3,
			'level_mode' => 'players',
			'levels' => [3, 3.5, 4],
			'max_players' => 24,
		]));
		$t = $this->app->tournament_repo->find(1);
		self::assertSame('3,3.5,4', $t->reference_team);
		self::assertSame(10.5, $t->max_points);

		self::assertNull($this->submitForm($this->owner, [
			'title' => 'Сумма',
			'date' => '2026-11-24',
			'time' => '20:00',
			'team_size' => 3,
			'level_mode' => 'sum',
			'points' => '10,5',
			'max_players' => 24,
		]));
		$t = $this->app->tournament_repo->find(2);
		self::assertNull($t->reference_team);
		self::assertSame(10.5, $t->max_points);

		$error = $this->submitForm($this->owner, [
			'title' => 'Плохая',
			'date' => '2026-11-25',
			'time' => '20:00',
			'team_size' => 3,
			'level_mode' => 'sum',
			'points' => 10.25,
			'max_players' => 24,
		]);
		self::assertNotNull($error);
		self::assertStringContainsString('с половинкой', (string) $error);

		$error = $this->submitForm($this->owner, [
			'title' => 'Плохая 2',
			'date' => '2026-11-25',
			'time' => '20:00',
			'team_size' => 3,
			'level_mode' => 'players',
			'levels' => [3, 2.5, 4],
			'max_players' => 24,
		]);
		self::assertNotNull($error);
	}

	public function testCreateFormBootstrapOffersTheNewLevel(): void {
		$token = (string) $this->app->create_form->issueToken($this->owner);
		$boot = $this->app->create_form->bootstrap($this->initDataFor($this->owner), $token);
		self::assertSame(
			[1, 2, 3, 3.5, 4, 5, 6],
			array_column($boot['levels'], 'level'),
		);
		self::assertSame('Тяжёлый БТР', $boot['levels'][3]['name']);
		self::assertSame('Полутанк', $boot['levels'][4]['name']);
	}

	public function testPlayerCardSavesAndOffersTheHalfLevel(): void {
		$vasya = $this->player('vasya');
		$this->app->player_admin->save($this->owner->id, $vasya->id, ['level' => 3.5]);
		self::assertSame(3.5, $this->app->balances->explicitLevel($this->scaleId(), $vasya->id));
		$this->app->player_admin->save($this->owner->id, $vasya->id, ['level' => '4']);
		self::assertSame(4, $this->app->balances->explicitLevel($this->scaleId(), $vasya->id));
		try {
			$this->app->player_admin->save($this->owner->id, $vasya->id, ['level' => 4.5]);
			self::fail('4.5 is not on the scale');
		} catch (ValidationError $e) {
			self::assertStringContainsString('3,5', $e->getMessage());
		}
	}

	public function testPlayersImportReadsAHalfLevel(): void {
		$rows = PlayersImport::parse("Zoloto 3,5\nZoloto2 3.5\nZoloto3 4.5\nZoloto4 4");
		self::assertSame(3.5, $rows[0]['level']);
		self::assertSame('Zoloto', $rows[0]['nick']);
		self::assertSame(3.5, $rows[1]['level']);
		self::assertNull($rows[2]['level']);
		self::assertSame('уровень должен быть от 1 до 6, а указан 4,5.', $rows[2]['error']);
		self::assertSame(4, $rows[3]['level']);

		$reply = $this->say("/players_import\nИгрок Один 3,5");
		self::assertStringContainsString('Тяжёлый БТР (3,5)', $reply);
	}

	public function testHelpLevelListsTheScaleWithTheHalfPoint(): void {
		$help = Levels::name(3.5);
		self::assertSame('Тяжёлый БТР', $help);
		$text = \P1Bot\View\Texts::levels();
		self::assertStringContainsString("3 — БТР (3 балла)\n3,5 — Тяжёлый БТР (3,5 балла)\n4 — Полутанк (4 балла)", $text);
	}
}
