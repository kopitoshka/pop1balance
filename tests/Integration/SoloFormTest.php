<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\App\WebAppFormError;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Solo player Mini App popup, opened by a solo button of the organizer list «👥 Команды».
*/
class SoloFormTest extends IntegrationTestCase {

	protected function config(): array {
		$c = parent::config();
		$c['telegram']['webhook_url'] = 'https://pop1.example.com/webhook.php';
		return $c;
	}

	/**
		Opens the list and returns the web_app URL of the solo button of $solo.
	*/
	protected function soloButtonUrl(Tournament $t, Player $solo): string {
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		foreach (end($sent)['reply_markup']['inline_keyboard'] as $row) {
			foreach ($row as $button) {
				if (isset($button['web_app']['url']) && str_contains($button['web_app']['url'], '/solo.html?')) {
					parse_str((string) parse_url($button['web_app']['url'], PHP_URL_QUERY), $q);
					$ctx = $this->db->fetchOne('SELECT payload_json FROM webapp_contexts WHERE token = :t', ['t' => $q['ctx']]);
					if ($ctx !== null && (int) json_decode($ctx['payload_json'], true)['player_id'] === $solo->id) {
						return $button['web_app']['url'];
					}
				}
			}
		}
		self::fail('no solo popup button for player ' . $solo->id);
	}

	protected function tokenOf(string $url): string {
		parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
		return (string) $q['ctx'];
	}

	/**
		@return WebAppFormError|null
	*/
	protected function removeAs(Player $who, string $token, bool $notify): ?WebAppFormError {
		try {
			$result = $this->app->solo_form->remove($this->initDataFor($who), $token, $notify);
			self::assertTrue($result['close']);
			return null;
		} catch (WebAppFormError $e) {
			return $e;
		}
	}

	/**
		@return list<array<string, mixed>>
	*/
	protected function dmsTo(Player $player): array {
		return array_values(array_filter($this->http->sent('sendMessage'), fn (array $r): bool => $r['chat_id'] === $this->tgIdOf($player)));
	}

	public function testSoloButtonInTheListOpensTheMiniAppPopup(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$solo = $this->player('soloman');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		$rows = end($sent)['reply_markup']['inline_keyboard'];
		self::assertSame('🙋 @soloman', $rows[1][0]['text']);
		self::assertArrayHasKey('web_app', $rows[1][0]);
		self::assertArrayNotHasKey('callback_data', $rows[1][0]);
		self::assertStringStartsWith('https://pop1.example.com/webapp/solo.html?ctx=', $rows[1][0]['web_app']['url']);
		$ctx = $this->db->fetchOne(
			'SELECT * FROM webapp_contexts WHERE token = :t',
			['t' => $this->tokenOf($rows[1][0]['web_app']['url'])],
		);
		self::assertSame('solo_form', $ctx['action']);
		self::assertSame($this->owner->id, (int) $ctx['actor_player_id']);
	}

	public function testBootstrapShowsTheSoloPlayer(): void {
		$t = $this->openTournament(2, '3,3', 3);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$solo = $this->player('mainsolo');
		$this->db->run('UPDATE players SET ign = :i WHERE id = :id', ['i' => 'MainSolo', 'id' => $solo->id]);
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->db->run(
			'UPDATE solo_players SET created_at = :c WHERE tournament_id = :t AND player_id = :p',
			['c' => '2026-11-09 12:00:00', 't' => $t->id, 'p' => $solo->id],
		);
		$reserve = $this->player('reservesolo');
		$this->app->teams->joinSolo($t->id, $reserve->id);

		$data = $this->app->solo_form->bootstrap($this->initDataFor($this->owner), $this->tokenOf($this->soloButtonUrl($t, $solo)));
		self::assertTrue($data['ok']);
		self::assertSame('MainSolo', $data['player']['name']);
		self::assertSame('@mainsolo', $data['player']['username']);
		self::assertSame('3', $data['player']['level']);
		self::assertNotSame('', $data['player']['level_name']);
		self::assertSame('09.11 15:00 МСК', $data['player']['signed_up']);
		self::assertSame('в основе', $data['player']['status']);
		self::assertTrue($data['player']['linked']);
		self::assertSame($t->title, $data['tournament']['title']);

		$data = $this->app->solo_form->bootstrap($this->initDataFor($this->owner), $this->tokenOf($this->soloButtonUrl($t, $reserve)));
		self::assertSame('запас', $data['player']['status']);
		self::assertSame('@reservesolo', $data['player']['name']);
		self::assertNull($data['player']['username'], 'the nick is already the @username');
	}

