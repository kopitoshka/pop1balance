<?php

declare(strict_types=1);

use P1Bot\Support\Env;

/**
	Application configuration. Values come from the project .env file
	(see .env.example); real environment variables take precedence.
*/

$root = dirname(__DIR__);
Env::load($root . '/.env');

$db_dsn = Env::get('DB_DSN', '');
if ($db_dsn === '') {
	$db_dsn = sprintf(
		'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
		Env::get('DB_HOST', '127.0.0.1'),
		Env::int('DB_PORT', 3306),
		Env::get('DB_NAME', 'p1bot'),
	);
}

$reminders = array_values(array_filter(array_map(
	'intval',
	explode(',', Env::get('REMINDER_MINUTES', '60,15')),
), static function (int $m): bool {
	return $m > 0;
}));

return [
	'telegram' => [
		'token'          => Env::get('TELEGRAM_BOT_TOKEN', ''),
		'username'       => ltrim(Env::get('TELEGRAM_BOT_USERNAME', ''), '@'),
		'webhook_secret' => Env::get('TELEGRAM_WEBHOOK_SECRET', ''),
		'webhook_url'    => Env::get('WEBHOOK_URL', ''),
		// Short name of the Direct Mini App from @BotFather /newapp (t.me/<bot>/<short name>). Empty =
		// the ✏️ links in /players use the two-step t.me/<bot>?start=pe_<id> + button. Not a secret:
		// fill it here, or override with TELEGRAM_MINIAPP_SHORT_NAME in .env.
		'miniapp_short_name' => (string) preg_replace('/[^A-Za-z0-9_]/', '', Env::get('TELEGRAM_MINIAPP_SHORT_NAME', '')),
	],
	'owner_tg_id' => Env::int('BOT_OWNER_TG_ID', 0),
	'openai' => [
		'api_key'          => Env::get('OPENAI_API_KEY', ''),
		'model'            => Env::get('OPENAI_MODEL', 'gpt-6-luna'),
		'reasoning_effort' => Env::get('OPENAI_REASONING_EFFORT', 'low'),
		'base_url'         => Env::get('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
		'timeout'          => Env::int('OPENAI_TIMEOUT', 30),
	],
	'db' => [
		'dsn'      => $db_dsn,
		'user'     => Env::get('DB_USER', ''),
		'password' => Env::get('DB_PASSWORD', ''),
	],
	'tournament' => [
		'default_max_players' => Env::int('DEFAULT_MAX_PLAYERS', 24),
		'anyone_can_create'   => Env::bool('ANYONE_CAN_CREATE_TOURNAMENT', false),
		// Minutes before start when registration auto-closes for players (0 = only manual /close)
		'registration_close_minutes' => Env::int('REGISTRATION_CLOSE_MINUTES', 20),
		// Team strength pair bonus (not .env keys). A pair of players both at
		// this level or higher adds min(level_i, level_j) minus the offset.
		'pair_bonus_min_level' => 4,
		'pair_bonus_offset' => 3,
		// Official player class names, keyed by points (1, 2, 3, 3.5, 4, 5, 6). Change here to rename them everywhere.
		// A tournament limit is shown as «Макс. уровень: 11», not as a class name.
		'level_names' => [
			1 => 'Пехота',
			2 => 'Джип',
			3 => 'БТР',
			'3.5' => 'Тяжёлый БТР',
			4 => 'Полутанк',
			5 => 'Танк',
			6 => 'Тяжёлый танк',
		],
	],
	// Tournament pictures (Mini App upload, shown as a link preview above one-tournament messages).
	'media' => [
		// 1/0: off hides the picture field in the forms and sends no previews
		'tournament_images_enabled' => Env::bool('TOURNAMENT_IMAGES_ENABLED', true),
		// Public URL of the public/media directory. Empty = derived from WEBHOOK_URL (same host and
		// directory + /media). Set it when the pictures are served from another host or path.
		'base_url' => Env::get('MEDIA_BASE_URL', ''),
		// Largest upload in bytes (the PHP upload_max_filesize / post_max_size must allow it)
		'max_bytes' => max(1024, Env::int('MEDIA_MAX_BYTES', 5242880)),
	],
	// Requests to the bot in groups (commands, mentions, replies to the bot), per user across all
	// groups, over a sliding window. Private chat is not limited. 0 in either value = no limit.
	'group_rate_limit' => [
		'max_requests'   => Env::int('GROUP_RATE_LIMIT_MAX', 3),
		'window_minutes' => Env::int('GROUP_RATE_LIMIT_MINUTES', 5),
	],
	// «🔑 Отправить код»: the organizer sends the room code to everyone in the tournament.
	'room_code' => [
		// The button works from this many minutes before the start until the tournament is finished
		'send_before_minutes' => Env::int('ROOM_CODE_SEND_BEFORE_MINUTES', 60),
		// DMs per batch and the shortest time of one batch (Telegram allows about 30 messages a second)
		'batch_size'          => Env::int('ROOM_CODE_BATCH_SIZE', 25),
		'batch_pause_ms'      => Env::int('ROOM_CODE_BATCH_PAUSE_MS', 1000),
	],
	// Auto-delete of bot replies in groups: queued replies (help, lists, redirects, errors, ...) are
	// deleted this many seconds after they were sent. 0 = off. Announcements, the greeting and
	// reminders are never queued.
	'group_auto_delete' => [
		'seconds' => Env::int('GROUP_AUTO_DELETE_SECONDS', 30),
	],
	'admins_cache_minutes'     => Env::int('ADMINS_CACHE_MINUTES', 10),
	'conversation_ttl_minutes' => Env::int('CONVERSATION_TTL_MINUTES', 30),
	// The bot's name for the AI (she speaks in the feminine gender); empty = no name
	'persona_name' => Env::get('BOT_PERSONA_NAME', ''),
	'cron' => [
		'reminder_minutes'   => $reminders === [] ? [60, 15] : $reminders,
		'finish_after_hours' => Env::int('FINISH_AFTER_HOURS', 2),
		// At the first reminder (60 min) also post the tournament to every other group the bot is in
		'remind_all_groups'  => Env::bool('REMIND_ALL_GROUPS', true),
	],
	// debug | info | error (debug also logs every raw update)
	'log_level' => Env::get('LOG_LEVEL', 'info'),
	// Per-user dialog logs in storage/logs/dialogs (1/0)
	'dialog_log' => Env::bool('DIALOG_LOG', true),
	'paths' => [
		'root'   => $root,
		'logs'   => $root . '/storage/logs',
		'prompt' => __DIR__ . '/prompts/system.md',
		'runtime' => $root . '/storage/runtime',
		// Processed tournament pictures; the web server serves it as <MEDIA_BASE_URL>/<file>
		'media'  => $root . '/public/media',
	],
	// MTProto @username resolve (Telethon). Python binary is NOT an .env key.
	'tg_api_id' => Env::int('TG_API_ID', 0),
	'tg_api_hash' => Env::get('TG_API_HASH', ''),
	'username_resolve' => [
		'python' => 'python3.11',
		'script' => $root . '/bin/resolve_username.py',
		'session_dir' => $root . '/storage/runtime',
		'timeout' => 10,
		'negative_ttl' => 600,
	],
];
