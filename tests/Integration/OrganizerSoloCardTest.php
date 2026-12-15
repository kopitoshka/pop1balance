<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Domain\Model\Player;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Solo players in the organizer list «👥 Команды»: buttons, the solo card, removal with confirmation.
*/
class OrganizerSoloCardTest extends IntegrationTestCase {

	/**
		@return array<string, mixed> the last message sent (or edited) — text + keyboard
	*/
	protected function lastMessage(): array {
		$all = [];
		foreach ($this->http->requests as $r) {
			if (in_array($r['method'], ['sendMessage', 'editMessageText'], true)) {
				$all[] = $r['json'] + ['_method' => $r['method']];
			}
		}
		$last = end($all);
		return $last === false ? [] : $last;
	}

	/**
		@return list<list<array<string, mixed>>>
	*/
	protected function keyboardOf(array $message): array {
		return $message['reply_markup']['inline_keyboard'] ?? [];
	}

	/**
		@return list<string>
	*/
	protected function textsOf(array $message): array {
		$out = [];
		foreach ($this->keyboardOf($message) as $row) {
			$out[] = implode(' | ', array_map(static fn (array $b): string => $b['text'], $row));
		}
		return $out;
	}

	protected function pressAs(Player $who, string $data, ?int $message_id = null): void {
		$this->dispatch($this->press($who, $data, $message_id ?? 1));
	}

	protected function openList(int $tournament_id): array {
		$this->pressAs($this->owner, 'oteams:' . $tournament_id);
		return $this->lastMessage();
	}

	protected function tracked(): ?array {
		return $this->app->team_lists->find($this->owner->id);
	}

	public function testSoloButtonsFollowTeamsThreePerRowInTextOrderWithAddLast(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$names = [];
		foreach (['s1', 's2', 's3', 's4'] as $i => $name) {
			$this->clock->advance('+1 minute');
			$p = $this->player($name);
			$names[] = $p;
			$this->app->teams->joinSolo($t->id, $p->id);
		}
		$list = $this->openList($t->id);
		self::assertSame(['A. 🛡 Первая · 2/2', '🙋 @s1 | 🙋 @s2 | 🙋 @s3', '🙋 @s4', '🔑 Отправить код'], $this->textsOf($list));
		$rows = $this->keyboardOf($list);
		self::assertSame('osolo:' . $t->id . ':' . $names[0]->id, $rows[1][0]['callback_data']);
		self::assertSame('osolo:' . $t->id . ':' . $names[3]->id, $rows[2][0]['callback_data']);
		self::assertLessThanOrEqual(64, strlen($rows[1][0]['callback_data']));
	}

	public function testSoloButtonsAreCappedToTheTelegramButtonLimit(): void {
		$t = $this->openTournament(3);
		for ($i = 0; $i < 30; $i++) {
			$this->app->teams->createTeam($t->id, $this->player('cap' . $i)->id, 'Команда ' . $i);
		}
		for ($i = 0; $i < 80; $i++) {
			$this->app->teams->joinSolo($t->id, $this->player('solo' . $i)->id);
		}
		$list = $this->openList($t->id);
		$count = 0;
		foreach ($this->keyboardOf($list) as $row) {
			$count += count($row);
		}
		self::assertSame(100, $count, '30 team buttons + 70 solo buttons, no add button without the Mini App');
		$texts = $this->textsOf($list);
		self::assertStringStartsWith('🙋 @solo0', $texts[30]);
	}

	public function testSoloCardShowsPlayerLevelTimeAndStatus(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('vr_johny');
		$this->rate($solo, 3.5);
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];

