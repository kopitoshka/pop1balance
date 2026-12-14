<?php

declare(strict_types=1);

namespace P1Bot\Domain;

use P1Bot\Domain\Exception\InvalidLevel;
use P1Bot\Domain\Exception\ValidationError;
use P1Bot\Support\RuPlural;

/**
	Player levels (points) on the scale 1, 2, 3, 3.5, 4, 5, 6 and their Russian names (Пехота…Тяжёлый танк).
	Official names come from config (tournament.level_names) or DEFAULT_NAMES.
	Old names (вертолёт, начальный, средний+, …) stay accepted as synonyms when parsing.

	Points are int when whole and float on a half point (3.5): use value() to normalize a raw
	DB or user number, format() to show it («3,5»). Halves are exact in float, so sums and
	comparisons are safe. The DB stores points as DECIMAL(.., 1).
*/
class Levels {
	public const MIN = 1;
	public const MAX = 6;
	/**
		Level of a player that has no rating in the scale.
	*/
	public const DEFAULT = 3;
	/**
		Allowed player levels in order. 3.5 is «Тяжёлый БТР».
	*/
	public const SCALE = [1, 2, 3, 3.5, 4, 5, 6];
	/**
		Default min level at which a pair gets a bonus (both players).
	*/
	public const PAIR_BONUS_MIN_LEVEL = 4;
	/**
		Default bonus for a strong pair: min(level_i, level_j) minus this offset.
	*/
	public const PAIR_BONUS_OFFSET = 3;

	protected static int|float $pair_bonus_min_level = self::PAIR_BONUS_MIN_LEVEL;
	protected static int|float $pair_bonus_offset = self::PAIR_BONUS_OFFSET;

	/**
		Default official names (with ё). A tournament limit is not named after a class:
		it is shown as «Макс. уровень: 11».
	*/
	public const DEFAULT_NAMES = [
		1 => 'Пехота',
		2 => 'Джип',
		3 => 'БТР',
		'3.5' => 'Тяжёлый БТР',
		4 => 'Полутанк',
		5 => 'Танк',
		6 => 'Тяжёлый танк',
	];

	/**
		Names by level key (see key()).

		@var array<int|string, string>
	*/
	protected static array $names = self::DEFAULT_NAMES;

	/**
		Historical and informal words still accepted when parsing (not shown as official names).
		«танк» is both the official name of level 5 and the old synonym of «высокий».
	*/
	protected const SYNONYMS = [
		'начальный' => 1,
		'слабый' => 1,
		'базовый' => 1,
		'начинающий' => 1,
		'средний' => 3,
		'высокий' => 5,
		'танк' => 5,
		'вертолёт' => 4,
	];

	/**
		Normalizes a raw number (DB decimal string, float, int, «3.5») to int when whole, float otherwise.

		@param int|float|string $raw
	*/
	public static function value(mixed $raw): int|float {
		$number = (float) $raw;
		return $number === floor($number) ? (int) $number : $number;
	}

	/**
		Array key of a level: «4», «3.5».
	*/
	public static function key(int|float $level): string {
		return (string) self::value($level);
	}

	/**
		Shown to people: whole points without decimals, a half with a comma («3,5»).
	*/
	public static function format(int|float $points): string {
		return str_replace('.', ',', (string) self::value($points));
	}

	public static function isValid(int|float $level): bool {
		return in_array(self::value($level), self::SCALE, true);
	}

	public static function assertValid(int|float $level): void {
		if (!self::isValid($level)) {
			throw new ValidationError(sprintf(
				'Уровень должен быть от %s до %s (есть и %s).',
				self::format(self::MIN),
				self::format(self::MAX),
				self::format(3.5),
			));
		}
	}

	public static function name(int|float $level): string {
		self::assertValid($level);
		return self::$names[self::key($level)];
	}

	/**
		«Тяжёлый БТР (3,5)», «Танк (5)» as shown in /level and /players.
	*/
	public static function label(int|float $level): string {
		return self::name($level) . ' (' . self::format($level) . ')';
	}

	/**
		«3,5 балла», «5 баллов», «1 балл».
	*/
	public static function pointsLabel(int|float $points): string {
		return self::format($points) . ' ' . RuPlural::points($points);
	}

	/**
		The scale in order as level and official name pairs.

		@return list<array{0: int|float, 1: string}>
	*/
	public static function all(): array {
		$list = [];
		foreach (self::SCALE as $level) {
			$list[] = [$level, self::$names[self::key($level)]];
		}
		return $list;
	}

