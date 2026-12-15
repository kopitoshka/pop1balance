<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Support\Database;
use P1Bot\Telegram\TelegramError;
use P1Bot\Tests\Support\IntegrationTestCase;
use P1Bot\Tests\Support\LogCapture;

/**
	The last «👥 Команды» list sent to a user is edited in place when the teams of its tournament change.
*/
class TeamListAutoUpdateTest extends IntegrationTestCase {
	protected ?LogCapture $log = null;

	protected function logger(): ?\P1Bot\Support\Logger {
		$this->log = new LogCapture();
		return $this->log->logger;
	}

	protected function openList(int $tournament_id): void {
		$this->dispatch($this->press($this->owner, 'oteams:' . $tournament_id));
	}

	protected function tracked(): ?array {
		return $this->app->team_lists->find($this->owner->id);
	}

	/**
		@return list<array<string, mixed>> editMessageText requests into the organizer's private chat
	*/
	protected function edits(): array {
		return array_values(array_filter(
			$this->http->sent('editMessageText'),
			fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID,
		));
	}

	/**
		@return list<string> texts of the buttons of a keyboard
	*/
	protected static function buttonTexts(array $request): array {
		$texts = [];
		foreach ($request['reply_markup']['inline_keyboard'] ?? [] as $row) {
			foreach ($row as $button) {
				if ($button['text'] !== '🔑 Отправить код') {
					$texts[] = $button['text'];
				}
			}
		}
		return $texts;
	}

	protected function failEdits(string $description, int $code = 400): void {
		$this->http->onTelegram('editMessageText', static fn (): array => ['ok' => false, 'error_code' => $code, 'description' => $description]);
	}

	public function testListIsEditedInPlaceWhenSomeoneSignsUpSolo(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->openList($t->id);
		$message_id = $this->tracked()['message_id'];
		$sent = $this->http->sent('sendMessage');
		$first_list = end($sent);
		self::assertStringNotContainsString('@newsolo', $first_list['text']);

		$this->http->reset();
		$newcomer = $this->player('newsolo');
		$this->dispatch($this->press($newcomer, 'psolo:' . $t->id));

		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertSame($message_id, $edits[0]['message_id']);
		self::assertStringContainsString('🙋 <a href="https://t.me/newsolo">@newsolo</a> · lvl.3', $edits[0]['text']);
		self::assertSame(['A. 🛡 Первая · 2/2'], self::buttonTexts($first_list));
		self::assertSame(['A. 🛡 Первая · 2/2', '🙋 @newsolo'], self::buttonTexts($edits[0]), 'team button kept, the new solo player gets a button');
		self::assertSame($first_list['reply_markup']['inline_keyboard'][0], $edits[0]['reply_markup']['inline_keyboard'][0]);
	}

	public function testListIsEditedAfterATeamIsCreatedAndAfterAPlayerLeaves(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$solo = $this->player('solo');
		$this->dispatch($this->press($solo, 'psolo:' . $t->id));
		self::assertCount(1, $this->edits());

		$this->http->reset();
		$this->dispatch($this->press($solo, 'punsolo:' . $t->id));
		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertStringNotContainsString('@solo', $edits[0]['text']);
		self::assertStringContainsString('Пока нет ни одной команды.', $edits[0]['text']);

		$this->http->reset();
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->app->team_list_sync->flush();
		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertStringContainsString('Первая · 2/2', $edits[0]['text']);
		self::assertSame(['A. 🛡 Первая · 2/2'], self::buttonTexts($edits[0]));
	}

	public function testOnlyTheLatestListOfAUserIsTracked(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$old = $this->tracked()['message_id'];
		$this->openList($t->id);
		$new = $this->tracked()['message_id'];
		self::assertNotSame($old, $new);
		self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM team_list_messages'));

		$this->http->reset();
		$this->dispatch($this->press($this->player('newsolo'), 'psolo:' . $t->id));
		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertSame($new, $edits[0]['message_id']);
		foreach ($edits as $edit) {
			self::assertNotSame($old, $edit['message_id'], 'the older list is left as it was');
		}
	}

