<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Domain\Model\Player;
use P1Bot\Repository\AdminRepository;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Per-user limit of requests to the bot in groups: 3 per 5 minutes by default.
*/
class GroupRateLimitTest extends IntegrationTestCase {
	protected const NOTICE = 'Слишком много запросов';

	protected int $max = 3;
	protected int $minutes = 5;

	protected function config(): array {
		$c = parent::config();
		$c['group_rate_limit'] = ['max_requests' => $this->max, 'window_minutes' => $this->minutes];
		return $c;
	}

	/**
		Sends a group message and returns the texts the bot sent in reply.
		@return list<string>
	*/
	protected function say(Player $from, string $text, int $chat_id = self::CHAT_ID): array {
		$this->http->reset();
		if ($chat_id === self::CHAT_ID) {
			$this->dispatch($this->groupMessage($from, $text));
		} else {
			$this->dispatch($this->message($from, $text, [], ['id' => $chat_id, 'type' => 'supergroup', 'title' => 'Другая']));
		}
		return array_map(static fn (array $r): string => (string) $r['text'], $this->http->sent('sendMessage'));
	}

	protected static function limited(array $texts): bool {
		foreach ($texts as $text) {
			if (str_contains($text, self::NOTICE)) {
				return true;
			}
		}
		return false;
	}

	public function testThreeAllowedFourthGetsOneNoticeFifthIsSilent(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 3; $i++) {
			$texts = $this->say($vasya, '/help');
			self::assertNotSame([], $texts);
			self::assertFalse(self::limited($texts));
		}
		$texts = $this->say($vasya, '@pop1_bot какие турниры?');
		self::assertCount(1, $texts);
		self::assertSame('⏳ Слишком много запросов. Попробуй через 5 мин. В личке можно без ограничений 👇', $texts[0]);
		$sent = $this->http->sent('sendMessage');
		$button = $sent[0]['reply_markup']['inline_keyboard'][0][0];
		self::assertSame('💬 Написать в личку', $button['text']);
		self::assertSame('https://t.me/pop1_bot?start=g_' . self::CHAT_ID, $button['url']);

		self::assertSame([], $this->say($vasya, '/help'), 'fifth request is ignored silently');
		self::assertSame([], $this->say($vasya, '@pop1_bot запиши меня'));
	}

	public function testOverLimitRequestIsNotExecuted(): void {
		$t = $this->openTournament(3);
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 3; $i++) {
			$this->say($vasya, '/help');
		}
		$this->say($vasya, '@pop1_bot запиши меня');
		self::assertNull($this->app->solo_repo->find($t->id, $vasya->id), 'the blocked sign-up did not happen');
	}

	public function testLimitIsSharedAcrossGroups(): void {
		$vasya = $this->player('vasya');
		$this->say($vasya, '/help');
		$this->say($vasya, '/help', -2002);
		$this->say($vasya, '/help');
		self::assertTrue(self::limited($this->say($vasya, '/help', -2002)));
	}

	public function testPlainChatterDoesNotCount(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 6; $i++) {
			self::assertSame([], $this->say($vasya, 'привет всем, как дела'));
		}
		for ($i = 0; $i < 3; $i++) {
			self::assertFalse(self::limited($this->say($vasya, '/help')));
		}
		self::assertTrue(self::limited($this->say($vasya, '/help')));
	}

	public function testWindowSlidesAndRestoresRequests(): void {
		$vasya = $this->player('vasya');
		$this->say($vasya, '/help');
		$this->clock->advance('+2 minutes');
		$this->say($vasya, '/help');
		$this->say($vasya, '/help');
		$this->clock->advance('+2 minutes');
		$texts = $this->say($vasya, '/help');
		self::assertTrue(self::limited($texts));
		self::assertStringContainsString('через 1 мин', $texts[0], 'the oldest request leaves the window in a minute');

		$this->clock->advance('+61 seconds');
		$texts = $this->say($vasya, '/help');
		self::assertNotSame([], $texts);
		self::assertFalse(self::limited($texts), 'the first request is older than 5 minutes');
	}

	public function testAfterTheWindowANewOverLimitGetsANewNotice(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 4; $i++) {
			$this->say($vasya, '/help');
		}
		$this->clock->advance('+6 minutes');
		for ($i = 0; $i < 3; $i++) {
			self::assertFalse(self::limited($this->say($vasya, '/help')));
		}
		self::assertTrue(self::limited($this->say($vasya, '/help')));
	}

	public function testPrivateChatIsNotLimited(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 8; $i++) {
			$this->http->reset();
			$this->dispatch($this->privateMessage($vasya, '/help'));
			self::assertFalse(self::limited(array_map(static fn (array $r): string => (string) $r['text'], $this->http->sent('sendMessage'))));
			self::assertNotSame([], $this->http->sent('sendMessage'));
		}
		// Group requests before do not use up the private ones, and private ones do not count in groups.
		for ($i = 0; $i < 3; $i++) {
			self::assertFalse(self::limited($this->say($vasya, '/help')));
		}
	}

	public function testOwnerSuperadminAndGroupAdminAreExempt(): void {
		$su = $this->player('suuser');
		$this->app->players->setSuRight($su->id, true);
		foreach ([$this->owner, $su, $this->admin] as $who) {
			for ($i = 0; $i < 6; $i++) {
				$texts = $this->say($who, '/help');
				self::assertNotSame([], $texts, $who->username);
				self::assertFalse(self::limited($texts), (string) $who->username);
			}
		}
		// A group admin of another group is limited there only if not an admin of that group.
		$other_admin = $this->player('otheradmin');
		(new \P1Bot\Repository\ChatRepository($this->db))->ensure(-2002, 'Другая');
		(new AdminRepository($this->db))->add(-2002, $other_admin->id);
		for ($i = 0; $i < 5; $i++) {
			self::assertFalse(self::limited($this->say($other_admin, '/help', -2002)));
		}
		for ($i = 0; $i < 3; $i++) {
			self::assertFalse(self::limited($this->say($other_admin, '/help')));
		}
		self::assertTrue(self::limited($this->say($other_admin, '/help')), 'admin only in the other group');
	}

	public function testOldRowsAreCleanedUp(): void {
		$vasya = $this->player('vasya');
		$this->say($vasya, '/help');
		$this->clock->advance('+6 minutes');
		$petya = $this->player('petya');
		$this->say($petya, '/help');
		self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM group_rate_hits'));
	}

	public function testConfigCanChangeTheLimit(): void {
		$this->max = 1;
		$this->minutes = 10;
		$this->bootWithLimit();
		$vasya = $this->player('vasya');
		self::assertFalse(self::limited($this->say($vasya, '/help')));
		$texts = $this->say($vasya, '/help');
		self::assertTrue(self::limited($texts));
		self::assertStringContainsString('через 10 мин', $texts[0]);
	}

	protected function bootWithLimit(): void {
		$this->app = new \P1Bot\Bootstrap($this->db, $this->clock, $this->config(), $this->http, $this->logger());
	}
}