	/**
		@return list<string> official names in scale order
	*/
	public static function names(): array {
		return array_column(self::all(), 1);
	}

	/**
		Accepts "4", "3.5", "3,5", official names («Полутанк», «Тяжёлый БТР»), old names ("вертолёт",
		"средний+", "Средний плюс"), synonyms ("слабый" = Пехота, "танк" = Танк) and small typos ("выскоий+").
		Returns null if not recognised, ambiguous, or not on the scale.
	*/
	public static function parse(string $value): int|float|null {
		$number = self::parseNumber($value);
		if ($number !== null) {
			return self::isValid($number) ? $number : null;
		}
		$value = self::normalize($value);
		if ($value === '') {
			return null;
		}

		$plus = str_ends_with($value, '+');
		$word = $plus ? substr($value, 0, -1) : $value;
		if ($word === '' || str_contains($word, '+')) {
			return null;
		}
		$base = self::wordMap()[$word] ?? self::fuzzyWord($word);
		if ($base === null) {
			return null;
		}
		$level = $plus ? $base + 1 : $base;
		return self::isValid($level) ? self::value($level) : null;
	}

	/**
		A plain number with a dot or a comma as the decimal mark: "4", "3.5", "3,5".
	*/
	protected static function parseNumber(string $value): int|float|null {
		if (preg_match('/^\s*(\d+(?:[.,]\d+)?)[.!]*\s*$/u', $value, $m) !== 1) {
			return null;
		}
		return self::value(str_replace(',', '.', $m[1]));
	}

	/**
		Official names (normalized) plus SYNONYMS. «тяжёлый танк» is stored without spaces or ё.
		@return array<string, int|float>
	*/
	protected static function wordMap(): array {
		$map = [];
		foreach (self::SYNONYMS as $word => $level) {
			$map[self::normalize($word)] = $level;
		}
		foreach ([self::DEFAULT_NAMES, self::$names] as $set) {
			foreach ($set as $level => $name) {
				$key = self::normalize($name);
				if ($key !== '') {
					$map[$key] = self::value($level);
				}
			}
		}
		return $map;
	}

	/**
		Tournament level (= the maximum team level), as typed by a user:
		 - one number: the total points per team (max_points), from teamSize×1 to maxTeamPoints(teamSize),
		   a half point is allowed: "10", "10.5" ("10,5" too when it cannot be a list of levels);
		 - levels of all players, exactly teamSize of them: "БТР, БТР, Танк", "3,3,5", "3, 3.5, 5"
		   (max_points uses teamPoints). A comma separates levels, so write a half level as «3.5» or by name.
		A single level name is a list of one, so it only fits a team of one.

		@return array{0: list<int|float>|null, 1: int|float} [levels or null for a plain total, max_points]
		@throws InvalidLevel with a short reason; callers add the usage help
	*/
	public static function parseTournamentLevel(string $value, int $team_size): array {
		$value = self::decimalCommaTotal($value, $team_size);
		$parts = self::tokens($value);
		if ($parts === []) {
			throw new InvalidLevel('Не указан уровень турнира.');
		}
		if (count($parts) === 1 && $team_size > 1 && preg_match('/^\d+(\.\d+)?$/', $parts[0]) === 1) {
			$total = self::value($parts[0]);
			$min = $team_size * self::MIN;
			$max = self::maxTeamPoints($team_size);
			if (fmod($total * 2, 1) !== 0.0) {
				throw new InvalidLevel('Сумма баллов — целое число или с половинкой, например 10 или 10,5.');
			}
			if ($total < $min || $total > $max) {
				throw new InvalidLevel(sprintf(
					'Уровень %s не подходит: для команды из %d %s сумма баллов должна быть от %s до %s.',
					self::format($total),
					$team_size,
					RuPlural::choose($team_size, ['игрока', 'игроков', 'игроков']),
					self::format($min),
					self::format($max),
				));
			}
			return [null, $total];
		}

		$levels = [];
		foreach ($parts as $part) {
			$level = self::parse($part);
			if ($level === null) {
				throw new InvalidLevel(preg_match('/^\d+(\.\d+)?$/', $part) === 1
					? sprintf('Уровня «%s» нет: уровни игроков — от %d до %d, есть и 3,5.', $part, self::MIN, self::MAX)
					: sprintf('Не понимаю уровень «%s».', $part));
			}
			$levels[] = $level;
		}
		if (count($levels) !== $team_size) {
			throw new InvalidLevel(sprintf(
				'В команде %d %s, а уровней указано %d. Перечисли уровни всех игроков или напиши одним числом сумму баллов на команду.',
				$team_size,
				RuPlural::choose($team_size, ['игрок', 'игрока', 'игроков']),
				count($levels),
			));
		}
		return [$levels, self::teamPoints($levels)];
	}

