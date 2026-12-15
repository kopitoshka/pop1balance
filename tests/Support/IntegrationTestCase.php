<?php

declare(strict_types=1);

namespace P1Bot\Tests\Support;

use P1Bot\App\WebAppFormError;
use P1Bot\Bootstrap;
use P1Bot\Domain\CreateTournament;
use P1Bot\Domain\Levels;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Repository\AdminRepository;
use P1Bot\Repository\ChatRepository;
use P1Bot\Support\Database;
use P1Bot\Support\FixedRandom;
use P1Bot\Telegram\WebAppInitData;
use PDO;
use PHPUnit\Framework\TestCase;

/**
	Fresh in-memory SQLite DB per test, wired like production.
*/
abstract class IntegrationTestCase extends TestCase {
	protected const CHAT_ID = -1001234567890;
	protected const OWNER_TG_ID = 1000;

	protected Database $db;
	protected FrozenClock $clock;
	protected const BOT_ID = 555000;
	protected const BOT_USERNAME = 'pop1_bot';

	protected Bootstrap $app;
	protected FakeHttpClient $http;
	protected Player $owner;
	protected Player $admin;

	protected int $next_tg_id = 2000;

	/**
		Directory of the uploaded pictures of this test (removed in tearDown).
	*/
	protected string $media_dir = '';

	protected function setUp(): void {
		$this->media_dir = sys_get_temp_dir() . '/p1bot_media_' . bin2hex(random_bytes(6));
		$this->db = self::freshDatabase();
		$this->clock = new FrozenClock();
		$this->http = new FakeHttpClient();
		$this->app = new Bootstrap($this->db, $this->clock, $this->config(), $this->http, $this->logger());

		(new ChatRepository($this->db))->ensure(self::CHAT_ID, 'P1 турниры');
		$this->owner = $this->app->players->ensureByTelegram(
			self::OWNER_TG_ID,
			'andrey',
			'Андрей',
			$this->clock->now(),
		);
		$this->app->balances->ensureDefault($this->owner->id);
		$this->admin = $this->player('admin2');
		(new AdminRepository($this->db))->add(self::CHAT_ID, $this->admin->id);
		// Chat admins as Telegram reports them: admin2 (tests may override).
		$admin_tg_id = $this->tgIdOf($this->admin);
		$this->http->onTelegram('getChatAdministrators', static function () use ($admin_tg_id): array {
			return [
				'ok' => true,
				'result' => [
					[
						'status' => 'administrator',
						'user' => [
							'id' => $admin_tg_id,
							'is_bot' => false,
							'first_name' => 'Admin2',
							'username' => 'admin2',
						],
					],
				],
			];
		});
	}

	protected function tearDown(): void {
		foreach (glob($this->media_dir . '/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->media_dir);
		parent::tearDown();
	}

	/**
		Override to capture log lines (null = logging off).
	*/
	protected function logger(): ?\P1Bot\Support\Logger {
		return null;
	}

	/**
		@return array<string, mixed>
	*/
	protected function config(): array {
		return [
			'owner_tg_id' => self::OWNER_TG_ID,
			'telegram' => ['token' => self::BOT_ID . ':TEST', 'username' => self::BOT_USERNAME],
			'openai' => ['api_key' => '', 'model' => 'gpt-6-luna', 'reasoning_effort' => 'low'],
			'tournament' => [
				'default_max_players' => 24,
				'anyone_can_create' => false,
				'registration_close_minutes' => 20,
				'pair_bonus_min_level' => 4,
				'pair_bonus_offset' => 3,
			],
			'cron' => ['reminder_minutes' => [60, 15], 'finish_after_hours' => 2],
			// Off for the other tests, which send many group requests in a row; GroupRateLimitTest turns it on.
			'group_rate_limit' => ['max_requests' => 0, 'window_minutes' => 5],
			'paths' => ['media' => $this->media_dir],
			// Tests run one deletion pass per cron run, without sleeping.
			'group_auto_delete' => ['seconds' => 30, 'interval_seconds' => 5, 'loop_seconds' => 0],
			'random' => new FixedRandom(0),
		];
	}

	/**
		SQLite in-memory by default. Set P1BOT_TEST_MYSQL_DSN (+ _USER/_PASSWORD) to run the same
		tests against an empty MySQL/MariaDB database using the real migrations/*.sql.
	*/
	protected static function freshDatabase(): Database {
		$dsn = getenv('P1BOT_TEST_MYSQL_DSN');
		if ($dsn === false || $dsn === '') {
			$db = new Database(new PDO('sqlite::memory:'));
			$db->pdo()->exec((string) file_get_contents(__DIR__ . '/schema.sqlite.sql'));
			return $db;
		}

		$pdo = new PDO($dsn, (string) getenv('P1BOT_TEST_MYSQL_USER'), (string) getenv('P1BOT_TEST_MYSQL_PASSWORD'));
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
		foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
			$pdo->exec("DROP TABLE `$table`");
		}
		$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
		foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $migration) {
			$pdo->exec((string) file_get_contents($migration));
		}
		return new Database($pdo);
	}

