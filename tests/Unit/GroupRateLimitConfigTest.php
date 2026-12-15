<?php

declare(strict_types=1);

namespace P1Bot\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
	config/config.php reads the group request limit from GROUP_RATE_LIMIT_MAX / GROUP_RATE_LIMIT_MINUTES.
*/
class GroupRateLimitConfigTest extends TestCase {
	protected const KEYS = ['GROUP_RATE_LIMIT_MAX', 'GROUP_RATE_LIMIT_MINUTES'];

	/**
		@var array<string, array{env: string|false, server: mixed, has_server: bool, putenv: mixed, has_putenv: bool}>
	*/
	protected array $saved = [];

	protected function setUp(): void {
		foreach (self::KEYS as $key) {
			$this->saved[$key] = [
				'env' => getenv($key),
				'server' => $_SERVER[$key] ?? null,
				'has_server' => array_key_exists($key, $_SERVER),
				'putenv' => $_ENV[$key] ?? null,
				'has_putenv' => array_key_exists($key, $_ENV),
			];
		}
	}

	protected function tearDown(): void {
		foreach ($this->saved as $key => $old) {
			if ($old['env'] === false) {
				putenv($key);
			} else {
				putenv($key . '=' . $old['env']);
			}
			if ($old['has_server']) {
				$_SERVER[$key] = $old['server'];
			} else {
				unset($_SERVER[$key]);
			}
			if ($old['has_putenv']) {
				$_ENV[$key] = $old['putenv'];
			} else {
				unset($_ENV[$key]);
			}
		}
	}

	protected function setEnv(string $key, ?string $value): void {
		if ($value === null) {
			putenv($key);
			unset($_SERVER[$key], $_ENV[$key]);
			return;
		}
		putenv($key . '=' . $value);
		$_SERVER[$key] = $value;
		$_ENV[$key] = $value;
	}

	/**
		@return array<string, mixed>
	*/
	protected function loadConfig(): array {
		return require dirname(__DIR__, 2) . '/config/config.php';
	}

	public function testEnvValuesAreRead(): void {
		$this->setEnv('GROUP_RATE_LIMIT_MAX', '7');
		$this->setEnv('GROUP_RATE_LIMIT_MINUTES', '10');
		$config = $this->loadConfig();
		self::assertSame(7, $config['group_rate_limit']['max_requests']);
		self::assertSame(10, $config['group_rate_limit']['window_minutes']);
	}

	public function testZeroIsReadAsZero(): void {
		$this->setEnv('GROUP_RATE_LIMIT_MAX', '0');
		$this->setEnv('GROUP_RATE_LIMIT_MINUTES', '5');
		$config = $this->loadConfig();
		self::assertSame(0, $config['group_rate_limit']['max_requests']);
	}

	public function testDefaultsAreThreeAndFiveWhenUnset(): void {
		$this->setEnv('GROUP_RATE_LIMIT_MAX', null);
		$this->setEnv('GROUP_RATE_LIMIT_MINUTES', null);
		$config = $this->loadConfig();
		self::assertSame(3, $config['group_rate_limit']['max_requests']);
		self::assertSame(5, $config['group_rate_limit']['window_minutes']);
	}

	public function testEnvExampleListsTheGroupRateLimitKeys(): void {
		$root = dirname(__DIR__, 2);
		$config_text = (string) file_get_contents($root . '/config/config.php');
		preg_match_all("/Env::\w+\('(GROUP_RATE_LIMIT_\w+)'/", $config_text, $m);
		$keys = array_values(array_unique($m[1]));
		sort($keys);
		self::assertSame(self::KEYS, $keys, 'the config block uses both env keys');

		$example = (string) file_get_contents($root . '/.env.example');
		foreach ($keys as $key) {
			self::assertMatchesRegularExpression('/^' . $key . '=/m', $example, $key . ' is missing in .env.example');
		}
	}
}