		$this->http->reset();
		$this->pressAs($this->owner, 'osolo:' . $t->id . ':' . $solo->id, $list_id);
		$card = $this->lastMessage();
		self::assertSame('editMessageText', $card['_method']);
		self::assertSame($list_id, $card['message_id'], 'the card replaces the list in the same message');
		self::assertSame(
			"🙋 <a href=\"https://t.me/vr_johny\">@vr_johny</a> · lvl.3,5 · Тяжёлый БТР\n\nЗаписался: 09.11 15:00 МСК\nСтатус: в основе\n\n🏆 Субботний кубок · №" . $t->id,
			$card['text'],
		);
		self::assertSame(['⬜ Запасной', '❌ Удалить из турнира', '◀️ К списку'], array_map(static fn (array $r): string => $r[0]['text'], $this->keyboardOf($card)));
		self::assertSame('solo', $this->tracked()['screen'], 'still tracked, but showing the card');
	}

	public function testSoloCardMarksReserveSolo(): void {
		$t = $this->openTournament(2, '3,3', 2);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$solo = $this->player('reservesolo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->pressAs($this->owner, 'osolo:' . $t->id . ':' . $solo->id);
		self::assertStringContainsString('Статус: запас', $this->lastMessage()['text']);
		self::assertStringContainsString('lvl.3 · БТР', $this->lastMessage()['text'], 'unrated counts as the default level');
	}

	public function testNonManagerCannotOpenTheCardOrRemove(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$stranger = $this->player('stranger');
		foreach (['osolo', 'osolodel', 'osoloyes'] as $action) {
			$this->http->reset();
			$this->pressAs($stranger, $action . ':' . $t->id . ':' . $solo->id);
			self::assertSame([], $this->http->sent('editMessageText'));
			$answers = $this->http->sent('answerCallbackQuery');
			self::assertTrue((bool) ($answers[0]['show_alert'] ?? false));
		}
		self::assertNotNull($this->app->solo_repo->find($t->id, $solo->id));
	}

	public function testConfirmFlowRemovesTheSoloPlayerPromotesReserveAndDmsThem(): void {
		$t = $this->openTournament(2, '3,3', 3);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$main_solo = $this->player('mainsolo');
		$this->app->players->markDmStarted($main_solo->id, $this->clock->now());
		$this->app->teams->joinSolo($t->id, $main_solo->id);
		$reserve_solo = $this->player('reservesolo');
		$this->app->teams->joinSolo($t->id, $reserve_solo->id);
		self::assertSame('reserve', $this->app->tournaments->lineup($t->id)->placementOf($reserve_solo->id));
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];

		$this->http->reset();
		$this->pressAs($this->owner, 'osolodel:' . $t->id . ':' . $main_solo->id, $list_id);
		$confirm = $this->lastMessage();
		self::assertSame('Удалить @mainsolo из турнира «Субботний кубок»?', $confirm['text']);
		self::assertSame(['⬜ Сообщить игроку об удалении', 'Да, удалить | Отмена'], $this->textsOf($confirm), 'notify is off by default');
		self::assertSame('osolodel:' . $t->id . ':' . $main_solo->id . ':1', $this->keyboardOf($confirm)[0][0]['callback_data']);
		self::assertSame('osoloyes:' . $t->id . ':' . $main_solo->id . ':0', $this->keyboardOf($confirm)[1][0]['callback_data']);
		self::assertSame('osolo:' . $t->id . ':' . $main_solo->id, $this->keyboardOf($confirm)[1][1]['callback_data']);

		// Cancel returns to the card.
		$this->http->reset();
		$this->pressAs($this->owner, 'osolo:' . $t->id . ':' . $main_solo->id, $list_id);
		self::assertStringStartsWith('🙋 ', $this->lastMessage()['text']);
		self::assertNotNull($this->app->solo_repo->find($t->id, $main_solo->id));

		$this->http->reset();
		$this->pressAs($this->owner, 'osoloyes:' . $t->id . ':' . $main_solo->id . ':1', $list_id);
		self::assertNull($this->app->solo_repo->find($t->id, $main_solo->id), 'removed');
		self::assertSame('main', $this->app->tournaments->lineup($t->id)->placementOf($reserve_solo->id), 'запас player moved up');

		$edits = array_values(array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID));
		$list = end($edits);
		self::assertSame($list_id, $list['message_id']);
		self::assertStringStartsWith('👥 ', $list['text']);
		self::assertStringNotContainsString('@mainsolo', $list['text']);
		self::assertStringContainsString('@reservesolo', $list['text']);
		self::assertSame('list', $this->tracked()['screen']);
		self::assertSame($list_id, $this->tracked()['message_id'], 'back on the list, tracked again');

		$dms = array_values(array_filter($this->http->sent('sendMessage'), fn (array $r): bool => $r['chat_id'] === $this->tgIdOf($main_solo)));
		self::assertCount(1, $dms);
		self::assertSame('Организатор убрал тебя из турнира «Субботний кубок».', $dms[0]['text']);
		self::assertSame('https://t.me/pop1_bot?start=t_' . $t->id, $dms[0]['reply_markup']['inline_keyboard'][0][0]['url']);
	}

	/**
		@return list<array<string, mixed>>
	*/
	protected function dmsTo(Player $player): array {
		return array_values(array_filter($this->http->sent('sendMessage'), fn (array $r): bool => $r['chat_id'] === $this->tgIdOf($player)));
	}

	public function testDefaultRemovalDoesNotNotifyThePlayer(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('quiet');
		$this->app->players->markDmStarted($solo->id, $this->clock->now());
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$this->http->reset();
		$this->pressAs($this->owner, 'osoloyes:' . $t->id . ':' . $solo->id . ':0', $this->tracked()['message_id']);
		self::assertNull($this->app->solo_repo->find($t->id, $solo->id));
		self::assertSame([], $this->dmsTo($solo));
	}

	public function testToggleOnNotifiesThePlayer(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('told');
		$this->app->players->markDmStarted($solo->id, $this->clock->now());
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];

		$this->http->reset();
		$this->pressAs($this->owner, 'osolodel:' . $t->id . ':' . $solo->id . ':1', $list_id);
		$confirm = $this->lastMessage();
		self::assertSame(['☑️ Сообщить игроку об удалении', 'Да, удалить | Отмена'], $this->textsOf($confirm));
		self::assertSame('osolodel:' . $t->id . ':' . $solo->id . ':0', $this->keyboardOf($confirm)[0][0]['callback_data'], 'toggle switches back off');
		self::assertSame('osoloyes:' . $t->id . ':' . $solo->id . ':1', $this->keyboardOf($confirm)[1][0]['callback_data']);

		// Toggle back off and on again.
		$this->pressAs($this->owner, 'osolodel:' . $t->id . ':' . $solo->id . ':0', $list_id);
		self::assertSame('⬜ Сообщить игроку об удалении', $this->textsOf($this->lastMessage())[0]);
		$this->pressAs($this->owner, 'osolodel:' . $t->id . ':' . $solo->id . ':1', $list_id);

		$this->http->reset();
		$this->pressAs($this->owner, 'osoloyes:' . $t->id . ':' . $solo->id . ':1', $list_id);
		self::assertNull($this->app->solo_repo->find($t->id, $solo->id));
		$dms = $this->dmsTo($solo);
		self::assertCount(1, $dms);
		self::assertSame('Организатор убрал тебя из турнира «Субботний кубок».', $dms[0]['text']);
	}

	public function testPlayerWithoutTelegramAccountHasNoToggle(): void {
		$t = $this->openTournament(3);
		$offline = $this->insertPlaceholder('offline_solo');
		$this->db->run(
			'INSERT INTO solo_players (tournament_id, player_id, created_at) VALUES (:t, :p, :c)',
			['t' => $t->id, 'p' => $offline->id, 'c' => '2026-11-09 12:00:00'],
		);
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];
		$this->http->reset();
		$this->pressAs($this->owner, 'osolodel:' . $t->id . ':' . $offline->id, $list_id);
		$confirm = $this->lastMessage();
		self::assertSame('Удалить @offline_solo из турнира «Субботний кубок»?', $confirm['text']);
		self::assertSame(['Да, удалить | Отмена'], $this->textsOf($confirm));

		$this->http->reset();
		$this->pressAs($this->owner, 'osoloyes:' . $t->id . ':' . $offline->id . ':1', $list_id);
		self::assertNull($this->app->solo_repo->find($t->id, $offline->id));
		self::assertSame([], $this->http->sent('sendMessage'), 'no DM is attempted');
	}

	public function testNoDmWhenThePlayerCannotReceiveIt(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('nodm');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$this->http->reset();
		$this->pressAs($this->owner, 'osoloyes:' . $t->id . ':' . $solo->id, $this->tracked()['message_id']);
		self::assertNull($this->app->solo_repo->find($t->id, $solo->id));
		self::assertSame([], array_filter($this->http->sent('sendMessage'), fn (array $r): bool => $r['chat_id'] === $this->tgIdOf($solo)));
	}

	public function testStalePressShowsAnAlertAndTheList(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('gone');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];
		$this->app->teams->leaveSolo($t->id, $solo->id);

		foreach (['osolo', 'osolodel', 'osoloyes'] as $action) {
			$this->http->reset();
			$this->pressAs($this->owner, $action . ':' . $t->id . ':' . $solo->id, $list_id);
			$answers = $this->http->sent('answerCallbackQuery');
			self::assertSame('Этот игрок уже не записан соло на турнир.', $answers[0]['text'], $action);
			self::assertTrue((bool) $answers[0]['show_alert'], $action);
			$last = $this->lastMessage();
			self::assertStringStartsWith('👥 ', $last['text'], $action);
		}
	}

	public function testCardIsNotOverwrittenByAutoUpdateAndTrackingResumesOnBack(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('card');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$list_id = $this->tracked()['message_id'];
		$this->pressAs($this->owner, 'osolo:' . $t->id . ':' . $solo->id, $list_id);

		$this->http->reset();
		$this->dispatch($this->press($this->player('other'), 'psolo:' . $t->id));
		$owner_edits = array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID);
		self::assertSame([], $owner_edits, 'auto-update leaves the card alone');

		$this->http->reset();
		$this->pressAs($this->owner, 'olist:' . $t->id, $list_id);
		$back = $this->lastMessage();
		self::assertSame($list_id, $back['message_id']);
		self::assertStringContainsString('@other', $back['text'], 'the list is fresh');
		self::assertSame('list', $this->tracked()['screen']);

		$this->http->reset();
		$this->dispatch($this->press($this->player('third'), 'psolo:' . $t->id));
		$owner_edits = array_values(array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID));
		self::assertCount(1, $owner_edits, 'the list updates again');
		self::assertStringContainsString('@third', $owner_edits[0]['text']);
	}

	public function testAutoUpdateRefreshesTheListWhenOnlySoloButtonsChange(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('renamed');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$view = $this->app->organizer_teams->view($this->app->tournaments->get($t->id));
		self::assertSame('🙋 @renamed', $view['solos'][0]['text']);
		$before = $this->app->organizer_teams->signature($view, $this->owner);
		$view['solos'][0]['text'] = '🙋 other';
		self::assertNotSame($before, $this->app->organizer_teams->signature($view, $this->owner));
	}
}
