<?php

declare(strict_types=1);

namespace P1Bot\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use P1Bot\Domain\Lineup;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\SoloPlayer;
use P1Bot\Domain\Model\Team;
use P1Bot\Domain\Model\TeamEntry;
use P1Bot\Domain\Model\TeamMember;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\TeamStatus;
use P1Bot\Domain\TournamentStatus;
use P1Bot\View\AnnouncementView;
use PHPUnit\Framework\TestCase;

class AnnouncementViewTest extends TestCase {

	public function testFullAnnouncement(): void {
		$utc = new DateTimeZone('UTC');
		$starts = new DateTimeImmutable('2026-11-14 16:00:00', $utc);
		$t = new Tournament(
			7,
			-100,
			1,
			'Кубок <выходного>',
			$starts,
			2,
			1,
			'3,4',
			7,
			4,
			TournamentStatus::REGISTRATION,
			null,
			null,
		);
		$t->number = 2; // global number (= id) shown on the card

		$players = [1 => new Player(1, 10, 'andrey', 'Андрей')];
		for ($i = 2; $i <= 9; $i++) {
			$players[$i] = new Player($i, 10 + $i, 'p' . $i, 'P' . $i);
		}
		$team = static function (
			int $id,
			string $name,
			array $member_ids,
			string $status = TeamStatus::REGISTERED,
			?string $letter = null,
		) use ($starts): TeamEntry {
			$members = array_map(static fn (int $p): TeamMember => new TeamMember($id, 7, $p), $member_ids);
			return new TeamEntry(new Team($id, 7, $member_ids[0], $name, $status, $starts, $starts, $letter), $members);
		};
		$lineup = Lineup::compute(
			4,
			[
				$team(1, 'Wolves', [2, 3], TeamStatus::REGISTERED, 'C'),
				$team(2, 'Bears', [4, 5], TeamStatus::REGISTERED, 'A'),
				$team(3, 'Late', [6, 7], TeamStatus::REGISTERED, 'B'),
			],
			[new SoloPlayer(7, 8, $starts)],
			[$team(4, 'Forming', [9], TeamStatus::FORMING)],
		);

		$text = (new AnnouncementView('pop1_bot', $players))->render($t, $lineup);

		self::assertStringContainsString('🏆 <b>Кубок &lt;выходного&gt;</b> · №2', $text);
		self::assertStringContainsString('🗓 14.11.2026 ⏰ 19:00 МСК', $text);
		self::assertStringContainsString('👤 Организатор: <a href="https://t.me/andrey">@andrey</a>', $text);
		self::assertStringContainsString('⚖️ Макс. уровень: 7', $text);
		self::assertStringContainsString('👥 Команды по 2 игрока', $text);
		self::assertStringContainsString('🟢 Идёт регистрация', $text);
		self::assertStringContainsString('🎟 Занято 4/4 · запас 4', $text);
		self::assertStringContainsString(
			"<blockquote>A. <b>Bears</b> · lvl.6\n👑 <a href=\"https://t.me/p4\">@p4</a>, <a href=\"https://t.me/p5\">@p5</a>\n\nC. <b>Wolves</b> · lvl.6\n👑 <a href=\"https://t.me/p2\">@p2</a>, <a href=\"https://t.me/p3\">@p3</a></blockquote>",
			$text,
		);
		self::assertStringNotContainsString('Команды:', $text);
		self::assertStringNotContainsString('blockquote expandable', $text);
		self::assertStringContainsString("⏳ <b>Запас:</b>\nB. <b>Late</b> · lvl.6\n👑 <a href=\"https://t.me/p6\">@p6</a>, <a href=\"https://t.me/p7\">@p7</a>\n?. <b>Forming</b> · lvl.3\n👑 <a href=\"https://t.me/p9\">@p9</a>\n🙋 Соло: <a href=\"https://t.me/p8\">@p8</a>", $text);
		self::assertStringNotContainsString('Собираются', $text);
		self::assertStringNotContainsString('собирается', $text);
		self::assertDoesNotMatchRegularExpression('/БТР \(3\)/u', $text, 'individual player levels are not shown');
		self::assertStringContainsString('в личке у @pop1_bot', $text);
	}

	public function testClosedTournamentHasStatusLineAndNoCallToAction(): void {
		$starts = new DateTimeImmutable('2026-11-14 16:00:00', new DateTimeZone('UTC'));
		$t = new Tournament(1, -100, 1, 'Кубок', $starts, 3, null, null, null, 24, TournamentStatus::CLOSED, 5, null);
		$text = (new AnnouncementView('pop1_bot', []))->render($t, Lineup::compute(24, [], []));
		self::assertStringContainsString('🔒 Регистрация закрыта', $text);
		self::assertStringContainsString('без ограничения по уровню', $text);
		self::assertStringNotContainsString('Записаться', $text);
	}

	public function testListBlockShowsEmptyHintAndFooter(): void {
		$starts = new DateTimeImmutable('2026-11-14 16:00:00', new DateTimeZone('UTC'));
		$t = new Tournament(3, -100, 1, 'Кубок', $starts, 3, null, null, null, 24, TournamentStatus::DRAFT, null, null);
		$text = (new AnnouncementView('pop1_bot', []))->listBlock($t, Lineup::compute(24, [], []), 4000, 'подвал');
		self::assertStringContainsString('📝 Черновик', $text);
		self::assertStringContainsString('<i>Пока никто не записался.</i>', $text);
		self::assertStringEndsWith("\n\nподвал", $text);
	}

