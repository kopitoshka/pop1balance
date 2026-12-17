<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\App\GroupMessageDeleter;
use P1Bot\Domain\Model\Player;
use P1Bot\Repository\GroupDeletionRepository;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Bot replies in groups are deleted 30 s after they were sent, allow-list style: only replies to
	group messages, edited group messages and group buttons are queued.
*/
class GroupAutoDeleteTest extends IntegrationTestCase {
	protected int $next_id = 1000;

	protected function config(): array {
		$c = parent::config();
		$c['group_rate_limit'] = ['max_requests' => 0, 'window_minutes' => 5];
		return $c;
	}

	protected function queue(): GroupDeletionRepository {
		return $this->app->group_deletions;
	}

	/**
		@return list<int> queued message ids
	*/
	protected function queued(): array {
		return array_map(static fn (array $r): int => (int) $r['message_id'], $this->queue()->all());
	}

	/**
		Sends a group message and returns the ids of the bot's replies.
		The fake client numbers sent messages from 1000 up.

		@return list<int>
	*/
	protected function group(Player $from, string $text, array $extra = []): array {
		$before = count($this->http->sent('sendMessage'));
		$this->dispatch($this->groupMessage($from, $text, $extra));
		$n = count($this->http->sent('sendMessage')) - $before;
		$ids = range($this->next_id, $this->next_id + $n - 1) ?: [];
		$this->next_id += $n;
		return $n > 0 ? array_values($ids) : [];
	}

	protected function assertQueuedReplies(array $ids, string $label): void {
		self::assertNotSame([], $ids, $label . ': the bot must reply');
		foreach ($ids as $id) {
			self::assertContains($id, $this->queued(), $label . ': reply ' . $id . ' must be queued');
		}
	}

	public function testInfoAndHelpRepliesInGroupsAreQueued(): void {
		$vasya = $this->player('vasya');
		$this->openTournament();
		$bot = '@' . self::BOT_USERNAME;
		$cases = [
			'/help',
			'/start',
			$bot . ' помощь',
			'/help_level',
			$bot . ' уровни',
			'/tournaments 1',
			'/tournaments 1',
			'/level',
			'/level @vasya',
			'/players',
			'/su',
			'/create_tournament',
			'/history',
			'/nick',
			'/open 1',
			$bot . ' запиши меня',
			$bot . ' удали меня',
			$bot . ' абракадабра',
			'/level @nosuchplayerxyz',
		];
		foreach ($cases as $text) {
			$this->assertQueuedReplies($this->group($text === '/su' ? $this->owner : $vasya, $text), $text);
		}
	}

	public function testTournamentListInAGroupIsNotQueued(): void {
		$vasya = $this->player('vasya');
		$bot = '@' . self::BOT_USERNAME;
		// No active tournaments: «Сейчас активных турниров нет.»

		foreach (['/tournaments', '/info', $bot . ' какие турниры?'] as $text) {
			$ids = $this->group($vasya, $text);
			self::assertNotSame([], $ids, $text);
			foreach ($ids as $id) {
				self::assertNotContains($id, $this->queued(), $text . ': the tournament list stays');
			}
		}
		$this->openTournament();
		$this->openTournament();
		foreach (['/tournaments', '/info', $bot . ' какие турниры?', '/tournaments@' . self::BOT_USERNAME] as $text) {
			$ids = $this->group($vasya, $text);
			self::assertNotSame([], $ids, $text);
			foreach ($ids as $id) {
				self::assertNotContains($id, $this->queued(), $text . ': the tournament list stays');
			}
		}
		// One tournament by number is still queued.
		$this->assertQueuedReplies($this->group($vasya, '/tournaments 1'), '/tournaments N');
	}

