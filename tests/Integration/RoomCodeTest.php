<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\App\RoomCode;
use P1Bot\App\WebAppFormError;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Support\DateFormat;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	«🔑 Отправить код»: the window, the button, the popup backend, recipients, texts, the queue and the report.
*/
class RoomCodeTest extends IntegrationTestCase {

	protected function config(): array {
		$c = parent::config();
		$c['telegram']['webhook_url'] = 'https://pop1.example.com/webhook.php';
		// Small batches and no pause: the queue is exercised without waiting.
		$c['room_code'] = ['send_before_minutes' => 60, 'batch_size' => 2, 'batch_pause_ms' => 0];
		return $c;
	}

	/**
		A tournament that starts in $minutes minutes.
	*/
	protected function startsIn(int $minutes, int $team_size = 2, int $max_players = 24): Tournament {
		$t = $this->openTournament($team_size, '3,3', $max_players);
		$this->db->run(
			'UPDATE tournaments SET starts_at = :s WHERE id = :id',
			['s' => DateFormat::toDb($this->clock->now()->modify('+' . $minutes . ' minutes')), 'id' => $t->id],
		);
		return $this->app->tournaments->get($t->id);
	}

	protected function reachable(string $name): Player {
		$player = $this->player($name);
		$this->app->players->markDmStarted($player->id, $this->clock->now());
		return $player;
	}

	protected function tokenFor(Player $who, Tournament $t): string {
		$button = $this->app->room_form->button($who, $this->tgIdOf($who), $t->id);
		self::assertIsArray($button);
		self::assertSame('🔑 Отправить код', $button['text']);
		self::assertStringStartsWith('https://pop1.example.com/webapp/room.html?ctx=', $button['web_app']['url']);
		parse_str((string) parse_url($button['web_app']['url'], PHP_URL_QUERY), $q);
		return (string) $q['ctx'];
	}

	/**
		@return list<array<string, mixed>> DMs to the player
	*/
	protected function dmsTo(Player $player): array {
		return array_values(array_filter($this->http->sent('sendMessage'), fn (array $r): bool => $r['chat_id'] === $this->tgIdOf($player)));
	}

	/**
		Sends $code as $who through the popup backend and delivers the queue.
	*/
	protected function sendCode(Player $who, Tournament $t, string $code): array {
		$result = $this->app->room_form->send($this->initDataFor($who), $this->tokenFor($who, $t), $code);
		$this->app->room_code->processPending();
		return $result;
	}

	public function testWindowOpensAnHourBeforeTheStartAndClosesWhenTheTournamentIsOver(): void {
		$t = $this->startsIn(61);
		self::assertSame(RoomCode::EARLY, $this->app->room_code->window($t));
		self::assertSame('Код можно отправить не раньше чем за час до начала.', $this->app->room_code->windowError($t));
		$t = $this->startsIn(60);
		self::assertSame(RoomCode::OPEN, $this->app->room_code->window($t), 'exactly 60 minutes before the start');
		self::assertNull($this->app->room_code->windowError($t));
		$this->db->run('UPDATE tournaments SET starts_at = :s WHERE id = :id', ['s' => DateFormat::toDb($this->clock->now()->modify('-30 minutes')), 'id' => $t->id]);
		$this->db->run("UPDATE tournaments SET status = 'running' WHERE id = :id", ['id' => $t->id]);
		self::assertSame(RoomCode::OPEN, $this->app->room_code->window($this->app->tournaments->get($t->id)), 'a running tournament still allows it');
		foreach (['finished', 'cancelled'] as $status) {
			$this->db->run('UPDATE tournaments SET status = :s WHERE id = :id', ['s' => $status, 'id' => $t->id]);
			$over = $this->app->tournaments->get($t->id);
			self::assertSame(RoomCode::OVER, $this->app->room_code->window($over), $status);
			self::assertSame('Турнир уже завершён или отменён, код отправить нельзя.', $this->app->room_code->windowError($over));
		}
	}