	public function testEachUserKeepsHisOwnLastList(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		// The other manager is the owner of the bot's admin chat; use a second manager: the tournament author.
		$author = $this->player('author');
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :t', ['o' => $author->id, 't' => $t->id]);
		$this->dispatch($this->press($author, 'oteams:' . $t->id));
		self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM team_list_messages'));

		$this->http->reset();
		$this->dispatch($this->press($this->player('newsolo'), 'psolo:' . $t->id));
		$chats = array_map(static fn (array $r): int => $r['chat_id'], $this->http->sent('editMessageText'));
		sort($chats);
		$expected = [self::OWNER_TG_ID, $this->tgIdOf($author)];
		sort($expected);
		self::assertSame($expected, $chats);
	}

	public function testNothingIsEditedWhenTheListDoesNotChange(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->http->reset();
		// Something related was written, but the list looks the same.
		$this->db->run("UPDATE players SET dm_ok = 1 WHERE id = :id", ['id' => $this->owner->id]);
		$this->app->team_list_sync->flush();
		self::assertSame([], $this->http->sent('editMessageText'));
		self::assertNotNull($this->tracked());
	}

	public function testLevelChangeOfAParticipantUpdatesTheList(): void {
		$t = $this->openTournament(3);
		$solo = $this->player('solo');
		$this->app->teams->joinSolo($t->id, $solo->id);
		$this->openList($t->id);
		$this->http->reset();
		$this->rate($solo, 5);
		$this->app->team_list_sync->flush();
		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertStringContainsString('@solo</a> · lvl.5 ·', $edits[0]['text']);
	}

	public function testPressingAnotherScreenOverTheListStopsTrackingIt(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$tracked = $this->tracked();
		// Some other part of the bot edits that very message into another screen.
		$this->app->telegram->editMessageText($tracked['chat_id'], $tracked['message_id'], 'Другой экран');
		self::assertNull($this->tracked());

		$this->http->reset();
		$this->dispatch($this->press($this->player('newsolo'), 'psolo:' . $t->id));
		self::assertSame([], $this->edits(), 'the other screen is not overwritten');
	}

	public function testEditingAnotherMessageKeepsTheTracking(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$tracked = $this->tracked();
		$this->app->telegram->editMessageText($tracked['chat_id'], $tracked['message_id'] + 1, 'Не список');
		self::assertSame($tracked['message_id'], $this->tracked()['message_id']);
	}

	public function testDeletedMessageDropsThePointerAndTheActionStillWorks(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->failEdits('Bad Request: message to edit not found');
		$newcomer = $this->player('newsolo');
		$this->http->reset();
		$this->dispatch($this->press($newcomer, 'psolo:' . $t->id));

		self::assertNotNull($this->app->solo_repo->find($t->id, $newcomer->id), 'the sign-up itself went through');
		self::assertCount(1, $this->edits(), 'one attempt');
		self::assertNull($this->tracked(), 'the pointer is dropped');
		self::assertStringContainsString('Записала тебя соло', $this->http->lastText());

		$this->http->reset();
		$this->dispatch($this->press($this->player('another'), 'psolo:' . $t->id));
		self::assertSame([], $this->edits(), 'no more attempts');
	}

	public function testCantBeEditedDropsThePointer(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->failEdits("Bad Request: message can't be edited");
		$this->dispatch($this->press($this->player('newsolo'), 'psolo:' . $t->id));
		self::assertNull($this->tracked());
	}

	public function testMessageNotModifiedIsIgnoredAndKeepsThePointer(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->failEdits('Bad Request: message is not modified: specified new message content and reply markup are exactly the same');
		$this->log?->clear();
		$this->dispatch($this->press($this->player('newsolo'), 'psolo:' . $t->id));
		self::assertNotNull($this->tracked());
		self::assertStringNotContainsString('team list', (string) $this->log?->text(), 'not modified is not an error');
	}