	/**
		«10,5» typed as a total points cap is one number with a decimal comma, not the levels 10 and 5.
		It stays a list when both parts are levels and their count is the team size ("3,5" for two players).
		Only a half point counts as a decimal comma here.
	*/
	protected static function decimalCommaTotal(string $value, int $team_size): string {
		$value = trim($value);
		if ($team_size <= 1 || preg_match('/^\d+,5$/', $value) !== 1) {
			return $value;
		}
		$parts = explode(',', $value);
		if (count($parts) === $team_size && self::parse($parts[0]) !== null && self::parse($parts[1]) !== null) {
			return $value;
		}
		return str_replace(',', '.', $value);
	}

	/**
		Parses a list of levels: "3,3,4", "БТР, БТР, Полутанк", "средний средний средний плюс", "3, 3.5, 4".

		@return list<int|float>
	*/
	public static function parseReferenceTeam(string $value): array {
		$parts = self::tokens($value);
		if ($parts === []) {
			throw new InvalidLevel('Не указан уровень турнира.');
		}
		$levels = [];
		foreach ($parts as $part) {
			$level = self::parse($part);
			if ($level === null) {
				throw new InvalidLevel(sprintf(
					'Не понимаю уровень «%s». Уровни: %s.',
					$part,
					implode(', ', self::$names),
				));
			}
			$levels[] = $level;
		}
		return $levels;
	}

	/**
		@return list<string> words/digits, with "+" / "плюс" attached to the previous word
	*/
	protected static function tokens(string $value): array {
		$tokens = preg_split('/[\s,;]+/u', mb_strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$parts = [];
		foreach ($tokens as $token) {
			if (($token === '+' || $token === 'плюс') && $parts !== []) {
				$parts[count($parts) - 1] .= '+';
				continue;
			}
			$parts[] = $token;
		}
		return self::mergeNamedPhrases($parts);
	}

	/**
		Joins adjacent tokens that together are an official name («тяжёлый» + «танк»).
		Longest match wins. A trailing «+» stays on the last word of the phrase.

		@param list<string> $parts
		@return list<string>
	*/
	protected static function mergeNamedPhrases(array $parts): array {
		if ($parts === []) {
			return [];
		}
		$map = self::wordMap();
		$out = [];
		$n = count($parts);
		$i = 0;
		while ($i < $n) {
			$used = 1;
			for ($len = $n - $i; $len >= 2; $len--) {
				$chunk = array_slice($parts, $i, $len);
				$last = $chunk[$len - 1];
				$plus = str_ends_with($last, '+');
				if ($plus) {
					$chunk[$len - 1] = substr($last, 0, -1);
				}
				$key = self::normalize(implode(' ', $chunk));
				if ($key !== '' && isset($map[$key])) {
					$used = $len;
					break;
				}
			}
			$out[] = implode(' ', array_slice($parts, $i, $used));
			$i += $used;
		}
		return $out;
	}

	/**
		"БТР, БТР, Полутанк"

		@param list<int|float> $levels
	*/
	public static function describeReferenceTeam(array $levels): string {
		return implode(', ', array_map([self::class, 'name'], $levels));
	}

	protected static function normalize(string $value): string {
		$value = mb_strtolower(trim($value));
		$value = str_replace('ё', 'е', $value);
		$value = (string) preg_replace('/\s*(плюс|\+)\s*$/u', '+', $value);
		$value = (string) preg_replace('/[\s«»"\'.!]+/u', '', $value);
		return $value;
	}

	/**
		Closest known word within a small edit distance; null when nothing is close or it is ambiguous.
	*/
	protected static function fuzzyWord(string $word): int|float|null {
		$length = mb_strlen($word);
		if ($length < 5) {
			return null;
		}
		$max_distance = $length >= 7 ? 2 : 1;
		$target = self::singleByte($word);
		$best = null;
		$best_distance = PHP_INT_MAX;
		$ambiguous = false;
		foreach (self::wordMap() as $candidate => $level) {
			$distance = self::distance($target, self::singleByte($candidate));
			if ($distance < $best_distance) {
				[$best, $best_distance, $ambiguous] = [$level, $distance, false];
			} elseif ($distance === $best_distance && $level !== $best) {
				$ambiguous = true;
			}
		}
		return $best_distance <= $max_distance && !$ambiguous ? $best : null;
	}

	/**
		Optimal string alignment distance (a swap of neighbours counts as one edit).
	*/
	protected static function distance(string $a, string $b): int {
		$n = strlen($a);
		$m = strlen($b);
		$d = [];
		for ($i = 0; $i <= $n; $i++) {
			$d[$i][0] = $i;
		}
		for ($j = 0; $j <= $m; $j++) {
			$d[0][$j] = $j;
		}
		for ($i = 1; $i <= $n; $i++) {
			for ($j = 1; $j <= $m; $j++) {
				$cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
				$d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
				if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
					$d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
				}
			}
		}
		return $d[$n][$m];
	}

