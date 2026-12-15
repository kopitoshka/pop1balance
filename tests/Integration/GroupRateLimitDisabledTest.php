<?php

declare(strict_types=1);

namespace P1Bot\Tests\Integration;

use P1Bot\Domain\Model\Player;
use P1Bot\Repository\AdminRepository;
use P1Bot\Tests\Support\IntegrationTestCase;

/**
	Per-user limit of requests to the bot in groups: 3 per 5 minutes by default.
*/
class GroupRateLimitDisabledTest extends IntegrationTestCase {
	public function testZeroDisablesTheLimit(): void {
		$vasya = $this->player('vasya');
		for ($i = 0; $i < 8; $i++) {
			$this->http->reset();
			$this->dispatch($this->groupMessage($vasya, '/help'));
			self::assertNotSame([], $this->http->sent('sendMessage'));
			self::assertStringNotContainsString('Слишком много', $this->http->lastText());
		}
	}
}