	public function testOtherTelegramErrorsAreLoggedAndKeepThePointer(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->failEdits('Too Many Requests: retry after 5', 429);
		$newcomer = $this->player('newsolo');
		$this->dispatch($this->press($newcomer, 'psolo:' . $t->id));
		self::assertNotNull($this->app->solo_repo->find($t->id, $newcomer->id));
		self::assertNotNull($this->tracked());
		self::assertStringContainsString('team list', (string) $this->log?->text());

		// The next change is tried again, and works.
		$this->http->onTelegram('editMessageText', static fn (array $json): array => ['ok' => true, 'result' => ['message_id' => $json['message_id']]]);
		$this->http->reset();
		$this->dispatch($this->press($this->player('another'), 'psolo:' . $t->id));
		self::assertCount(1, $this->edits());
		self::assertStringContainsString('@another', $this->edits()[0]['text']);
	}

	public function testCancelledTournamentShowsTheFinalStateOnceWithoutButtons(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->openList($t->id);
		$this->http->reset();
		$this->dispatch($this->press($this->owner, 'tcancely:' . $t->id));

		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertStringContainsString('Первая · 2/2', $edits[0]['text']);
		self::assertStringContainsString('🔒 Турнир отменён — список больше не обновляется.', $edits[0]['text']);
		self::assertSame([], $edits[0]['reply_markup']['inline_keyboard']);
		self::assertNull($this->tracked());
	}

	public function testStartedTournamentShowsTheFinalStateFromCron(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->http->reset();
		$this->clock->advance('+6 days');
		$this->app->cron()->run();

		$edits = $this->edits();
		self::assertCount(1, $edits);
		self::assertMatchesRegularExpression('/Турнир (начался|завершён) — список больше не обновляется/u', $edits[0]['text']);
		self::assertNull($this->tracked());
	}

	public function testListOfAUserWhoLostTheRightIsDroppedWithoutAnEdit(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$author = $this->player('author');
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :t', ['o' => $author->id, 't' => $t->id]);
		$this->dispatch($this->press($author, 'oteams:' . $t->id));
		$this->db->run('UPDATE tournaments SET organizer_id = :o WHERE id = :t', ['o' => $this->player('newboss')->id, 't' => $t->id]);
		$this->http->reset();
		$this->app->team_list_sync->flush();
		self::assertSame([], $this->http->sent('editMessageText'));
		self::assertNull($this->app->team_lists->find($author->id));
	}

	public function testMiniAppFormSaveUpdatesTheListToo(): void {
		// Any write through the services counts, not only bot buttons: here the service is called directly.
		$t = $this->openTournament(2, '3,3', 20);
		$this->openList($t->id);
		$this->http->reset();
		$cap = $this->player('cap');
		$team = $this->app->teams->createTeam($t->id, $cap->id, 'Первая', [$this->player('mate')->id]);
		$this->app->teams->renameTeam($cap->id, $team->team->id, 'Новое имя');
		$this->app->team_list_sync->flush();
		$edits = $this->edits();
		self::assertCount(1, $edits, 'one edit for all changes since the last look');
		self::assertStringContainsString('Новое имя', $edits[0]['text']);
	}

	public function testWriteCountSeesOnlyWritesOfTheGivenTables(): void {
		$db = $this->db;
		$before = $db->writeCount(['solo_players']);
		$db->fetchAll('SELECT * FROM solo_players');
		self::assertSame($before, $db->writeCount(['solo_players']), 'a read is not a write');
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->joinSolo($t->id, $this->player('solo')->id);
		self::assertGreaterThan($before, $db->writeCount(['solo_players']));
		self::assertSame(0, $db->writeCount(['no_such_table']));
	}

	public function testMessageGoneErrors(): void {
		self::assertTrue((new TelegramError('editMessageText', 'Bad Request: message to edit not found', 400))->isMessageGone());
		self::assertTrue((new TelegramError('editMessageText', "Bad Request: message can't be edited", 400))->isMessageGone());
		self::assertTrue((new TelegramError('editMessageText', 'Forbidden: bot was blocked by the user', 403))->isMessageGone());
		self::assertFalse((new TelegramError('editMessageText', 'Too Many Requests: retry after 5', 429))->isMessageGone());
		self::assertFalse((new TelegramError('editMessageText', 'Bad Request: message is not modified', 400))->isMessageGone());
	}
}