	/**
		One byte per letter so byte-level distance equals letter-level distance.
	*/
	protected static function singleByte(string $s): string {
		return (string) mb_convert_encoding($s, 'Windows-1251', 'UTF-8');
	}

	/**
		Canonical storage form of a reference team: "3,3,4", "3,3.5,4" (a dot inside, a comma between).

		@param list<int|float> $levels
	*/
	public static function formatReferenceTeam(array $levels): string {
		return implode(',', array_map([self::class, 'key'], $levels));
	}

	/**
		Apply pair-bonus thresholds from config (or restore the defaults).

		@param array<string, mixed> $tournament the 'tournament' section of config.php
	*/
	public static function configure(array $tournament = []): void {
		self::$pair_bonus_min_level = self::value($tournament['pair_bonus_min_level'] ?? self::PAIR_BONUS_MIN_LEVEL);
		self::$pair_bonus_offset = self::value($tournament['pair_bonus_offset'] ?? self::PAIR_BONUS_OFFSET);
		self::$names = self::parseNames($tournament['level_names'] ?? null);
	}

	/**
		@param mixed $raw tournament.level_names: a map level => label (keys 1, 2, 3, '3.5', 4, 5, 6),
			or null to use the defaults; a missing or empty label falls back to the default name
		@return array<int|string, string>
	*/
	protected static function parseNames(mixed $raw): array {
		if (!is_array($raw)) {
			return self::DEFAULT_NAMES;
		}
		$names = [];
		foreach (self::SCALE as $level) {
			$key = self::key($level);
			$label = trim((string) ($raw[$key] ?? ''));
			$names[$key] = $label === '' ? self::DEFAULT_NAMES[$key] : $label;
		}
		return $names;
	}

	public static function pairBonusMinLevel(): int|float {
		return self::$pair_bonus_min_level;
	}

	public static function pairBonusOffset(): int|float {
		return self::$pair_bonus_offset;
	}

	/**
		Team strength: the sum of player levels plus a bonus for every unordered
		pair where both levels are at least the configured min (default 4).
		The bonus of a pair is min(level_i, level_j) minus the offset (default 3).
		Self-pairs are not counted.

		@param list<int|float> $levels
	*/
	public static function teamPoints(array $levels): int|float {
		$sum = 0;
		$n = count($levels);
		$min_level = self::$pair_bonus_min_level;
		$offset = self::$pair_bonus_offset;
		for ($i = 0; $i < $n; $i++) {
			$sum += $levels[$i];
			for ($j = $i + 1; $j < $n; $j++) {
				if ($levels[$i] >= $min_level && $levels[$j] >= $min_level) {
					$sum += min($levels[$i], $levels[$j]) - $offset;
				}
			}
		}
		return self::value($sum);
	}

	/**
		Strongest possible team of this size (every player at MAX, with pair bonuses).
	*/
	public static function maxTeamPoints(int $team_size): int|float {
		if ($team_size <= 0) {
			return 0;
		}
		return self::teamPoints(array_fill(0, $team_size, self::MAX));
	}

	/**
		Average class of a limit: round(max_points / team_size), e.g. 10/3 -> 3 (БТР), 11/3 -> 4 (Полутанк).
		Shown names of that class are for players; a tournament limit is displayed as «Макс. уровень: 11».
	*/
	public static function averageLevel(int|float $max_points, int $team_size): int {
		$level = (int) round($max_points / $team_size);
		return max(self::MIN, min(self::MAX, $level));
	}
}
