<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Bootstrap;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	The group request limit from the environment reaches the limiter through config.php and Bootstrap.
*/
class GroupRateLimitEnvTest extends IntegrationTestCase {
	/** @var array<string, string|false> */
	protected array $saved = [];

	protected function setUp(): void {
		foreach (['GROUP_RATE_LIMIT_MAX', 'GROUP_RATE_LIMIT_MINUTES'] as $key) {
			$this->saved[$key] = getenv($key);
		}
		parent::setUp();
	}

	protected function tearDown(): void {
		foreach ($this->saved as $key => $value) {
			if ($value === false) {
				putenv($key);
				unset($_SERVER[$key], $_ENV[$key]);
			} else {
				putenv($key . '=' . $value);
			}
		}
		parent::tearDown();
	}

	/**
		Boots the app with the group_rate_limit block that config.php builds from the environment,
		keeping the test database, token and paths of the test config.
	*/
	protected function bootFromEnv(): void {
		$config = require dirname(__DIR__, 2) . '/config/config.php';
		$test = $this->config();
		$test['group_rate_limit'] = $config['group_rate_limit'];
		$this->app = new Bootstrap($this->db, $this->clock, $test, $this->http, $this->logger());
	}

	/**
		@return list<string>
	*/
	protected function sayGroup(\P1Bot\Domain\Model\Player $from): array {
		$this->http->reset();
		$this->dispatch($this->groupMessage($from, '/help'));
		return array_map(static fn (array $r): string => (string) $r['text'], $this->http->sent('sendMessage'));
	}

	protected static function limited(array $texts): bool {
		foreach ($texts as $text) {
			if (str_contains($text, 'Слишком много запросов')) {
				return true;
			}
		}
		return false;
	}

	public function testMaxFromEnvIsEnforced(): void {
		putenv('GROUP_RATE_LIMIT_MAX=2');
		putenv('GROUP_RATE_LIMIT_MINUTES=10');
		$this->bootFromEnv();
		$vasya = $this->player('vasya');
		self::assertFalse(self::limited($this->sayGroup($vasya)));
		self::assertFalse(self::limited($this->sayGroup($vasya)));
		$texts = $this->sayGroup($vasya);
		self::assertTrue(self::limited($texts), 'MAX=2: the third request is blocked');
		self::assertStringContainsString('через 10 мин', $texts[0]);
	}

	public function testDefaultsFromEnvFileAreThreePerFiveMinutes(): void {
		putenv('GROUP_RATE_LIMIT_MAX');
		putenv('GROUP_RATE_LIMIT_MINUTES');
		unset($_SERVER['GROUP_RATE_LIMIT_MAX'], $_SERVER['GROUP_RATE_LIMIT_MINUTES'], $_ENV['GROUP_RATE_LIMIT_MAX'], $_ENV['GROUP_RATE_LIMIT_MINUTES']);
		$this->bootFromEnv();
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 3; $i++) {
			self::assertFalse(self::limited($this->sayGroup($vasya)));
		}
		$texts = $this->sayGroup($vasya);
		self::assertTrue(self::limited($texts));
		self::assertStringContainsString('через 5 мин', $texts[0]);
	}
}
