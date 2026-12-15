<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Tests\Support\IntegrationTestCase;

class GroupAutoDeleteRateLimitTest extends IntegrationTestCase {

	protected function config(): array {
		$c = parent::config();
		$c['group_rate_limit'] = ['max_requests' => 1, 'window_minutes' => 5];
		return $c;
	}

	public function testRateLimitNoticeIsQueued(): void {
		$vasya = $this->player('vasya');
		$this->dispatch($this->groupMessage($vasya, '/help'));
		$before = count($this->app->group_deletions->all());
		$this->dispatch($this->groupMessage($vasya, '/help'));
		self::assertStringContainsString('Слишком много запросов', $this->http->lastText());
		self::assertSame($before + 1, count($this->app->group_deletions->all()));
	}
}