	public function testLongLineupIsCutWithHintAndFullMessagesSplit(): void {
		$starts = new DateTimeImmutable('2026-11-14 16:00:00', new DateTimeZone('UTC'));
		$t = new Tournament(
			9,
			-100,
			1,
			'Большой кубок',
			$starts,
			4,
			null,
			null,
			null,
			400,
			TournamentStatus::REGISTRATION,
			null,
			null,
		);
		$t->number = 1;
		$players = [];
		$teams = [];
		$pid = 1;
		for ($i = 1; $i <= 100; $i++) {
			$ids = [];
			for ($k = 0; $k < 4; $k++) {
				$ids[] = ++$pid;
				$players[$pid] = new Player($pid, 1000 + $pid, 'player_with_long_name_' . $pid, 'P');
			}
			$members = array_map(static fn (int $p): TeamMember => new TeamMember($i, 9, $p), $ids);
			$teams[] = new TeamEntry(
				new Team($i, 9, $ids[0], 'Команда номер ' . $i, TeamStatus::REGISTERED, $starts, $starts, $i <= 26 ? chr(64 + $i) : null),
				$members,
			);
		}
		$lineup = Lineup::compute(400, $teams, []);
		$view = new AnnouncementView('pop1_bot', $players);

		$block = $view->listBlock($t, $lineup, 4000);
		self::assertLessThanOrEqual(4000, mb_strlen($block));
		self::assertMatchesRegularExpression('~<i>…и ещё \d+ строк[аи]?\. Полный состав: /tournaments 1</i>$~u', $block);
		self::assertStringContainsString('A. <b>Команда номер 1</b>', $block);
		self::assertSame(substr_count($block, '<b>'), substr_count($block, '</b>'), 'no broken tags');
		self::assertSame(substr_count($block, '<blockquote'), substr_count($block, '</blockquote>'), 'blockquote stays whole');
		self::assertStringNotContainsString('blockquote expandable', $block);
		$hint_pos = strpos($block, '<i>…и ещё');
		$close_pos = strrpos(substr($block, 0, $hint_pos), '</blockquote>');
		self::assertNotFalse($close_pos, 'blockquote is closed before the cut hint');

		$announcement = $view->render($t, $lineup);
		self::assertLessThanOrEqual(4000, mb_strlen($announcement));
		self::assertStringEndsWith('жми кнопку ниже 👇', $announcement);

		$messages = $view->fullMessages($t, $lineup);
		self::assertGreaterThan(1, count($messages));
		foreach ($messages as $m) {
			self::assertLessThanOrEqual(4000, mb_strlen($m));
			self::assertSame(substr_count($m, '<blockquote'), substr_count($m, '</blockquote>'), 'blockquote not split mid-tag');
			self::assertStringNotContainsString('blockquote expandable', $m);
		}
		self::assertStringContainsString('?. <b>Команда номер 100</b>', end($messages));
	}

	public function testOverLimitMarkOnATeam(): void {
		$starts = new \DateTimeImmutable('2026-11-14 16:00:00', new \DateTimeZone('UTC'));
		$t = new Tournament(1, -100, 1, 'Кубок', $starts, 2, 1, '3,3', 6, 24, TournamentStatus::REGISTRATION, null, null);
		$team = new Team(1, 1, 1, 'Драконы', TeamStatus::REGISTERED, $starts, $starts, 'A');
		$entry = new TeamEntry($team, [new TeamMember(1, 1, 1), new TeamMember(1, 1, 2)]);
		$players = [
			1 => new Player(1, 11, 'a', 'A'),
			2 => new Player(2, 12, 'b', 'B'),
		];
		$view = new AnnouncementView('pop1_bot', $players, [1 => 5, 2 => 5]);
		$text = $view->lineupText(\P1Bot\Domain\Lineup::compute(24, [$entry], []), $t);
		self::assertStringContainsString("A. <b>Драконы</b> · lvl.12 ⚠️ выше уровня\n👑 <a href=\"https://t.me/a\">@a</a>, <a href=\"https://t.me/b\">@b</a>", $text);
	}

	public function testTeamsAreListedByLetter(): void {
		$starts = new DateTimeImmutable('2026-11-14 16:00:00', new DateTimeZone('UTC'));
		$t = new Tournament(1, -100, 1, 'Кубок', $starts, 2, 1, '3,3', 6, 24, TournamentStatus::REGISTRATION, null, null);
		$now = $starts;
		$make = static function (int $id, string $name, ?string $letter) use ($now): TeamEntry {
			$team = new Team($id, 1, $id, $name, TeamStatus::REGISTERED, $now, $now, $letter);
			return new TeamEntry($team, [new TeamMember($id, 1, $id), new TeamMember($id, 1, $id + 10)]);
		};
		$c = $make(1, 'Чарли', 'C');
		$none = $make(2, 'Без буквы', null);
		$a = $make(3, 'Альфа', 'A');
		$players = [];
		foreach ([1, 11, 2, 12, 3, 13] as $id) {
			$players[$id] = new Player($id, 100 + $id, 'p' . $id, 'P' . $id);
		}
		$view = new AnnouncementView('pop1_bot', $players, []);
		$text = $view->lineupText(Lineup::compute(24, [$c, $none, $a], []), $t);
		$pos_a = strpos($text, 'A. <b>Альфа</b>');
		$pos_c = strpos($text, 'C. <b>Чарли</b>');
		$pos_none = strpos($text, '?. <b>Без буквы</b>');
		self::assertNotFalse($pos_a);
		self::assertNotFalse($pos_c);
		self::assertNotFalse($pos_none);
		self::assertLessThan($pos_c, $pos_a);
		self::assertLessThan($pos_none, $pos_c);
	}
}