	public function testWindowLengthIsConfigurable(): void {
		$t = $this->startsIn(100);
		$app = $this->app;
		$long = new RoomCode(
			new \P1Bot\Repository\RoomCodeRepository($this->db),
			$app->players,
			$app->team_repo,
			$app->teams,
			$app->tournaments,
			$app->access,
			$app->telegram,
			$this->clock,
			$app->logger,
			'pop1_bot',
			120,
		);
		self::assertSame(RoomCode::OPEN, $long->window($t));
		self::assertSame(RoomCode::EARLY, $this->app->room_code->window($t), 'the default is an hour');
		self::assertSame('2 часа', $long->beforeLabel());
		$ninety = new RoomCode(
			new \P1Bot\Repository\RoomCodeRepository($this->db),
			$app->players,
			$app->team_repo,
			$app->teams,
			$app->tournaments,
			$app->access,
			$app->telegram,
			$this->clock,
			$app->logger,
			'pop1_bot',
			90,
		);
		self::assertSame('Код можно отправить не раньше чем за 90 минут до начала.', $ninety->windowError($this->startsIn(200)));
	}

	protected function say(Player $from, string $text): void {
		$this->http->reset();
		$this->dispatch($this->privateMessage($from, $text));
	}

	public function testButtonInThePrivateCardIsAMiniAppButtonInTheWindowAndAnAlertButtonBefore(): void {
		$t = $this->startsIn(120);
		$this->say($this->owner, '/start t_' . $t->id);
		$buttons = $this->http->sent('sendMessage');
		$flat = [];
		foreach (end($buttons)['reply_markup']['inline_keyboard'] as $row) {
			foreach ($row as $b) {
				$flat[$b['text']] = $b;
			}
		}
		self::assertSame('rcode:' . $t->id, $flat['🔑 Отправить код']['callback_data']);

		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'rcode:' . $t->id));
		$answers = $this->http->sent('answerCallbackQuery');
		self::assertSame('Код можно отправить не раньше чем за час до начала.', end($answers)['text']);
		self::assertTrue(end($answers)['show_alert']);
		self::assertSame([], $this->http->sent('sendMessage'));

		$this->db->run('UPDATE tournaments SET starts_at = :s WHERE id = :id', ['s' => DateFormat::toDb($this->clock->now()->modify('+30 minutes')), 'id' => $t->id]);
		$this->http->reset();
		$this->say($this->owner, '/start t_' . $t->id);
		$sent = $this->http->sent('sendMessage');
		$flat = [];
		foreach (end($sent)['reply_markup']['inline_keyboard'] as $row) {
			foreach ($row as $b) {
				$flat[$b['text']] = $b;
			}
		}
		self::assertStringStartsWith('https://pop1.example.com/webapp/room.html?ctx=', $flat['🔑 Отправить код']['web_app']['url']);

		// A stale plain button pressed inside the window gets the Mini App button.
		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'rcode:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		self::assertSame('Открой окно отправки кода:', end($sent)['text']);
		self::assertStringContainsString('/webapp/room.html?ctx=', end($sent)['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
	}

	public function testListButtonAndNoButtonForAPlayer(): void {
		$t = $this->startsIn(30);
		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		$rows = end($sent)['reply_markup']['inline_keyboard'];
		$room = $rows[count($rows) - 2][0];
		self::assertSame('🔑 Отправить код', $room['text']);
		self::assertArrayHasKey('web_app', $room);
		self::assertSame('➕ Добавить команду', $rows[count($rows) - 1][0]['text'], 'the add button stays last');

		$player = $this->player('plain');
		$this->http->reset();
		$this->say($player, '/start t_' . $t->id);
		$sent = $this->http->sent('sendMessage');
		self::assertStringNotContainsString('rcode', json_encode(end($sent)['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE));
		self::assertStringNotContainsString('room.html', json_encode(end($sent)['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE));
	}

	public function testOnlyAManagerCanOpenOrSend(): void {
		$t = $this->startsIn(30);
		$token = $this->tokenFor($this->owner, $t);
		$stranger = $this->player('stranger');
		foreach (['bootstrap', 'send'] as $op) {
			try {
				$op === 'bootstrap'
					? $this->app->room_form->bootstrap($this->initDataFor($stranger), $token)
					: $this->app->room_form->send($this->initDataFor($stranger), $token, 'ABC123');
				self::fail('another user opened the popup');
			} catch (WebAppFormError $e) {
				self::assertSame(WebAppFormError::FORBIDDEN, $e->reason);
			}
		}
		// A button of someone who is not a manager is refused too (the right is checked, not the token).
		$button = $this->app->room_form->button($stranger, $this->tgIdOf($stranger), $t->id);
		parse_str((string) parse_url($button['web_app']['url'], PHP_URL_QUERY), $q);
		try {
			$this->app->room_form->send($this->initDataFor($stranger), (string) $q['ctx'], 'ABC123');
			self::fail('not a manager');
		} catch (WebAppFormError $e) {
			self::assertSame('Код комнаты отправляет только организатор или главный админ.', $e->getMessage());
		}
		self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'));
		self::assertTrue($this->app->room_form->bootstrap($this->initDataFor($this->owner), $token)['ok']);

		$organizer = $this->player('org_two');
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :id', ['o' => $organizer->id, 'id' => $t->id]);
		self::assertTrue($this->app->room_form->bootstrap($this->initDataFor($organizer), $this->tokenFor($organizer, $t))['ok'], 'the organizer may');
	}

	public function testRefusedOutsideTheWindow(): void {
		$t = $this->startsIn(30);
		$token = $this->tokenFor($this->owner, $t);
		$this->db->run('UPDATE tournaments SET starts_at = :s WHERE id = :id', ['s' => DateFormat::toDb($this->clock->now()->modify('+90 minutes')), 'id' => $t->id]);
		try {
			$this->app->room_form->send($this->initDataFor($this->owner), $token, 'ABC123');
			self::fail('too early');
		} catch (WebAppFormError $e) {
			self::assertSame('Код можно отправить не раньше чем за час до начала.', $e->getMessage());
		}
		self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'));
	}

	public function testCodeIsValidatedAndSentInUpperCase(): void {
		$t = $this->startsIn(30);
		$player = $this->reachable('gamer');
		$this->app->teams->joinSolo($t->id, $player->id);
		$token = $this->tokenFor($this->owner, $t);
		$init = $this->initDataFor($this->owner);
		foreach (['', 'ABC12', 'ABC1234', 'ABC 12', 'ABC-12', 'ЖЖЖЖЖЖ', 'abc12é'] as $bad) {
			try {
				$this->app->room_form->send($init, $token, $bad);
				self::fail('accepted «' . $bad . '»');
			} catch (WebAppFormError $e) {
				self::assertSame('Код комнаты — ровно 6 символов: латинские буквы и цифры.', $e->getMessage(), $bad);
				self::assertSame('code', $e->field);
			}
		}
		self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'), 'nothing is queued for a bad code');
		self::assertSame(RoomCode::normalize(' 6ffba4 '), '6FFBA4');
		self::assertNull(RoomCode::normalize('6FFBA'));

		$this->http->reset();
		$this->app->room_form->send($init, $token, '  6ffba4 ');
		$this->app->room_code->processPending();
		self::assertSame('6FFBA4', $this->db->fetchValue('SELECT code FROM room_code_sends'));
		self::assertStringContainsString('<code>6FFBA4</code>', $this->dmsTo($player)[0]['text']);
	}

	public function testPopupBootstrapShowsTheTournamentAndRecipientCount(): void {
		$t = $this->startsIn(30);
		$this->app->teams->joinSolo($t->id, $this->player('one')->id);
		$boot = $this->app->room_form->bootstrap($this->initDataFor($this->owner), $this->tokenFor($this->owner, $t));
		self::assertSame($t->title, $boot['tournament']['title']);
		self::assertSame(1, $boot['recipients']);
		self::assertFalse($boot['repeat']);
		self::assertSame([], $this->http->sent('answerCallbackQuery'));
		self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'), 'opening and cancelling sends nothing');
	}

	public function testInvalidInitDataIsRejected(): void {
		$t = $this->startsIn(30);
		$token = $this->tokenFor($this->owner, $t);
		try {
			$this->app->room_form->send('auth_date=1&hash=bad', $token, 'ABC123');
			self::fail('invalid initData');
		} catch (WebAppFormError $e) {
			self::assertSame(WebAppFormError::EXPIRED, $e->reason);
		}
		self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'));
	}

	public function testEveryoneInTheTournamentGetsTheCodeOnceAndReserveGetsTheSuffix(): void {
		$t = $this->startsIn(30, 2, 3);
		$cap1 = $this->reachable('cap1');
		$mate1 = $this->reachable('mate1');
		$cap2 = $this->reachable('cap2');
		$mate2 = $this->reachable('mate2');
		$forming_cap = $this->reachable('forming_cap');
		$solo_main = $this->reachable('solo_main');
		$solo_marked = $this->reachable('solo_marked');
		$outsider = $this->reachable('outsider');
		$this->app->teams->createTeam($t->id, $cap1->id, 'Первая', [$mate1->id]);
		$this->app->teams->createTeam($t->id, $cap2->id, 'Вторая', [$mate2->id]);
		$third = $this->app->teams->createTeam($t->id, $this->reachable('cap3')->id, 'Третья', [$this->reachable('mate3')->id]);
		$this->app->teams->createTeam($t->id, $forming_cap->id, 'Неполная');
		$this->app->teams->joinSolo($t->id, $solo_main->id);
		$this->app->teams->joinSolo($t->id, $solo_marked->id);
		$this->app->teams->setSoloReserveByOrganizer($this->owner->id, $t->id, $solo_marked->id, true);
		$lineup = $this->app->tournaments->lineup($t->id);
		self::assertSame('reserve', $lineup->placementOf($solo_main->id), 'teams have priority: the places are gone');
		self::assertSame('reserve', $lineup->placementOf($this->app->players->find($third->team->captain_id)->id));

		$this->http->reset();
		$result = $this->sendCode($this->owner, $t, 'abcd12');
		self::assertSame(9, $result['total']);
		self::assertSame([], $this->dmsTo($outsider), 'a player outside the tournament gets nothing');

		$suffix = 'Вы являетесь запасным. Ожидайте отдельного приглашения организатора.';
		$expected = "🔔 Комната турнира «Субботний кубок» №" . $t->id . " открыта!\nКод комнаты: <code>ABCD12</code>\nОрганизатор: " . $this->owner->plainLabel() . "\nСтарт в ";
		foreach ([$cap1, $mate1, $cap2, $mate2] as $main) {
			$dms = $this->dmsTo($main);
			self::assertCount(1, $dms, $main->username);
			self::assertStringStartsWith($expected, $dms[0]['text']);
			self::assertStringNotContainsString($suffix, $dms[0]['text'], $main->username . ' is not запас');
			self::assertStringEndsWith(' МСК. Удачи!', $dms[0]['text']);
		}
		foreach ([$solo_main, $solo_marked, $forming_cap, $this->app->players->find($third->team->captain_id), $this->app->players->find($third->members[1]->player_id)] as $reserve) {
			$dms = $this->dmsTo($reserve);
			self::assertCount(1, $dms, $reserve->username);
			self::assertStringEndsWith(" МСК. Удачи!\n\n" . $suffix, $dms[0]['text'], $reserve->username . ' is запас');
		}
		self::assertSame(9, count($this->http->sent('sendMessage')) - 1, 'nine players and the report, nobody twice');
	}

	public function testStartTimeIsInMoscowTime(): void {
		$t = $this->startsIn(30);
		$player = $this->reachable('gamer');
		$this->app->teams->joinSolo($t->id, $player->id);
		$this->http->reset();
		$this->sendCode($this->owner, $t, 'ABC123');
		$msk = $t->starts_at->setTimezone(\P1Bot\Domain\MoscowTime::zone())->format('H:i');
		self::assertStringContainsString('Старт в ' . $msk . ' МСК. Удачи!', $this->dmsTo($player)[0]['text']);
		self::assertStringNotContainsString('МСК МСК', $this->dmsTo($player)[0]['text']);
	}

	public function testRepeatSendSaysTheCodeWasUpdated(): void {
		$t = $this->startsIn(30);
		$player = $this->reachable('gamer');
		$this->app->teams->joinSolo($t->id, $player->id);
		$this->http->reset();
		$first = $this->sendCode($this->owner, $t, 'ABC123');
		self::assertFalse($first['repeat']);
		self::assertStringStartsWith("🔔 Комната турнира «Субботний кубок» №{$t->id} открыта!\n", $this->dmsTo($player)[0]['text']);

		$this->http->reset();
		$second = $this->sendCode($this->owner, $t, 'ZZ99ZZ');
		self::assertTrue($second['repeat']);
		$dms = $this->dmsTo($player);
		self::assertCount(1, $dms);
		self::assertStringStartsWith("🔔 Код комнаты турнира «Субботний кубок» №{$t->id} обновлён!\nКод комнаты: <code>ZZ99ZZ</code>\n", $dms[0]['text']);
		self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM room_code_sends'));
		self::assertTrue($this->app->room_form->bootstrap($this->initDataFor($this->owner), $this->tokenFor($this->owner, $t))['repeat']);
	}

	public function testReportListsWhoDidNotGetTheCode(): void {
		$t = $this->startsIn(30);
		$ok = $this->reachable('ok_player');
		$silent = $this->player('never_started');
		$offline = $this->insertPlaceholder('offline_guy');
		$this->app->teams->joinSolo($t->id, $ok->id);
		$this->app->teams->joinSolo($t->id, $silent->id);
		$this->db->run('INSERT INTO solo_players (tournament_id, player_id, created_at) VALUES (:t, :p, :c)', ['t' => $t->id, 'p' => $offline->id, 'c' => '2026-11-09 12:00:00']);
		$blocked = $this->reachable('blocked_bot');
		$this->app->teams->joinSolo($t->id, $blocked->id);
		$blocked_id = $this->tgIdOf($blocked);
		$this->http->onTelegram('sendMessage', static fn (array $json): array => $json['chat_id'] === $blocked_id
			? ['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user']
			: ['ok' => true, 'result' => ['message_id' => 1]]);

		$this->http->reset();
		$this->sendCode($this->owner, $t, 'ABC123');
		self::assertCount(1, $this->dmsTo($ok));
		self::assertSame([], $this->dmsTo($silent), 'never started the bot: no attempt');
		$report = $this->dmsTo($this->owner);
		self::assertCount(1, $report);
		self::assertSame("Код отправлен: 1 из 4.\nНе дошло: @never_started, @offline_guy, @blocked_bot", $report[0]['text']);
		$row = $this->db->fetchOne('SELECT * FROM room_code_sends');
		self::assertSame('done', $row['status']);
		self::assertSame([4, 1, 3], [(int) $row['total'], (int) $row['delivered'], (int) $row['failed']]);
	}

	public function testReportWithoutFailuresHasNoSecondLine(): void {
		$t = $this->startsIn(30);
		$this->app->teams->joinSolo($t->id, $this->reachable('a')->id);
		$this->app->teams->joinSolo($t->id, $this->reachable('b')->id);
		$this->http->reset();
		$this->sendCode($this->owner, $t, 'ABC123');
		self::assertSame('Код отправлен: 2 из 2.', $this->dmsTo($this->owner)[0]['text']);
	}

	public function testSendLogRecordsWhoWhenCodeAndCounts(): void {
		$t = $this->startsIn(30);
		$this->app->teams->joinSolo($t->id, $this->reachable('a')->id);
		$this->sendCode($this->owner, $t, 'ABC123');
		$row = $this->db->fetchOne('SELECT * FROM room_code_sends');
		self::assertSame($this->owner->id, (int) $row['actor_player_id']);
		self::assertSame($t->id, (int) $row['tournament_id']);
		self::assertSame('ABC123', $row['code']);
		self::assertSame(0, (int) $row['is_repeat']);
		self::assertNotNull($row['created_at']);
		self::assertNotNull($row['finished_at']);
		self::assertSame([1, 1, 0], [(int) $row['total'], (int) $row['delivered'], (int) $row['failed']]);
	}

	public function testSendingIsQueuedAndTheRequestDeliversNothingItself(): void {
		$t = $this->startsIn(30);
		$players = [];
		for ($i = 1; $i <= 5; $i++) {
			$players[] = $this->reachable('p' . $i);
			$this->app->teams->joinSolo($t->id, $players[$i - 1]->id);
		}
		$this->http->reset();
		$result = $this->app->room_form->send($this->initDataFor($this->owner), $this->tokenFor($this->owner, $t), 'ABC123');
		self::assertTrue($result['close']);
		self::assertSame(5, $result['total']);
		self::assertSame([], $this->http->sent('sendMessage'), 'the answer does not wait for the DMs');
		self::assertSame('queued', $this->db->fetchValue('SELECT status FROM room_code_sends'));

		$this->app->room_code->processPending();
		self::assertCount(6, $this->http->sent('sendMessage'), 'five players and the report, in batches of two');
		self::assertSame('done', $this->db->fetchValue('SELECT status FROM room_code_sends'));
		$this->http->reset();
		$this->app->room_code->processPending();
		self::assertSame([], $this->http->sent('sendMessage'), 'a finished send is not repeated');
	}

	public function testTelegramAskingToWaitLeavesTheRestForTheNextRun(): void {
		$t = $this->startsIn(30);
		$players = [];
		for ($i = 1; $i <= 4; $i++) {
			$players[] = $this->reachable('q' . $i);
			$this->app->teams->joinSolo($t->id, $players[$i - 1]->id);
		}
		$limited = true;
		$this->http->onTelegram('sendMessage', static function (array $json) use (&$limited): array {
			if ($limited) {
				return ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 30', 'parameters' => ['retry_after' => 30]];
			}
			return ['ok' => true, 'result' => ['message_id' => 1]];
		});
		$this->app->room_form->send($this->initDataFor($this->owner), $this->tokenFor($this->owner, $t), 'ABC123');
		$this->app->room_code->processPending();
		self::assertSame('queued', $this->db->fetchValue('SELECT status FROM room_code_sends'), 'not finished: nobody was lost');
		self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM room_code_deliveries WHERE status = 'failed'"));

		$limited = false;
		$this->http->reset();
		$this->app->cron()->run();
		self::assertSame('done', $this->db->fetchValue('SELECT status FROM room_code_sends'), 'cron finished the send');
		self::assertSame(4, (int) $this->db->fetchValue('SELECT delivered FROM room_code_sends'));
		self::assertSame('Код отправлен: 4 из 4.', $this->dmsTo($this->owner)[0]['text']);
	}

	public function testTextEscapesTheTitleAndKeepsTheCodeCopyable(): void {
		$t = $this->startsIn(30);
		$this->db->run('UPDATE tournaments SET title = :t WHERE id = :id', ['t' => 'Кубок <b>&</b>', 'id' => $t->id]);
		$text = $this->app->room_code->text($this->app->tournaments->get($t->id), 'ABC123', false, false);
		self::assertStringContainsString('«Кубок &lt;b&gt;&amp;&lt;/b&gt;»', $text);
		self::assertStringContainsString('<code>ABC123</code>', $text);
	}
}
