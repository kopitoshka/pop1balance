<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Tests\Support\IntegrationTestCase;

/**
	The auto-updated «👥 Команды» list keeps the Mini App buttons of a freshly requested list.
*/
class TeamListAutoUpdateFormTest extends IntegrationTestCase {

	protected function config(): array {
		$c = parent::config();
		$c['telegram']['webhook_url'] = 'https://pop1.example.com/webhook.php';
		return $c;
	}

	/**
		@return list<array<string, mixed>>
	*/
	protected function ownerEdits(): array {
		return array_values(array_filter(
			$this->http->sent('editMessageText'),
			fn (array $r): bool => $r['chat_id'] === self::OWNER_TG_ID,
		));
	}

	protected function contexts(): int {
		return (int) $this->db->fetchValue('SELECT COUNT(*) FROM webapp_contexts');
	}

	public function testEditedListKeepsTheMiniAppButtonsAndTheAddButton(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		$first = end($sent);
		self::assertArrayHasKey('web_app', $first['reply_markup']['inline_keyboard'][0][0]);

		$this->http->reset();
		$newcomer = $this->player('newsolo');
		$this->dispatch($this->press($newcomer, 'psolo:' . $t->id));
		$edits = $this->ownerEdits();
		self::assertCount(1, $edits);
		$rows = $edits[0]['reply_markup']['inline_keyboard'];
		self::assertCount(4, $rows, 'team, solo player, room code, add');
		self::assertStringStartsWith('A. 🛡 Первая', $rows[0][0]['text']);
		self::assertStringStartsWith('https://pop1.example.com/webapp/team.html?ctx=', $rows[0][0]['web_app']['url']);
		self::assertSame('🙋 @newsolo', $rows[1][0]['text']);
		self::assertStringStartsWith('https://pop1.example.com/webapp/solo.html?ctx=', $rows[1][0]['web_app']['url'], 'solo button opens the Mini App popup');
		self::assertSame('🔑 Отправить код', $rows[2][0]['text']);
		self::assertSame('➕ Добавить команду', $rows[3][0]['text']);
		self::assertArrayHasKey('web_app', $rows[3][0]);
		self::assertSame(
			array_map(static fn (array $r): string => $r[0]['text'], $first['reply_markup']['inline_keyboard']),
			[$rows[0][0]['text'], $rows[2][0]['text'], $rows[3][0]['text']],
			'team, room code and add buttons unchanged',
		);
	}

	public function testNoNewLinksAreIssuedWhenNothingChanged(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$before = $this->contexts();
		$this->http->reset();
		$this->db->run('UPDATE players SET dm_ok = 1 WHERE id = :id', ['id' => $this->owner->id]);
		$this->app->team_list_sync->flush();
		self::assertSame($before, $this->contexts());
		self::assertSame([], $this->ownerEdits());
	}

	public function testOldLinksAreRenewedWhenTheListChangesLater(): void {
		$t = $this->openTournament(2, '3,3', 20);
		$this->app->teams->createTeam($t->id, $this->player('cap')->id, 'Первая', [$this->player('mate')->id]);
		$this->dispatch($this->press($this->owner, 'oteams:' . $t->id));
		$sent = $this->http->sent('sendMessage');
		$first_url = end($sent)['reply_markup']['inline_keyboard'][0][0]['web_app']['url'];

		$this->clock->advance('+5 hours 45 minutes');
		$this->http->reset();
		// Nothing visible changed, but something it depends on was written: old links get renewed.
		$this->db->run('UPDATE players SET dm_ok = 1 WHERE id = :id', ['id' => $this->owner->id]);
		$this->app->team_list_sync->flush();
		$edits = $this->ownerEdits();
		self::assertCount(1, $edits);
		self::assertNotSame($first_url, $edits[0]['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
	}
}