	public function testMultiPartTournamentListInAGroupIsNotQueued(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 60; $i++) {
			$this->openTournament();
		}
		$ids = $this->group($vasya, '/tournaments');
		self::assertGreaterThan(1, count($ids), 'the list spans several messages');
		foreach ($ids as $id) {
			self::assertNotContains($id, $this->queued(), 'every part of the list stays');
		}
	}

	public function testMultiPartRepliesQueueEveryPart(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 400; $i++) {
			$this->rate($this->player('bulk' . $i), 1 + $i % 6);
		}
		$ids = $this->group($vasya, '/players');
		self::assertGreaterThan(1, count($ids), 'the players list spans several messages');
		$this->assertQueuedReplies($ids, '/players');
	}

	public function testMultiPartTournamentLineupQueuesEveryPart(): void {
		$vasya = $this->player('vasya');
		$t = $this->openTournament(3, null, 3);
		for ($i = 0; $i < 300; $i++) {
			$p = $this->player('solo' . $i);
			$this->app->teams->joinSolo($t->id, $p->id);
		}
		$ids = $this->group($vasya, '/tournaments ' . $t->id);
		self::assertGreaterThan(1, count($ids), 'the lineup spans several messages');
		$this->assertQueuedReplies($ids, '/tournaments N');
	}

	public function testSuggestionButtonReplyInAGroupIsQueued(): void {
		$this->app->players->ensureByTelegram(702, 'vasya_pro', 'Vasya', $this->clock->now());
		$this->group($this->owner, '/level @vasya_pr');
		$sent = $this->http->sent('sendMessage');
		$last = end($sent);
		self::assertStringContainsString('не нашла', (string) $last['text']);
		$data = $last['reply_markup']['inline_keyboard'][0][0]['callback_data'];
		self::assertStringStartsWith('sug:', $data);
		$this->assertQueuedReplies([$this->next_id - 1], 'suggestion message');

		$before = count($this->http->sent('sendMessage'));
		$this->dispatch($this->press($this->owner, $data, $this->next_id - 1, self::CHAT_ID));
		$n = count($this->http->sent('sendMessage')) - $before;
		$ids = $n > 0 ? range($this->next_id, $this->next_id + $n - 1) : [];
		$this->next_id += $n;
		$this->assertQueuedReplies(array_values($ids), 'sug: reply');
	}

	public function testEditedMessageNoticeAndRateLimitNoticeAreQueued(): void {
		$vasya = $this->player('vasya');
		$update = $this->groupMessage($vasya, '@' . self::BOT_USERNAME . ' привет');
		$update['edited_message'] = $update['message'] + ['edit_date' => 1];
		unset($update['message']);
		$this->dispatch($update);
		self::assertContains($this->next_id++, $this->queued(), 'edited message notice');
	}

	public function testAnnouncementGreetingAndReminderAreNotQueued(): void {
		$t = $this->openTournament();
		$this->app->announcer->publish($t->id);
		$sent = $this->http->sent('sendMessage');
		self::assertNotSame([], $sent, 'announcement posted');
		$this->next_id += count($sent);
		$vasya = $this->player('vasya');
		// Join refreshes (edits) the announcement.
		$this->group($vasya, '@' . self::BOT_USERNAME . ' запиши меня');

		$this->dispatch(['update_id' => 1, 'my_chat_member' => [
			'chat' => ['id' => -100777, 'type' => 'supergroup', 'title' => 'Новая группа'],
			'old_chat_member' => ['status' => 'left'],
			'new_chat_member' => ['status' => 'member'],
		]]);
		$this->next_id++;

		$this->clock->advance('+4 days +6 hours');
		$before = count($this->http->sent('sendMessage'));
		$this->app->cron()->run();
		$this->next_id += count($this->http->sent('sendMessage')) - $before;

		$announcements = array_map('intval', array_column(
			$this->db->fetchAll('SELECT message_id FROM tournament_announcements'),
			'message_id',
		));
		self::assertNotSame([], $announcements);
		foreach ($announcements as $id) {
			self::assertNotContains($id, $this->queued(), 'announcement stays');
		}
		$greeting = null;
		foreach ($this->http->sent('sendMessage') as $i => $m) {
			if ((int) $m['chat_id'] === -100777) {
				$greeting = $i;
			}
		}
		self::assertNotNull($greeting, 'greeting sent');
	}

	public function testPrivateChatsAreNeverQueued(): void {
		$vasya = $this->player('vasya');
		foreach (['/help', '/tournaments', '/level', '/players', '/start'] as $text) {
			$this->dispatch($this->privateMessage($vasya, $text));
		}
		$this->dispatch($this->privateMessage($this->owner, '/su'));
		self::assertSame([], $this->queued());
	}

	public function testQueuedForThirtySeconds(): void {
		$vasya = $this->player('vasya');
		$this->group($vasya, '/help');
		$row = $this->queue()->all()[0];
		self::assertSame('2026-11-09 12:00:30', $row['delete_after']);
		self::assertSame(self::CHAT_ID, (int) $row['chat_id']);
	}

	public function testCronDeletesOnlyDueRows(): void {
		$vasya = $this->player('vasya');
		$this->openTournament();
		$ids = $this->group($vasya, '/help');
		$this->clock->advance('+29 seconds');
		$this->app->cron()->run();
		self::assertSame([], $this->http->sent('deleteMessages'));
		self::assertSame([], $this->http->sent('deleteMessage'));
		self::assertSame($ids, $this->queued());

		$this->clock->advance('+1 second');
		$this->app->cron()->run();
		$calls = array_merge($this->http->sent('deleteMessages'), $this->http->sent('deleteMessage'));
		self::assertCount(1, $calls);
		$deleted = $calls[0]['message_ids'] ?? [$calls[0]['message_id']];
		self::assertSame($ids, array_map('intval', $deleted));
		self::assertSame(self::CHAT_ID, (int) $calls[0]['chat_id']);
		self::assertSame([], $this->queued());
	}

	public function testDueRowsAreGroupedByChatAndBatched(): void {
		$now = $this->clock->now();
		for ($i = 1; $i <= 150; $i++) {
			$this->queue()->queue(self::CHAT_ID, $i, $now, $now);
		}
		$this->queue()->queue(-100999, 7, $now, $now);
		// Not queued: never deleted.
		$this->app->cron()->run();
		$calls = $this->http->sent('deleteMessages');
		self::assertCount(3, $calls);
		self::assertCount(100, $calls[0]['message_ids']);
		self::assertCount(50, $calls[1]['message_ids']);
		self::assertSame([7], $calls[2]['message_ids']);
		self::assertSame(-100999, (int) $calls[2]['chat_id']);
		self::assertSame([], $this->queued());
	}

	public function testBatchFailureFallsBackToDeleteMessageAndGoneCountsAsDone(): void {
		$now = $this->clock->now();
		$this->queue()->queue(self::CHAT_ID, 11, $now, $now);
		$this->queue()->queue(self::CHAT_ID, 12, $now, $now);
		$this->queue()->queue(self::CHAT_ID, 13, $now, $now);
		$this->http->onTelegram('deleteMessages', static fn (array $j): array => [
			'ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to delete not found',
		]);
		$this->http->onTelegram('deleteMessage', static fn (array $j): array => (int) $j['message_id'] === 12
			? ['ok' => false, 'error_code' => 400, 'description' => "Bad Request: message can't be deleted"]
			: ['ok' => true, 'result' => true]);
		$this->app->cron()->run();
		self::assertCount(3, $this->http->sent('deleteMessage'));
		self::assertSame([], $this->queued());
	}

	public function testTemporaryFailureKeepsTheRowAndCountsAttempts(): void {
		$now = $this->clock->now();
		$this->queue()->queue(self::CHAT_ID, 21, $now, $now);
		$this->http->onTelegram('deleteMessages', static fn (array $j): array => [
			'ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error',
		]);
		$this->http->onTelegram('deleteMessage', static fn (array $j): array => [
			'ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error',
		]);
		$this->app->cron()->run();
		$rows = $this->queue()->all();
		self::assertCount(1, $rows);
		self::assertSame(1, (int) $rows[0]['attempts']);
	}

	public function testRowsOlderThan48HoursAreDroppedWithoutDeleting(): void {
		$now = $this->clock->now();
		$this->queue()->queue(self::CHAT_ID, 31, $now, $now);
		$this->clock->advance('+49 hours');
		$this->app->cron()->run();
		self::assertSame([], $this->http->sent('deleteMessages'));
		self::assertSame([], $this->queued());
	}

	public function testDisabledWhenSecondsIsZero(): void {
		$vasya = $this->player('vasya');
		$this->group($vasya, '/help');
		self::assertNotSame([], $this->queued());
		$now = $this->clock->now();
		$off = new GroupMessageDeleter($this->queue(), $this->app->telegram, $this->clock, \P1Bot\Support\Logger::null(), 0);
		$this->clock->advance('+1 minute');
		self::assertSame(0, $off->runLoop());
		$c = $this->config();
		$c['group_auto_delete']['seconds'] = 0;
		$this->app = new \P1Bot\Bootstrap($this->db, $this->clock, $c, $this->http, $this->logger());
		$this->group($vasya, '/players');
		self::assertCount(1, $this->queue()->all(), 'nothing new is queued when off');
		self::assertSame([], $this->http->sent('deleteMessages'));
		self::assertCount(1, $this->queue()->all());
	}
}