	/**
		Signed Mini App initData for the player (as Telegram would send it now).
	*/
	protected function initDataFor(Player $player): string {
		return WebAppInitData::sign([
			'auth_date' => (string) $this->clock->now()->getTimestamp(),
			'user' => (string) json_encode([
				'id' => $player->tg_user_id,
				'first_name' => $player->display_name,
				'username' => $player->username,
			], JSON_UNESCAPED_UNICODE),
		], (string) $this->config()['telegram']['token']);
	}

	/**
		Submits the Mini App creation form as $who.
		$line is "23.11 20:00 | Название | 3 | 3,3,4 | 30": start (МСК) | title | team size |
		level (per-player list, or one number = sum) | optional limit.

		@return string|null the form error, null when the draft was created
	*/
	protected function newDraft(Player $who, string $line): ?string {
		$parts = array_map('trim', explode('|', $line));
		$start = MoscowTime::parseHuman($parts[0], $this->clock->now())->setTimezone(MoscowTime::zone());
		$team_size = (int) ($parts[2] ?? 0);
		$form = [
			'title' => $parts[1] ?? '',
			'date' => $start->format('Y-m-d'),
			'time' => $start->format('H:i'),
			'team_size' => $team_size,
			'max_players' => isset($parts[4]) && $parts[4] !== ''
				? (int) $parts[4]
				: (int) $this->config()['tournament']['default_max_players'],
		];
		$level = $parts[3] ?? '';
		if (preg_match('/^\d+$/', $level) === 1 && $team_size > 1) {
			$form['level_mode'] = 'sum';
			$form['points'] = (int) $level;
		} elseif ($level !== '' && $level !== '-') {
			$form['level_mode'] = 'players';
			$form['levels'] = Levels::parseReferenceTeam($level);
		}
		return $this->submitForm($who, $form);
	}

	/**
		@param array<string, mixed> $form
		@return string|null the form error, null on success
	*/
	protected function submitForm(Player $who, array $form, ?string $token = null): ?string {
		$this->app->chats->ensure((int) $who->tg_user_id, $who->display_name);
		$token = $token ?? (string) $this->app->create_form->issueToken($who);
		if (!array_key_exists('map', $form)) {
			$form['map'] = 'Classic';
		}
		try {
			$this->app->create_form->submit($this->initDataFor($who), $token, $form);
		} catch (WebAppFormError $e) {
			return $e->getMessage();
		}
		return null;
	}

	/**
		Telegram user id of a player created with player().
	*/
	protected function tgIdOf(Player $player): int {
		return (int) $player->tg_user_id;
	}

