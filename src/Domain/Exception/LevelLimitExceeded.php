<?php

declare(strict_types=1);

namespace P1Bot\Domain\Exception;

use P1Bot\Domain\Levels;
use P1Bot\Support\RuPlural;

/**
	Team level sum is above the tournament max_points.
*/
class LevelLimitExceeded extends DomainError {

	/**
		@param list<array{label: string, level: int|float, explicit: bool}> $breakdown
	*/
	public function __construct(
		public int|float $team_points,
		public int|float $max_points,
		public array $breakdown = [],
	) {
		if ($breakdown === []) {
			$excess = $team_points - $max_points;
			parent::__construct(sprintf(
				'Сумма уровней команды %s, а лимит турнира %s: перебор на %s %s.',
				Levels::format($team_points),
				Levels::format($max_points),
				Levels::format($excess),
				RuPlural::points($excess),
			));
			return;
		}
		$parts = [];
		foreach ($breakdown as $row) {
			$bit = sprintf('%s %s', $row['label'], Levels::format($row['level']));
			if (!$row['explicit']) {
				$bit .= sprintf(' — уровень не задан, считаю %s', Levels::format(Levels::DEFAULT));
			}
			$parts[] = $bit;
		}
		parent::__construct(sprintf(
			'Команда набирает %s %s (%s), а лимит турнира %s.',
			Levels::format($team_points),
			RuPlural::points($team_points),
			implode(', ', $parts),
			Levels::format($max_points),
		));
	}

	public function excess(): int|float {
		return Levels::value($this->team_points - $this->max_points);
	}
}
