<?php

declare(strict_types=1);

namespace P1Bot\Tests\Unit;

use P1Bot\Domain\Exception\ValidationError;
use P1Bot\Domain\Levels;
use PHPUnit\Framework\TestCase;

class LevelsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Levels::configure([]);
	}

	public function testNames(): void {
		self::assertSame('Пехота', Levels::name(1));
		self::assertSame('Джип', Levels::name(2));
		self::assertSame('БТР', Levels::name(Levels::DEFAULT));
		self::assertSame('Тяжёлый БТР', Levels::name(3.5));
		self::assertSame('Полутанк', Levels::name(4));
		self::assertSame('Танк', Levels::name(5));
		self::assertSame('Тяжёлый танк', Levels::name(6));
		self::assertCount(7, Levels::all());
		self::assertSame([1, 2, 3, 3.5, 4, 5, 6], array_column(Levels::all(), 0));
		self::assertSame(
			['Пехота', 'Джип', 'БТР', 'Тяжёлый БТР', 'Полутанк', 'Танк', 'Тяжёлый танк'],
			Levels::names(),
		);
	}

	public function testConfigureOverridesNames(): void {
		Levels::configure(['level_names' => [
			1 => 'A', 2 => 'B', 3 => 'C', '3.5' => 'CC', 4 => 'D', 5 => 'E', 6 => 'F',
		]]);
		self::assertSame('C', Levels::name(3));
		self::assertSame('CC', Levels::name(3.5));
		self::assertSame(4, Levels::parse('Полутанк'));
		self::assertSame(4, Levels::parse('Вертолёт'));
		self::assertSame(3.5, Levels::parse('Тяжёлый БТР'));
		self::assertSame(3.5, Levels::parse('cc'));
		Levels::configure([]);
		self::assertSame('БТР', Levels::name(3));
	}

	public function testInvalidLevelIsRejected(): void {
		$this->expectException(ValidationError::class);
		Levels::name(7);
	}

	public function testParse(): void {
		self::assertSame(4, Levels::parse('4'));
		self::assertSame(4, Levels::parse('Средний +'));
		self::assertSame(2, Levels::parse('начальный+'));
		self::assertSame(1, Levels::parse('Пехота'));
		self::assertSame(2, Levels::parse('джип'));
		self::assertSame(3, Levels::parse('БТР'));
		self::assertSame(4, Levels::parse('Полутанк'));
		self::assertSame(4, Levels::parse('полутанк'));
		self::assertSame(4, Levels::parse('Вертолёт'), 'the old name keeps working');
		self::assertSame(4, Levels::parse('вертолет'));
		self::assertSame(5, Levels::parse('Танк'));
		self::assertSame(6, Levels::parse('Тяжёлый танк'));
		self::assertSame(6, Levels::parse('тяжелый танк'));
		self::assertSame(4, Levels::parse('БТР+'));
		self::assertNull(Levels::parse('Тяжёлый танк+'));
		self::assertNull(Levels::parse('0'));
		self::assertNull(Levels::parse('нуб'));
	}

	/**
		@dataProvider synonymProvider
	*/
	public function testSynonymsTyposAndPlus(string $input, ?int $expected): void {
		self::assertSame($expected, Levels::parse($input));
	}

	/**
		@return array<string, array{string, ?int}>
	*/
	public function synonymProvider(): array {
		return [
			'слабый' => ['слабый', 1],
			'базовый' => ['Базовый', 1],
			'начинающий+' => ['начинающий+', 2],
			'слабый плюс' => ['слабый плюс', 2],
			'танк' => ['танк', 5],
			'танк+' => ['ТАНК +', 6],
			'typo выскоий' => ['выскоий', 5],
			'typo выскоий+' => ['выскоий+', 6],
			'typo срдений' => ['срдений', 3],
			'средний плюс' => ['Средний Плюс', 4],
			'ё' => ['начальный', 1],
			'double plus' => ['высокий++', null],
			'too short to guess' => ['ср', null],
			'unknown word' => ['нормальный', null],
			'out of range' => ['7', null],
			'high plus beyond max' => ['высокий+', 6],
		];
	}

	public function testDescribeReferenceTeam(): void {
		self::assertSame('БТР, БТР, Полутанк', Levels::describeReferenceTeam([3, 3, 4]));
		self::assertSame('БТР, Тяжёлый БТР, Полутанк', Levels::describeReferenceTeam([3, 3.5, 4]));
	}

	public function testParseReferenceTeamWithSpacesAndPlusWords(): void {
		self::assertSame([3, 3, 4], Levels::parseReferenceTeam('средний средний средний плюс'));
		self::assertSame([6, 3, 2], Levels::parseReferenceTeam('тяжёлый танк, БТР, джип'));
		self::assertSame([1, 6, 3], Levels::parseReferenceTeam('слабый, танк + ,  3'));
		self::assertSame([5, 6], Levels::parseReferenceTeam('Выскоий, выскоий+'));
	}

	public function testParseReferenceTeam(): void {
		self::assertSame([3, 3, 4], Levels::parseReferenceTeam('3,3,4'));
		self::assertSame([3, 3, 4], Levels::parseReferenceTeam('средний, средний; средний+'));
		self::assertSame('3,3,4', Levels::formatReferenceTeam([3, 3, 4]));
	}

	public function testParseReferenceTeamRejectsGarbage(): void {
		$this->expectException(\P1Bot\Domain\Exception\InvalidLevel::class);
		Levels::parseReferenceTeam('3, сильный');
	}

	/**
		@dataProvider tournamentLevelProvider
	*/
	public function testParseTournamentLevel(string $value, int $team_size, ?array $levels, int $max_points): void {
		self::assertSame([$levels, $max_points], Levels::parseTournamentLevel($value, $team_size));
	}

	/**
		@return array<string, array{string, int, ?list<int>, int}>
	*/
	public static function tournamentLevelProvider(): array {
		return [
			'total' => ['10', 3, null, 10],
			'total min' => ['3', 3, null, 3],
			'total max old' => ['18', 3, null, 18],
			'total max' => ['27', 3, null, 27],
			'total for pairs' => [' 7 ', 2, null, 7],
			'names' => ['средний, средний, высокий', 3, [3, 3, 5], 11],
			'digits' => ['3,3,4', 3, [3, 3, 4], 10],
			'mixed and synonyms' => ['Танк, слабый плюс', 2, [5, 2], 7],
			'typos and spaces' => ['выскоий средний +', 2, [5, 4], 10],
			'four plus four plus four' => ['4,4,4', 3, [4, 4, 4], 15],
			'six and six' => ['6,6', 2, [6, 6], 15],
		];
	}

	/**
		@dataProvider badTournamentLevelProvider
	*/
	public function testParseTournamentLevelRejects(string $value, int $team_size, string $reason): void {
		try {
			Levels::parseTournamentLevel($value, $team_size);
			self::fail('expected InvalidLevel');
		} catch (\P1Bot\Domain\Exception\InvalidLevel $e) {
			self::assertStringContainsString($reason, $e->getMessage());
		}
	}

	/**
		@return array<string, array{string, int, string}>
	*/
	public static function badTournamentLevelProvider(): array {
		return [
			'empty' => ['', 3, 'Не указан'],
			'single name is not a shorthand' => ['средний', 3, 'уровней указано 1'],
			'too few' => ['средний, высокий', 3, 'уровней указано 2'],
			'too many' => ['3,3,3,3', 3, 'уровней указано 4'],
			'total too small' => ['2', 3, 'от 3 до 27'],
			'total too big' => ['28', 3, 'от 3 до 27'],
			'digit out of range in list' => ['3, 7', 2, 'Уровня «7» нет'],
			'unknown word' => ['средний, крутой', 2, 'Не понимаю уровень «крутой»'],
		];
	}

	/**
		@dataProvider averageProvider
	*/
	public function testAverageLevel(int $max_points, int $team_size, int $expected): void {
		self::assertSame($expected, Levels::averageLevel($max_points, $team_size));
	}

	/**
		@return array<string, array{int, int, int}>
	*/
	public function averageProvider(): array {
		return [
			'9/3 БТР' => [9, 3, 3],
			'10/3 БТР' => [10, 3, 3],
			'11/3 Полутанк' => [11, 3, 4],
			'7/2 rounds half up' => [7, 2, 4],
			'clamped high' => [30, 4, 6],
		];
	}

	/**
		@dataProvider teamPointsProvider
	*/
	public function testTeamPoints(array $levels, int $expected): void {
		self::assertSame($expected, Levels::teamPoints($levels));
	}

	/**
		@return array<string, array{list<int>, int}>
	*/
	public static function teamPointsProvider(): array {
		return [
			'5+4+2' => [[5, 4, 2], 12],
			'5+3+3' => [[5, 3, 3], 11],
			'4+4+4' => [[4, 4, 4], 15],
			'6+5+1' => [[6, 5, 1], 14],
			'5+5+5' => [[5, 5, 5], 21],
			'6+6' => [[6, 6], 15],
			'4+4+3' => [[4, 4, 3], 12],
			'6+1+1' => [[6, 1, 1], 8],
			'single' => [[5], 5],
			'empty' => [[], 0],
		];
	}

	public function testMaxTeamPoints(): void {
		self::assertSame(6, Levels::maxTeamPoints(1));
		self::assertSame(15, Levels::maxTeamPoints(2));
		self::assertSame(27, Levels::maxTeamPoints(3));
		self::assertSame(270, Levels::maxTeamPoints(12));
	}

	public function testConfigureChangesPairBonus(): void {
		try {
			Levels::configure(['pair_bonus_min_level' => 5, 'pair_bonus_offset' => 3]);
			self::assertSame(11, Levels::teamPoints([5, 4, 2]), '4+2 is below the raised min, no bonus');
			self::assertSame(14, Levels::teamPoints([5, 5, 2]), 'only the 5+5 pair: 12 + 2');
		} finally {
			Levels::configure();
		}
		self::assertSame(12, Levels::teamPoints([5, 4, 2]));
	}

	public function testHalfPointValueAndDisplay(): void {
		self::assertSame(4, Levels::value('4.0'));
		self::assertSame(4, Levels::value(4.0));
		self::assertSame(3.5, Levels::value('3.5'));
		self::assertSame('3,5', Levels::format(3.5));
		self::assertSame('4', Levels::format(4.0));
		self::assertSame('10,5', Levels::format(10.5));
		self::assertSame('3.5', Levels::key(3.5));
		self::assertSame('Тяжёлый БТР (3,5)', Levels::label(3.5));
		self::assertSame('БТР (3)', Levels::label(3));
		self::assertSame('3,5 балла', Levels::pointsLabel(3.5));
		self::assertSame('5 баллов', Levels::pointsLabel(5));
		self::assertSame('1 балл', Levels::pointsLabel(1));
		self::assertTrue(Levels::isValid(3.5));
		self::assertFalse(Levels::isValid(2.5));
		self::assertFalse(Levels::isValid(4.5));
		self::assertFalse(Levels::isValid(0.5));
	}

	/**
		@dataProvider halfPointParseProvider
	*/
	public function testParseHalfPoint(string $input, int|float|null $expected): void {
		self::assertSame($expected, Levels::parse($input));
	}

	/**
		@return array<string, array{string, int|float|null}>
	*/
	public static function halfPointParseProvider(): array {
		return [
			'dot' => ['3.5', 3.5],
			'comma' => ['3,5', 3.5],
			'spaces' => [' 3,5 ', 3.5],
			'name' => ['Тяжёлый БТР', 3.5],
			'name without yo' => ['тяжелый бтр', 3.5],
			'name caps' => ['ТЯЖЁЛЫЙ БТР', 3.5],
			'name glued' => ['тяжелыйбтр', 3.5],
			'typo' => ['тяжелый бтер', 3.5],
			'plain БТР is still 3' => ['БТР', 3],
			'heavy tank is still 6' => ['тяжелый танк', 6],
			'old half-step plus is not a level' => ['тяжёлый БТР+', null],
			'2.5 is not on the scale' => ['2.5', null],
			'4.5 is not on the scale' => ['4,5', null],
			'6.5 is above' => ['6.5', null],
			'3.50 is fine' => ['3.50', 3.5],
		];
	}

	public function testReferenceTeamKeepsHalfPoints(): void {
		self::assertSame([3, 3.5, 4], Levels::parseReferenceTeam('3, 3.5, 4'));
		self::assertSame([3, 3.5, 4], Levels::parseReferenceTeam('БТР, Тяжёлый БТР, Полутанк'));
		self::assertSame([3.5, 3, 6], Levels::parseReferenceTeam('тяжелый бтр бтр тяжелый танк'));
		self::assertSame([3.5, 3.5], Levels::parseReferenceTeam('3.5 3.5'));
		self::assertSame('3,3.5,4', Levels::formatReferenceTeam([3, 3.5, 4]));
		self::assertSame('3.5', Levels::formatReferenceTeam([3.5]));
	}

	public function testTeamPointsWithHalfLevels(): void {
		self::assertSame(10.5, Levels::teamPoints([3.5, 3.5, 3.5]), 'no pair bonus below level 4');
		self::assertSame(10.5, Levels::teamPoints([3.5, 3, 4]), 'a lone 4 has no partner');
		self::assertSame(12.5, Levels::teamPoints([4, 4, 3.5]), '4+4+3.5 plus the 4+4 pair bonus 1');
		self::assertSame(11, Levels::teamPoints([3.5, 3.5, 4]));
		self::assertSame(12, Levels::teamPoints([3.5, 3.5, 5]));
		self::assertSame(7, Levels::teamPoints([3.5, 3.5]));
		self::assertSame(3.5, Levels::teamPoints([3.5]));
		self::assertSame(12, Levels::teamPoints([5, 4, 2]), 'whole sums stay int');
	}

	public function testParseTournamentLevelWithHalfPoints(): void {
		self::assertSame([[3, 3.5, 4], 10.5], Levels::parseTournamentLevel('3, 3.5, 4', 3));
		self::assertSame([[3, 3.5, 4], 10.5], Levels::parseTournamentLevel('БТР, Тяжёлый БТР, Полутанк', 3));
		self::assertSame([[3.5, 3.5, 3.5], 10.5], Levels::parseTournamentLevel('3.5,3.5,3.5', 3));
		self::assertSame([[3.5], 3.5], Levels::parseTournamentLevel('Тяжёлый БТР', 1));
		self::assertSame([null, 10.5], Levels::parseTournamentLevel('10.5', 3));
		self::assertSame([null, 10.5], Levels::parseTournamentLevel('10,5', 3), 'a decimal comma is a total, not two levels');
		self::assertSame([null, 10.5], Levels::parseTournamentLevel(' 10,5 ', 3));
		self::assertSame([[3, 5], 8], Levels::parseTournamentLevel('3,5', 2), 'for a pair «3,5» is still two levels');
		self::assertSame([null, 10], Levels::parseTournamentLevel('10', 3));
	}

	/**
		@dataProvider badHalfPointProvider
	*/
	public function testParseTournamentLevelRejectsBadHalfPoints(string $value, int $team_size, string $reason): void {
		try {
			Levels::parseTournamentLevel($value, $team_size);
			self::fail('expected InvalidLevel');
		} catch (\P1Bot\Domain\Exception\InvalidLevel $e) {
			self::assertStringContainsString($reason, $e->getMessage());
		}
	}

	/**
		@return array<string, array{string, int, string}>
	*/
	public static function badHalfPointProvider(): array {
		return [
			'total not a half' => ['10.3', 3, 'целое число или с половинкой'],
			'total above max' => ['27.5', 3, 'от 3 до 27'],
			'total below min' => ['2.5', 3, 'от 3 до 27'],
			'quarter level' => ['3, 2.5, 4', 3, 'Уровня «2.5» нет'],
			'list of three needs three' => ['3.5,3.5', 3, 'уровней указано 2'],
		];
	}

	public function testAverageLevelOfHalfPointLimit(): void {
		self::assertSame(4, Levels::averageLevel(10.5, 3));
		self::assertSame(3, Levels::averageLevel(10, 3));
	}
}