	public function testRemoveWithoutNotifyPromotesReserveAndUpdatesTheList(): void {
		$t = $this->openTournament(2, '3,3', 3);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		$main_solo = $this->player('mainsolo');
		$this->app->players->markDmStarted($main_solo->id, $this->clock->now());
		$this->app->teams->joinSolo($t->id, $main_solo->id);
		$reserve = $this->player('reservesolo');
		$this->app->teams->joinSolo($t->id, $reserve->id);
		$token = $this->tokenOf($this->soloButtonUrl($t, $main_solo));
		$list_id = $this->app->team_lists->find($this->owner->id)['message_id'];

		$this->http->reset();
		self::assertNull($this->removeAs($this->owner, $token, false));
		self::assertNull($this->app->solo_repo->find($t->id, $main_solo->id), 'removed');
		self::assertSame('main', $this->app->tournaments->lineup($t->id)->placementOf($reserve->id), 'запас player moved up');
		self::assertSame([], $this->dmsTo($main_solo), 'no DM unless the checkbox is on');
		self::assertNull($this->db->fetchOne('SELECT token FROM webapp_contexts WHERE token = :t', ['t' => $token]), 'context used up');

		$this->app->team_list_sync->flush();
		$edits = array_values(array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID));
		self::assertCount(1, $edits, 'the tracked list is updated');
		self::assertSame($list_id, $edits[0]['message_id']);
		self::assertStringNotContainsString('@mainsolo', $edits[0]['text']);
		self::assertStringContainsString('@reservesolo', $edits[0]['text']);
	}

	public function testRemoveWithNotifySendsTheDm(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('told');
		$this->app->players->markDmStarted($solo->id, $this->clock->now());
		$this->app->teams->joinSolo($t->id, $solo->id);
		$token = $this->tokenOf($this->soloButtonUrl($t, $solo));
		$this->http->reset();
		self::assertNull($this->removeAs($this->owner, $token, true));
		self::assertNull($this->app->solo_repo->find($t->id, $solo->id));
		$dms = $this->dmsTo($solo);
		self::assertCount(1, $dms);
		self::assertSame('Организатор убрал тебя из турнира «' . $t->title . '».', $dms[0]['text']);
		self::assertSame('https://t.me/pop1_bot?start=t_' . $t->id, $dms[0]['reply_markup']['inline_keyboard'][0][0]['url']);
	}

	public function testUnlinkedPlayerHasNoCheckboxAndGetsNoDm(): void {
		$t = $this->openTournament(3);
		$offline = $this->insertPlaceholder('offline_solo');
		$this->db->run(
			'INSERT INTO solo_players (tournament_id, player_id, created_at) VALUES (:t, :p, :c)',
			['t' => $t->id, 'p' => $offline->id, 'c' => '2026-11-09 12:00:00'],
		);
		$token = $this->tokenOf($this->soloButtonUrl($t, $offline));
		$data = $this->app->solo_form->bootstrap($this->initDataFor($this->owner), $token);
		self::assertFalse($data['player']['linked']);
		$this->http->reset();
		self::assertNull($this->removeAs($this->owner, $token, true));
		self::assertNull($this->app->solo_repo->find($t->id, $offline->id));
		self::assertSame([], $this->http->sent('sendMessage'), 'no DM is attempted');
	}

	public function testStalePlayerGetsAClearError(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('gone');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$token = $this->tokenOf($this->soloButtonUrl($t, $solo));
		$this->app->teams->leaveSolo($t->id, $solo->id);
		try {
			$this->app->solo_form->bootstrap($this->initDataFor($this->owner), $token);
			self::fail('bootstrap of a player who is not solo any more');
		} catch (WebAppFormError $e) {
			self::assertSame('Этот игрок уже не записан соло на турнир.', $e->getMessage());
		}
		$error = $this->removeAs($this->owner, $token, true);
		self::assertNotNull($error);
		self::assertSame('Этот игрок уже не записан соло на турнир.', $error->getMessage());
	}

	public function testInvalidInitDataAndForeignUserAreRejected(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('safe');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$token = $this->tokenOf($this->soloButtonUrl($t, $solo));
		try {
			$this->app->solo_form->bootstrap('auth_date=1&hash=bad', $token);
			self::fail('invalid initData');
		} catch (WebAppFormError $e) {
			self::assertSame('Карточка устарела. Закрой её и открой заново из списка «👥 Команды».', $e->getMessage());
		}
		$stranger = $this->player('stranger');
		try {
			$this->app->solo_form->bootstrap($this->initDataFor($stranger), $token);
			self::fail('another user opened the popup');
		} catch (WebAppFormError $e) {
			self::assertSame('Эта карточка открыта для другого человека.', $e->getMessage());
		}
		$error = $this->removeAs($stranger, $token, false);
		self::assertNotNull($error);
		self::assertNotNull($this->app->solo_repo->find($t->id, $solo->id), 'not removed');
	}

	public function testPermissionIsCheckedAgainOnEveryRequest(): void {
		$organizer = $this->player('org_one');
		$t = $this->openTournament(3);
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :id', ['o' => $organizer->id, 'id' => $t->id]);
		$solo = $this->player('kept');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->dispatch($this->press($organizer, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		$url = '';
		foreach (end($sent)['reply_markup']['inline_keyboard'] as $row) {
			foreach ($row as $button) {
				if (isset($button['web_app']['url']) && str_contains($button['web_app']['url'], '/solo.html?')) {
					$url = $button['web_app']['url'];
				}
			}
		}
		self::assertNotSame('', $url, 'the organizer gets the solo popup button');
		$token = $this->tokenOf($url);
		self::assertTrue($this->app->solo_form->bootstrap($this->initDataFor($organizer), $token)['ok']);

		// The tournament changes hands after the button was issued.
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :id', ['o' => $this->player('org_two')->id, 'id' => $t->id]);
		self::assertFalse($this->app->access->canManageTournament($this->app->tournaments->get($t->id), $organizer->id));
		try {
			$this->app->solo_form->bootstrap($this->initDataFor($organizer), $token);
			self::fail('no permission');
		} catch (WebAppFormError $e) {
			self::assertSame('Соло игроков турнира правит только организатор или главный админ.', $e->getMessage());
			self::assertSame(WebAppFormError::FORBIDDEN, $e->reason);
		}
		self::assertNotNull($this->removeAs($organizer, $token, false));
		self::assertNotNull($this->app->solo_repo->find($t->id, $solo->id), 'not removed');
	}

	public function testRunningTournamentCannotBeChanged(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('late');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$token = $this->tokenOf($this->soloButtonUrl($t, $solo));
		$this->db->run("UPDATE tournaments SET status = 'running' WHERE id = :id", ['id' => $t->id]);
		$error = $this->removeAs($this->owner, $token, false);
		self::assertNotNull($error);
		self::assertStringContainsString('заявки уже не меняются', $error->getMessage());
		self::assertNotNull($this->app->solo_repo->find($t->id, $solo->id));
	}

}
