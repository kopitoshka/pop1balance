<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\App\WebAppFormError;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	The manual «Запасной» mark of a solo player and the reserve rules of the lineup.
*/
class SoloReserveFlagTest extends IntegrationTestCase {

	protected function config(): array {
		$c = parent::config();
		$c['telegram']['webhook_url'] = 'https://pop1.example.com/webhook.php';
		return $c;
	}

	/**
		Solo players who signed up first and take places (the limit is 3).

		@return list<Player>
	*/
	protected function fillers(Tournament $t, int $n): array {
		$players = [];
		for ($i = 1; $i <= $n; $i++) {
			$players[] = $this->player('filler' . $i);
			$this->app->teams->joinSolo($t->id, $players[$i - 1]->id);
		}
		return $players;
	}

	protected function place(Tournament $t, Player $p): ?string {
		return $this->app->tournaments->lineup($t->id)->placementOf($p->id);
	}

	/**
		Opens the list as the owner and returns the popup token of the solo button of $solo.
	*/
	protected function popupToken(Tournament $t, Player $solo, ?Player $viewer = null): string {
		$this->http->reset();
		$this->dispatch($this->press($viewer ?? $this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		foreach (end($sent)['reply_markup']['inline_keyboard'] as $row) {
			foreach ($row as $button) {
				if (isset($button['web_app']['url']) && str_contains($button['web_app']['url'], '/solo.html?')) {
					parse_str((string) parse_url($button['web_app']['url'], PHP_URL_QUERY), $q);
					$ctx = $this->db->fetchOne('SELECT payload_json FROM webapp_contexts WHERE token = :t', ['t' => $q['ctx']]);
					if ((int) json_decode($ctx['payload_json'], true)['player_id'] === $solo->id) {
						return (string) $q['ctx'];
					}
				}
			}
		}
		self::fail('no popup button');
	}

	/**
		@return array<string, mixed>
	*/
	protected function ownerListText(Tournament $t): string {
		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		return (string) end($sent)['text'];
	}

	public function testManualMarkForcesReserveAndFreesThePlaceForTheNextSolo(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$first = $this->player('first');
		$second = $this->player('second');
		$this->app->teams->joinSolo($t->id, $first->id);
		$this->app->teams->joinSolo($t->id, $second->id);
		self::assertSame('main', $this->place($t, $first));
		self::assertSame('reserve', $this->place($t, $second));

		$this->app->teams->setSoloReserveByOrganizer($this->owner->id, $t->id, $first->id, true);
		self::assertSame('reserve', $this->place($t, $first), 'marked: always запас');
		self::assertSame('main', $this->place($t, $second), 'takes the place the marked player does not take');
		self::assertTrue($this->app->tournaments->lineup($t->id)->isManualReserve($first->id));
	}

	public function testTogglingTheMarkBackRestoresTheQueueOrder(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$first = $this->player('first');
		$second = $this->player('second');
		$this->app->teams->joinSolo($t->id, $first->id);
		$this->app->teams->joinSolo($t->id, $second->id);
		$this->app->teams->setSoloReserveByOrganizer($this->owner->id, $t->id, $first->id, true);
		$this->app->teams->setSoloReserveByOrganizer($this->owner->id, $t->id, $first->id, false);
		self::assertSame('main', $this->place($t, $first));
		self::assertSame('reserve', $this->place($t, $second));
		self::assertFalse($this->app->tournaments->lineup($t->id)->isManualReserve($first->id));
	}

	public function testPartiallyFittingTeamIsAParticipantAndTheNextTeamIsReserve(): void {
		$t = $this->openTournament(2, '3,3', 3);
		$one = $this->app->teams->createTeam($t->id, $this->player('c1')->id, 'Первая', [$this->player('m1')->id]);
		$two = $this->app->teams->createTeam($t->id, $this->player('c2')->id, 'Вторая', [$this->player('m2')->id]);
		$three = $this->app->teams->createTeam($t->id, $this->player('c3')->id, 'Третья', [$this->player('m3')->id]);
		$lineup = $this->app->tournaments->lineup($t->id);
		self::assertSame([$one->team->id, $two->team->id], array_map(static fn ($e): int => $e->team->id, $lineup->main_teams), 'the second team fits partially (1 of 2 places) and plays as a whole');
		self::assertSame([$three->team->id], array_map(static fn ($e): int => $e->team->id, $lineup->reserve_teams));
		self::assertSame(4, $lineup->occupied());
		self::assertSame('4/3', $lineup->occupied() . '/' . $lineup->max_players);

		$text = $this->ownerListText($t);
		self::assertStringContainsString('Вторая · 2/2', $text);
		self::assertStringNotContainsString('Вторая · 2/2 · запас', $text);
		self::assertStringContainsString('Третья · запас', $text);
	}

	public function testTeamsHavePriorityOverEarlierSoloPlayers(): void {
		$t = $this->openTournament(2, '3,3', 3);
		$fillers = $this->fillers($t, 2);
		$solo = $this->player('early_solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		self::assertSame('main', $this->place($t, $solo));
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Пара', [$this->player('mate')->id]);
		self::assertSame('reserve', $this->place($t, $solo), 'the team came later, but has priority');
		self::assertSame('main', $this->place($t, $fillers[0]), 'the first solo player still gets the last place');
		self::assertStringContainsString('@early_solo</a> · запас · ', $this->ownerListText($t));
	}

	public function testNotFullTeamTakesPlacesLikeAnyTeam(): void {
		$t = $this->openTournament(3, '3,3,3', 3);
		$this->fillers($t, 2);
		$cap = $this->player('lonely_cap');
		$this->app->teams->createTeam($t->id, $cap->id, 'Неполная', [$this->player('only_mate')->id]);
		self::assertSame('main', $this->place($t, $cap), 'a team that is not full plays like any team');
		$solo = $this->player('solo_in');
		$this->app->teams->joinSolo($t->id, $solo->id);
		self::assertSame('reserve', $this->place($t, $solo), 'the team of 2 took the places first');
	}

	public function testPopupCheckboxSavesAtOnceAndReportsTheStatus(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$first = $this->player('first');
		$second = $this->player('second');
		$this->app->teams->joinSolo($t->id, $first->id);
		$this->app->teams->joinSolo($t->id, $second->id);
		$token = $this->popupToken($t, $first);
		$init = $this->initDataFor($this->owner);

		$boot = $this->app->solo_form->bootstrap($init, $token);
		self::assertSame('в основе', $boot['player']['status']);
		self::assertFalse($boot['player']['reserve_manual']);

		$this->http->reset();
		$result = $this->app->solo_form->setReserve($init, $token, true);
		self::assertSame('запас (отмечен вручную)', $result['status']);
		self::assertTrue($result['reserve_manual']);
		self::assertSame('reserve', $this->place($t, $first));
		self::assertSame('main', $this->place($t, $second));
		self::assertNotNull($this->app->solo_repo->find($t->id, $first->id), 'the popup stays: nobody is removed');
		$boot = $this->app->solo_form->bootstrap($init, $token);
		self::assertSame('запас (отмечен вручную)', $boot['player']['status']);
		self::assertTrue($boot['player']['reserve_manual']);

		$result = $this->app->solo_form->setReserve($init, $token, false);
		self::assertSame('в основе', $result['status']);
		self::assertFalse($result['reserve_manual']);
		self::assertSame('main', $this->place($t, $first));
	}

	public function testPlainOverflowReserveIsNotMarkedManual(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$this->app->teams->joinSolo($t->id, $this->player('first')->id);
		$late = $this->player('late');
		$this->app->teams->joinSolo($t->id, $late->id);
		$boot = $this->app->solo_form->bootstrap($this->initDataFor($this->owner), $this->popupToken($t, $late));
		self::assertSame('запас', $boot['player']['status']);
		self::assertFalse($boot['player']['reserve_manual']);
	}

	public function testMarkUpdatesTheTrackedListAndTheAnnouncement(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$first = $this->player('first');
		$second = $this->player('second');
		$this->app->teams->joinSolo($t->id, $first->id);
		$this->app->teams->joinSolo($t->id, $second->id);
		$token = $this->popupToken($t, $first);
		$list_id = $this->app->team_lists->find($this->owner->id)['message_id'];
		$this->http->reset();
		$this->app->solo_form->setReserve($this->initDataFor($this->owner), $token, true);
		$this->app->team_list_sync->flush();
		$edits = array_values(array_filter($this->http->sent('editMessageText'), fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID));
		self::assertCount(1, $edits);
		self::assertSame($list_id, $edits[0]['message_id']);
		self::assertStringContainsString('@first</a> · запас · ', $edits[0]['text']);
		self::assertStringNotContainsString('@second</a> · запас', $edits[0]['text']);

		$announcement = $this->app->announcer->text($this->app->tournaments->get($t->id));
		self::assertMatchesRegularExpression('/Запас:.*@first/su', $announcement, 'the group announcement lists the marked player under Запас');
		self::assertStringContainsString('Занято 3/3 · запас 1', $announcement);
	}

	public function testOnlyTheManagerCanSetTheMark(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$solo = $this->player('first');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$token = $this->popupToken($t, $solo);
		$stranger = $this->player('stranger');
		try {
			$this->app->solo_form->setReserve($this->initDataFor($stranger), $token, true);
			self::fail('another user');
		} catch (WebAppFormError $e) {
			self::assertSame(WebAppFormError::FORBIDDEN, $e->reason);
		}
		try {
			$this->app->teams->setSoloReserveByOrganizer($stranger->id, $t->id, $solo->id, true);
			self::fail('not a manager');
		} catch (\P1Bot\Domain\Exception\PermissionDenied $e) {
			self::assertNotSame('', $e->getMessage());
		}
		self::assertFalse($this->app->tournaments->lineup($t->id)->isManualReserve($solo->id));
	}

	public function testMarkIsRefusedWhenTheTournamentIsNotEditableAndForAStalePlayer(): void {
		$t = $this->openTournament(3, '3', 5);
		$solo = $this->player('first');
		$gone = $this->player('gone');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->app->teams->joinSolo($t->id, $gone->id);
		$token = $this->popupToken($t, $gone);
		$init = $this->initDataFor($this->owner);
		$this->app->teams->leaveSolo($t->id, $gone->id);
		try {
			$this->app->solo_form->setReserve($init, $token, true);
			self::fail('stale player');
		} catch (WebAppFormError $e) {
			self::assertSame('Этот игрок уже не записан соло на турнир.', $e->getMessage());
		}
		$token = $this->popupToken($t, $solo);
		$this->db->run("UPDATE tournaments SET status = 'running' WHERE id = :id", ['id' => $t->id]);
		try {
			$this->app->solo_form->setReserve($init, $token, true);
			self::fail('running tournament');
		} catch (WebAppFormError $e) {
			self::assertStringContainsString('заявки уже не меняются', $e->getMessage());
		}
		self::assertFalse($this->app->tournaments->lineup($t->id)->isManualReserve($solo->id));
	}

	public function testMarkGoesAwayWithTheSignUp(): void {
		$t = $this->openTournament(3, '3', 5);
		$solo = $this->player('first');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->app->teams->setSoloReserveByOrganizer($this->owner->id, $t->id, $solo->id, true);
		$this->app->teams->leaveSolo($t->id, $solo->id);
		$this->app->teams->joinSolo($t->id, $solo->id);
		self::assertSame('main', $this->place($t, $solo), 'a new sign-up starts without the mark');
	}

	public function testInlineCardHasAReserveToggleButton(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$first = $this->player('first');
		$second = $this->player('second');
		$this->app->teams->joinSolo($t->id, $first->id);
		$this->app->teams->joinSolo($t->id, $second->id);
		$this->dispatch($this->press($this->owner, 'osolo:' . $t->id . ':' . $first->id, 1));
		$edits = $this->http->sent('editMessageText');
		$edit = end($edits);
		self::assertStringContainsString('Статус: в основе', $edit['text']);
		$button = $edit['reply_markup']['inline_keyboard'][0][0];
		self::assertSame('⬜ Запасной', $button['text']);
		self::assertSame('osoloresv:' . $t->id . ':' . $first->id . ':1', $button['callback_data']);

		$this->http->reset();
		$this->dispatch($this->press($this->owner, $button['callback_data'], 1));
		self::assertSame('reserve', $this->place($t, $first));
		self::assertSame('main', $this->place($t, $second));
		$edits = $this->http->sent('editMessageText');
		$card = end($edits);
		self::assertStringContainsString('Статус: запас (отмечен вручную)', $card['text']);
		$button = $card['reply_markup']['inline_keyboard'][0][0];
		self::assertSame('☑️ Запасной', $button['text']);
		self::assertSame('osoloresv:' . $t->id . ':' . $first->id . ':0', $button['callback_data'], 'pressing again clears the mark');

		$this->dispatch($this->press($this->owner, $button['callback_data'], 1));
		self::assertSame('main', $this->place($t, $first));
	}

	public function testInlineButtonIsRefusedForANonManager(): void {
		$t = $this->openTournament(3, '3', 3);
		$this->fillers($t, 2);
		$solo = $this->player('first');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$stranger = $this->player('stranger');
		$this->http->reset();
		$this->dispatch($this->press($stranger, 'osoloresv:' . $t->id . ':' . $solo->id . ':1', 1));
		self::assertFalse($this->app->tournaments->lineup($t->id)->isManualReserve($solo->id));
	}
}