	/**
		Raw Telegram update with a group message.

		@param array<string, mixed> $extra merged into the message
		@return array<string, mixed>
	*/
	protected function groupMessage(Player $from, string $text, array $extra = []): array {
		return $this->message(
			$from,
			$text,
			$extra,
			['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => 'P1 турниры'],
		);
	}

	/**
		Raw Telegram update with a message in the private chat with the bot (chat id = user id).

		@param array<string, mixed> $extra merged into the message
		@return array<string, mixed>
	*/
	protected function privateMessage(Player $from, string $text, array $extra = []): array {
		return $this->message(
			$from,
			$text,
			$extra,
			['id' => $this->tgIdOf($from), 'type' => 'private', 'first_name' => $from->display_name],
		);
	}

	/**
		@param array<string, mixed> $extra
		@param array<string, mixed> $chat
		@return array<string, mixed>
	*/
	protected function message(Player $from, string $text, array $extra, array $chat): array {
		static $update_id = 1;
		static $message_id = 1;
		$entities = [];
		if (str_starts_with($text, '/')) {
			$len = strcspn($text, " \n");
			$entities[] = ['type' => 'bot_command', 'offset' => 0, 'length' => mb_strlen(mb_substr($text, 0, $len))];
		}
		if (preg_match_all('/@\w+/u', $text, $m, PREG_OFFSET_CAPTURE)) {
			foreach ($m[0] as [$mention, $byte_offset]) {
				$before = substr($text, 0, $byte_offset);
				$entities[] = [
					'type' => 'mention',
					'offset' => intdiv(strlen(mb_convert_encoding($before, 'UTF-16LE', 'UTF-8')), 2),
					'length' => intdiv(strlen(mb_convert_encoding($mention, 'UTF-16LE', 'UTF-8')), 2),
				];
			}
		}
		usort($entities, static fn (array $a, array $b): int => $a['offset'] <=> $b['offset']);
		return [
			'update_id' => $update_id++,
			'message' => $extra + [
				'message_id' => $message_id++,
				'chat' => $chat,
				'from' => [
					'id' => $this->tgIdOf($from),
					'is_bot' => false,
					'first_name' => $from->display_name,
					'username' => $from->username,
				],
				'date' => 0,
				'text' => $text,
				'entities' => $entities,
			],
		];
	}

	/**
		@param array<string, mixed> $raw
	*/
	protected function dispatch(array $raw): void {
		$this->app->router->handle(\P1Bot\Telegram\Update::fromArray($raw));
	}

	/**
		Raw callback_query update: a button pressed in the private chat (or in $chat_id).

		@return array<string, mixed>
	*/
	protected function press(Player $from, string $data, int $message_id = 1, ?int $chat_id = null): array {
		static $callback_id = 1;
		$chat_id = $chat_id ?? $this->tgIdOf($from);
		return [
			'update_id' => 900000 + $callback_id,
			'callback_query' => [
				'id' => 'cb' . $callback_id++,
				'from' => [
					'id' => $this->tgIdOf($from),
					'is_bot' => false,
					'first_name' => $from->display_name,
					'username' => $from->username,
				],
				'data' => $data,
				'message' => [
					'message_id' => $message_id,
					'chat' => $chat_id < 0
						? ['id' => $chat_id, 'type' => 'supergroup', 'title' => 'P1 турниры']
						: ['id' => $chat_id, 'type' => 'private'],
				],
			],
		];
	}

	protected function player(string $username): Player {
		return $this->app->players->ensureByTelegram(
			$this->next_tg_id++,
			$username,
			ucfirst($username),
			$this->clock->now(),
		);
	}

	/**
		Row without tg_user_id, display name = username (like old placeholders; /addplayer creates such rows with display name '').
	*/
	protected function insertPlaceholder(string $username): Player {
		$username = \P1Bot\Repository\PlayerRepository::normalizeUsername($username);
		$id = $this->db->insert(
			'INSERT INTO players (tg_user_id, username, display_name, created_at) VALUES (NULL, :u, :d, :c)',
			[
				'u' => $username,
				'd' => $username,
				'c' => \P1Bot\Support\DateFormat::toDb($this->clock->now()),
			],
		);
		return $this->app->players->find($id) ?? throw new \LogicException('placeholder insert failed');
	}

	/**
		Owner sets a level in the default scale.
	*/
	protected function rate(Player $player, int|float $level): void {
		$this->app->balances->setLevel(self::CHAT_ID, $this->owner->id, $player->id, $level);
	}

	/**
		A null reference creates a legacy row without a level limit (no longer possible via the bot).
	*/
	/**
		Mock getChatMember so $player is left from every group (cannot create; join also refused).
		Use when the test only checks create refusal. Prefer ownerAbsentFromGroups() when the
		player must still be able to join.
	*/
	protected function withoutSharedOwnerGroup(Player $player): void {
		$this->app->create_access->clearCache();
		$this->http->onTelegram('getChatMember', function (array $json) use ($player): array {
			$user_id = (int) $json['user_id'];
			$status = $user_id === self::OWNER_TG_ID ? 'member' : (
				$user_id === $this->tgIdOf($player) ? 'left' : 'member'
			);
			return [
				'ok' => true,
				'result' => [
					'status' => $status,
					'user' => ['id' => $user_id, 'is_bot' => false, 'first_name' => 'U'],
				],
			];
		});
	}

	/**
		Owner looks absent from groups: only the owner (isOwner) may create; everyone else is a
		member and can join. Clears CreateAccess cache by rebuilding? Cache is per Bootstrap —
		call before the first membership check for the player under test.
	*/
	protected function ownerAbsentFromGroups(): void {
		$this->app->create_access->clearCache();
		$this->http->onTelegram('getChatMember', function (array $json): array {
			$user_id = (int) $json['user_id'];
			$status = $user_id === self::OWNER_TG_ID ? 'left' : 'member';
			return [
				'ok' => true,
				'result' => [
					'status' => $status,
					'user' => ['id' => $user_id, 'is_bot' => false, 'first_name' => 'U'],
				],
			];
		});
	}

	protected function everyoneIsGroupMember(): void {
		$this->app->create_access->clearCache();
		$this->http->onTelegram('getChatMember', function (array $json): array {
			$user_id = (int) $json['user_id'];
			return [
				'ok' => true,
				'result' => [
					'status' => 'member',
					'user' => ['id' => $user_id, 'is_bot' => false, 'first_name' => 'U'],
				],
			];
		});
	}

	protected function openTournament(
		int $team_size = 3,
		?string $reference = '3,3,4',
		?int $max_players = null,
	): Tournament {
		if ($reference === null) {
			$t = $this->app->tournament_repo->create([
				'chat_id' => self::CHAT_ID,
				'organizer_id' => $this->owner->id,
				'title' => 'Субботний кубок',
				'starts_at' => \P1Bot\Domain\MoscowTime::parse('2026-11-14 19:00'),
				'team_size' => $team_size,
				'balance_id' => null,
				'reference_team' => null,
				'max_points' => null,
				'max_players' => $max_players ?? 24,
				'status' => \P1Bot\Domain\TournamentStatus::DRAFT,
			], $this->clock->now());
			return $this->app->tournaments->openRegistration($this->owner->id, $t->id);
		}
		$t = $this->app->tournaments->create(new CreateTournament(
			self::CHAT_ID,
			$this->owner->id,
			'Субботний кубок',
			'2026-11-14 19:00',
			$team_size,
			$reference,
			null,
			$max_players,
		));
		return $this->app->tournaments->openRegistration($this->owner->id, $t->id);
	}
}
