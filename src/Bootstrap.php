<?php

declare(strict_types=1);

namespace P1Bot;

use P1Bot\Ai\AiClient;
use P1Bot\Ai\Assistant;
use P1Bot\Ai\Dispatcher;
use P1Bot\Ai\OpenAiClient;
use P1Bot\View\PlayersList;
use P1Bot\View\WebAppUrl;
use P1Bot\App\Announcer;
use P1Bot\App\CreateAccess;
use P1Bot\App\CreateTournamentForm;
use P1Bot\App\GroupChat;
use P1Bot\App\GroupMessageDeleter;
use P1Bot\App\CronRunner;
use P1Bot\App\DraftCards;
use P1Bot\App\GroupRateLimit;
use P1Bot\App\GroupRedirect;
use P1Bot\App\TeamDisbandNotifier;
use P1Bot\App\PlayerResolver;
use P1Bot\App\UsernameResolver;
use P1Bot\App\PendingPlayerRunner;
use P1Bot\App\OrganizerTeams;
use P1Bot\App\TeamListSync;
use P1Bot\App\PendingTextGuard;
use P1Bot\App\PlayerForm;
use P1Bot\App\SuperAdmin;
use P1Bot\App\TournamentImages;
use P1Bot\App\RoomCode;
use P1Bot\App\RoomCodeForm;
use P1Bot\App\SoloForm;
use P1Bot\App\TeamForm;
use P1Bot\App\TeamCards;
use P1Bot\App\PrivateGroups;
use P1Bot\App\PrivateViews;
use P1Bot\App\TournamentListing;
use P1Bot\App\WebAppPicker;
use P1Bot\App\TournamentResolver;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Levels;
use P1Bot\Domain\BalanceService;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\NickService;
use P1Bot\Domain\PlayerAdmin;
use P1Bot\Domain\PlayersImport;
use P1Bot\Domain\TournamentService;
use P1Bot\Handlers\AdminCommands;
use P1Bot\Handlers\CallbackHandler;
use P1Bot\Handlers\MessageHandler;
use P1Bot\Handlers\PrivateChatHandler;
use P1Bot\Handlers\UpdateRouter;
use P1Bot\Http\CurlHttpClient;
use P1Bot\Http\HttpClient;
use P1Bot\Repository\AdminRepository;
use P1Bot\Repository\BalanceRepository;
use P1Bot\Repository\ChatRepository;
use P1Bot\Repository\EditedReplyRepository;
use P1Bot\Repository\GroupNoticeRepository;
use P1Bot\Repository\GroupRateRepository;
use P1Bot\Repository\ConversationRepository;
use P1Bot\Repository\PendingActionRepository;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\SignupRepository;
use P1Bot\Repository\RoomCodeRepository;
use P1Bot\Repository\SoloPlayerRepository;
use P1Bot\Repository\TeamListRepository;
use P1Bot\Repository\TeamRepository;
use P1Bot\Repository\TournamentAnnouncementRepository;
use P1Bot\Repository\TournamentRepository;
use P1Bot\Repository\WebAppContextRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\RandomSource;
use P1Bot\Support\SystemRandom;
use P1Bot\Support\Database;
use P1Bot\Support\DialogLog;
use P1Bot\Support\ImageStore;
use P1Bot\Support\SuLog;
use P1Bot\Support\Logger;
use P1Bot\Telegram\BotApi;
use P1Bot\Telegram\BotIdentity;
use P1Bot\Telegram\ChatAdminSync;
use P1Bot\Telegram\DialogLoggingApi;
use P1Bot\Telegram\GroupDeletionApi;
use P1Bot\Telegram\TeamListTrackingApi;
use P1Bot\Repository\GroupDeletionRepository;
use P1Bot\Telegram\TelegramApi;

/**
	Hand-wired service container (no framework).
*/
class Bootstrap {
	public PlayerRepository $players;
	public ChatRepository $chats;
	public AdminRepository $admins;
	public BalanceRepository $balance_repo;
	public TournamentRepository $tournament_repo;
	public TeamRepository $team_repo;
	public SoloPlayerRepository $solo_repo;
	public SignupRepository $signup_repo;
	public ConversationRepository $conversations;

	public AccessPolicy $access;
	public BalanceService $balances;
	public TournamentService $tournaments;
	public NickService $nicks;
	public PlayersImport $players_import;
	public TeamService $teams;

	public Logger $logger;
	public DialogLog $dialogs;
	public HttpClient $http;
	public BotIdentity $bot;
	public TelegramApi $telegram;
	public GroupDeletionRepository $group_deletions;
	public GroupDeletionApi $group_deletion_api;
	public ChatAdminSync $admin_sync;
	public UpdateRouter $router;
	public Announcer $announcer;
	public DraftCards $drafts;
	public TournamentListing $listing;
	public PlayerResolver $player_resolver;
	public TeamCards $team_cards;
	public OrganizerTeams $organizer_teams;
	public TeamListRepository $team_lists;
	public TeamListSync $team_list_sync;
	public PendingTextGuard $pending_guard;
	public TournamentResolver $tournament_resolver;
	public Dispatcher $dispatcher;
	public ?Assistant $assistant = null;
	public PrivateGroups $private_groups;
	public CreateAccess $create_access;
	public TeamDisbandNotifier $disband_notifier;
	public RandomSource $random;
	public GroupRedirect $group_redirect;
	public ?GroupChat $group_chat = null;
	public TournamentAnnouncementRepository $announcements;
	public WebAppContextRepository $webapp_contexts;
	public WebAppPicker $webapp_picker;
	public CreateTournamentForm $create_form;
	public TeamForm $team_form;
	public SoloForm $solo_form;
	public RoomCode $room_code;
	public RoomCodeForm $room_form;
	public PlayerAdmin $player_admin;
	public PlayerForm $player_form;
	public SuperAdmin $super_admin;
	public TournamentImages $images;
	public PlayersList $players_list;
	public PrivateViews $private_views;

	/**
		@var array<string, mixed>
	*/
	public array $config;

	/**
		@param array<string, mixed> $config see config/config.php; missing keys get defaults
	*/
	public function __construct(
		public Database $db,
		public Clock $clock,
		array $config,
		?HttpClient $http = null,
		?Logger $logger = null,
	) {
		$this->config = $config;
		$this->logger = $logger ?? Logger::null();
		$this->http = $http ?? new CurlHttpClient();
		Levels::configure($config['tournament'] ?? []);

		$this->players = new PlayerRepository($db);
		$this->chats = new ChatRepository($db);
		$this->admins = new AdminRepository($db);
		$this->balance_repo = new BalanceRepository($db);
		$this->tournament_repo = new TournamentRepository($db);
		$this->team_repo = new TeamRepository($db);
		$this->solo_repo = new SoloPlayerRepository($db);
		$this->signup_repo = new SignupRepository($db);
		$this->conversations = new ConversationRepository($db);

		$owner_tg_id = (int) ($config['owner_tg_id'] ?? 0);
		$this->access = new AccessPolicy(
			$this->admins,
			$this->players,
			$owner_tg_id,
			(bool) ($config['tournament']['anyone_can_create'] ?? false),
		);
		$this->balances = new BalanceService($this->balance_repo, $this->players, $this->access, $db, $clock);
		$registration_close_minutes = (int) ($config['tournament']['registration_close_minutes'] ?? 20);
		$this->tournaments = new TournamentService(
			$this->tournament_repo,
			$this->team_repo,
			$this->solo_repo,
			$this->balance_repo,
			$this->access,
			$db,
			$clock,
			(int) ($config['tournament']['default_max_players'] ?? 24),
			$registration_close_minutes,
		);
		$this->teams = new TeamService(
			$this->team_repo,
			$this->solo_repo,
			$this->tournament_repo,
			$this->players,
			$this->balances,
			$this->access,
			$db,
			$clock,
			$registration_close_minutes,
			$this->signup_repo,
		);

		$token = (string) ($config['telegram']['token'] ?? '');
		$this->bot = new BotIdentity(
			BotApi::botIdFromToken($token),
			(string) ($config['telegram']['username'] ?? ''),
			$owner_tg_id,
		);
		$this->dialogs = new DialogLog($this->dialogDir(), $clock);
		// Every reply during a user interaction also goes to that user's dialog log.
		$dialog_api = new DialogLoggingApi(new BotApi($this->http, $token, 15, $this->logger), $this->dialogs);
		// Editing the tracked «👥 Команды» list into another screen stops its auto-update (TeamListSync
		// itself edits through $dialog_api, past this decorator).
		$this->team_lists = new TeamListRepository($db);
		$this->telegram = new TeamListTrackingApi($dialog_api, $this->team_lists);
		// Auto-delete of queued group replies: messages sent to groups while UpdateRouter has a
		// group reply scope open are queued (allow-list).
		$this->group_deletions = new GroupDeletionRepository($db);
		$this->group_deletion_api = new GroupDeletionApi(
			$this->telegram,
			$this->group_deletions,
			$clock,
			(int) ($this->config['group_auto_delete']['seconds'] ?? 30),
			$this->logger,
		);
		$this->telegram = $this->group_deletion_api;
		$this->admin_sync = new ChatAdminSync(
			$this->telegram,
			$this->chats,
			$this->admins,
			$this->players,
			$clock,
			$this->bot,
			$this->logger,
			(int) ($config['admins_cache_minutes'] ?? 10),
		);

		$username_lookup = null;
		$api_id = (int) ($config['tg_api_id'] ?? 0);
		$api_hash = trim((string) ($config['tg_api_hash'] ?? ''));
		if ($api_id > 0 && $api_hash !== '') {
			$ur = $config['username_resolve'] ?? [];
			$username_lookup = new UsernameResolver([
				'api_id' => $api_id,
				'api_hash' => $api_hash,
				'token' => (string) ($config['telegram']['token'] ?? ''),
				'python' => (string) ($ur['python'] ?? 'python3.11'),
				'script' => (string) ($ur['script'] ?? ($config['paths']['root'] ?? '') . '/bin/resolve_username.py'),
				'session_dir' => (string) ($ur['session_dir'] ?? ($config['paths']['runtime'] ?? \sys_get_temp_dir())),
				'timeout' => (int) ($ur['timeout'] ?? 10),
				'negative_ttl' => (int) ($ur['negative_ttl'] ?? 600),
				'root' => (string) ($config['paths']['root'] ?? ''),
			], $clock, $this->logger);
		}
		$pending_actions = new PendingActionRepository($db);
		$this->player_resolver = new PlayerResolver(
			$this->players,
			$clock,
			$this->bot->username,
			$username_lookup,
			$pending_actions,
		);
		$this->tournament_resolver = new TournamentResolver($this->tournament_repo);
		$this->announcements = new TournamentAnnouncementRepository($db);
		$media = (array) ($config['media'] ?? []);
		$this->images = new TournamentImages(
			new ImageStore(
				(string) ($config['paths']['media'] ?? dirname(__DIR__) . '/public/media'),
				max(1024, (int) ($media['max_bytes'] ?? 5242880)),
			),
			$this->tournament_repo,
			(bool) ($media['tournament_images_enabled'] ?? true),
			WebAppUrl::mediaBase(
				(string) ($config['telegram']['webhook_url'] ?? ''),
				(string) ($media['base_url'] ?? ''),
			),
		);
		// A deleted draft takes its picture with it.
		$this->tournaments->setImageDeleter(fn (?string $name) => $this->images->discard($name));
		$this->announcer = new Announcer(
			$this->telegram,
			$this->tournaments,
			$this->players,
			$this->bot,
			$this->logger,
			$this->tournament_resolver,
			$this->chats,
			$this->announcements,
			$this->balances,
			$this->images,
		);
		$this->listing = new TournamentListing($this->tournaments, $this->announcer);
		$this->drafts = new DraftCards(
			$this->telegram,
			$this->tournaments,
			$this->players,
			$this->balance_repo,
			$this->conversations,
			$this->announcer,
			$this->access,
			$clock,
			$this->logger,
			(int) ($config['conversation_ttl_minutes'] ?? 30),
		);
		$this->create_access = new CreateAccess(
			$this->telegram,
			$this->chats,
			$this->players,
			$this->access,
			$clock,
			$this->logger,
			$owner_tg_id,
			(bool) ($config['tournament']['anyone_can_create'] ?? false),
		);
		$this->private_groups = new PrivateGroups(
			$this->chats,
			$this->players,
			$this->access,
			$this->admin_sync,
			$this->telegram,
			$this->logger,
			(bool) ($config['tournament']['anyone_can_create'] ?? false),
			$this->create_access,
		);
		$this->random = $config['random'] ?? new SystemRandom();
		$this->disband_notifier = new TeamDisbandNotifier(
			$this->telegram,
			$this->bot,
			$this->players,
			$this->logger,
			$this->tournament_repo,
		);
		$this->group_redirect = new GroupRedirect($this->bot, $this->tournaments, $this->tournament_resolver);
		$this->nicks = new NickService(
			$this->players,
			$this->access,
			$this->db,
			$clock,
		);
		$this->players_import = new PlayersImport(
			$this->nicks,
			$this->players,
			$this->balances,
			$this->access,
			$this->db,
		);
		$this->team_cards = new TeamCards(
			$this->telegram,
			$this->tournaments,
			$this->teams,
			$this->players,
			$this->access,
			$this->private_groups,
		);
		$this->organizer_teams = new OrganizerTeams(
			$this->telegram,
			$this->tournaments,
			$this->teams,
			$this->team_repo,
			$this->access,
			$this->players,
			null,
			$this->team_lists,
			$clock,
			$dialog_api,
			$this->solo_repo,
			$this->logger,
			$this->bot->username,
		);
		$this->team_list_sync = new TeamListSync(
			$dialog_api,
			$this->team_lists,
			$this->tournaments,
			$this->players,
			$this->access,
			$this->organizer_teams,
			$db,
			$clock,
			$this->logger,
		);
		$this->pending_guard = new PendingTextGuard($pending_actions, $clock, $this->telegram);
		$this->webapp_contexts = new WebAppContextRepository($db);
		$this->webapp_picker = new WebAppPicker(
			$this->webapp_contexts,
			$this->players,
			$this->balances,
			$this->access,
			$this->telegram,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
		);
		$this->team_form = new TeamForm(
			$this->webapp_contexts,
			$this->players,
			$this->teams,
			$this->team_repo,
			$this->tournaments,
			$this->access,
			$this->balances,
			$this->announcer,
			$this->team_cards,
			$this->disband_notifier,
			$pending_actions,
			$this->telegram,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
			$this->bot->username,
			$this->dialogs,
		);
		$this->team_cards->setForm($this->team_form);
		$this->solo_form = new SoloForm(
			$this->webapp_contexts,
			$this->players,
			$this->solo_repo,
			$this->teams,
			$this->tournaments,
			$this->access,
			$this->announcer,
			$this->telegram,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
			$this->bot->username,
			$this->logger,
		);
		$this->organizer_teams->setSoloForm($this->solo_form);
		$room_config = (array) ($config['room_code'] ?? []);
		$this->room_code = new RoomCode(
			new RoomCodeRepository($this->db),
			$this->players,
			$this->team_repo,
			$this->teams,
			$this->tournaments,
			$this->access,
			$this->telegram,
			$clock,
			$this->logger,
			$this->bot->username,
			(int) ($room_config['send_before_minutes'] ?? 60),
			(int) ($room_config['batch_size'] ?? 25),
			(int) ($room_config['batch_pause_ms'] ?? 1000),
		);
		$this->room_form = new RoomCodeForm(
			$this->webapp_contexts,
			$this->players,
			$this->tournaments,
			$this->access,
			$this->room_code,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
		);
		$this->organizer_teams->setRoomCode($this->room_code, $this->room_form);
		$this->organizer_teams->setForm($this->team_form);
		$this->create_form = new CreateTournamentForm(
			$this->webapp_contexts,
			$this->players,
			$this->tournaments,
			$this->create_access,
			$this->private_groups,
			$this->announcer,
			$this->drafts,
			$pending_actions,
			$this->telegram,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
			$this->bot->username,
			$this->dialogs,
		);
		$this->player_admin = new PlayerAdmin(
			$this->players,
			$this->nicks,
			$this->balances,
			$this->access,
			$db,
			$clock,
			$this->logger,
		);
		$this->super_admin = new SuperAdmin(
			$this->access,
			$this->players,
			$this->telegram,
			new SuLog($this->suLogDir(), $clock),
		);
		$this->player_form = new PlayerForm(
			$this->webapp_contexts,
			$this->players,
			$this->player_admin,
			$this->access,
			$this->balances,
			$this->telegram,
			$clock,
			(string) ($config['telegram']['token'] ?? ''),
			(string) ($config['telegram']['webhook_url'] ?? ''),
			$this->bot->username,
			trim((string) ($config['telegram']['miniapp_short_name'] ?? '')),
			$this->super_admin,
		);
		$this->players_list = new PlayersList(
			$this->players,
			$this->balances,
			$this->player_form,
		);

		$commands = new AdminCommands(
			$this->telegram,
			$this->bot,
			$this->tournaments,
			$this->balances,
			$this->balance_repo,
			$this->players,
			$this->tournament_resolver,
			$this->player_resolver,
			$this->announcer,
			$clock,
			$this->drafts,
			$this->listing,
			$this->private_groups,
			$this->create_access,
			$this->nicks,
			$this->team_cards,
			$this->team_repo,
			$this->webapp_picker,
			$pending_actions,
			$this->players_import,
			$this->players_list,
			$this->super_admin,
		);
		$commands->setCreateForm($this->create_form);
		$commands->setPlayerForm($this->player_form);
		$this->drafts->setCreateForm($this->create_form);
		$this->drafts->setImages($this->images);
		$this->create_form->setImages($this->images);

		$this->dispatcher = new Dispatcher(
			$this->tournaments,
			$this->teams,
			$this->balances,
			$this->players,
			$this->tournament_resolver,
			$this->player_resolver,
			$this->announcer,
			$this->logger,
		);
		$ai = $this->makeAiClient();
		if ($ai !== null) {
			$this->assistant = new Assistant(
				$ai,
				$this->dispatcher,
				$this->conversations,
				$this->bot,
				$clock,
				$this->logger,
				$this->systemPrompt(),
				(int) ($config['conversation_ttl_minutes'] ?? 30),
			);
		}

		$messages = new MessageHandler(
			$this->telegram,
			$this->bot,
			$this->assistant,
			$this->logger,
			$this->tournaments,
			$this->drafts,
			$this->listing,
			$this->private_groups,
			$this->players_list,
		);
		$views = new PrivateViews(
			$this->telegram,
			$this->tournaments,
			$this->teams,
			$this->announcer,
			$this->listing,
			$this->private_groups,
			$this->access,
			$this->team_cards,
		);
		$this->private_views = $views;
		$views->setCreateForm($this->create_form);
		$views->setImages($this->images);
		$this->create_form->setViews($views);
		$views->setTeamForm($this->team_form);
		$views->setRoomCode($this->room_code, $this->room_form);
		$this->team_form->setViews($views);
		$commands->setPrivateViews($views);
		$messages->setViews($views);
		$messages->setAnnouncer($this->announcer);
		$this->group_chat = new GroupChat(
			$this->telegram,
			$this->bot,
			$this->tournaments,
			$this->teams,
			$this->tournament_resolver,
			$this->group_redirect,
			$commands,
			$this->random,
			$this->logger,
			$this->announcer,
		);
		$pending_runner = new PendingPlayerRunner(
			$this->telegram,
			$pending_actions,
			$this->players,
			$this->balances,
			$this->access,
			$clock,
			$this->nicks,
			$this->teams,
			$this->dispatcher,
			$this->announcer,
		);
		$callbacks = new CallbackHandler(
			$this->telegram,
			$this->bot,
			$this->tournaments,
			$this->teams,
			$this->announcer,
			$this->drafts,
			$this->private_groups,
			$views,
			$this->conversations,
			$clock,
			(int) ($config['conversation_ttl_minutes'] ?? 30),
			$this->disband_notifier,
			$pending_runner,
			$this->team_cards,
			$this->players,
			$this->organizer_teams,
			$this->pending_guard,
			$this->team_form,
			$this->room_code,
			$this->room_form,
		);
		$this->router = new UpdateRouter(
			$this->telegram,
			$this->bot,
			$this->chats,
			$this->players,
			$this->admin_sync,
			$this->access,
			$clock,
			$commands,
			$messages,
			$callbacks,
			new EditedReplyRepository($db),
			$this->logger,
			new PrivateChatHandler(
				$this->telegram,
				$this->bot,
				$this->access,
				$this->admin_sync,
				$this->players,
				$this->tournaments,
				$this->private_groups,
				$views,
				$this->drafts,
				$commands,
				$messages,
				$clock,
				$this->create_access,
				$this->team_form,
				$this->pending_guard,
				$this->player_form,
			),
			$this->group_redirect,
			$this->dialogs,
			$this->group_chat,
			$this->team_list_sync,
			new GroupRateLimit(
				$this->telegram,
				new GroupRateRepository($db),
				$this->access,
				$this->bot,
				$clock,
				$this->logger,
				(int) (($this->config['group_rate_limit'] ?? [])['max_requests'] ?? 3),
				(int) (($this->config['group_rate_limit'] ?? [])['window_minutes'] ?? 5),
			),
			$this->group_deletion_api,
		);
	}

	public function cron(): CronRunner {
		$cron = $this->config['cron'] ?? [];
		return new CronRunner(
			$this->tournaments,
			$this->conversations,
			$this->players,
			$this->announcer,
			$this->telegram,
			$this->clock,
			$this->logger,
			array_map('intval', (array) ($cron['reminder_minutes'] ?? [60, 15])),
			(int) ($cron['finish_after_hours'] ?? 2),
			$this->chats,
			new GroupNoticeRepository($this->db),
			(bool) ($cron['remind_all_groups'] ?? true),
			$this->bot->username,
			$this->images,
			$this->team_list_sync,
			$this->room_code,
			new GroupMessageDeleter(
				$this->group_deletions,
				$this->telegram,
				$this->clock,
				$this->logger,
				(int) ($this->config['group_auto_delete']['seconds'] ?? 30),
				(int) ($this->config['group_auto_delete']['interval_seconds'] ?? 5),
				(int) ($this->config['group_auto_delete']['loop_seconds'] ?? 55),
			),
		);
	}

	/**
		null when OPENAI_API_KEY is empty: the bot then answers mentions with a short help.
	*/
	protected function makeAiClient(): ?AiClient {
		$openai = $this->config['openai'] ?? [];
		$key = (string) ($openai['api_key'] ?? '');
		if ($key === '') {
			return null;
		}
		return new OpenAiClient(
			$this->http,
			$key,
			(string) ($openai['model'] ?? 'gpt-6-luna'),
			(string) ($openai['reasoning_effort'] ?? 'low'),
			(string) ($openai['base_url'] ?? 'https://api.openai.com/v1'),
			(int) ($openai['timeout'] ?? 30),
			$this->logger,
		);
	}

	/**
		storage/logs/dialogs, or null (off) when DIALOG_LOG=0 or there is no logs path (tests).
	*/
	protected function dialogDir(): ?string {
		$logs = (string) ($this->config['paths']['logs'] ?? '');
		if ($logs === '' || !($this->config['dialog_log'] ?? true)) {
			return null;
		}
		return (string) ($this->config['paths']['dialogs'] ?? $logs . '/dialogs');
	}

	/**
		storage/logs, where su.log (the /su audit trail) goes; null (off) without a logs path (tests).
	*/
	protected function suLogDir(): ?string {
		$logs = (string) ($this->config['paths']['logs'] ?? '');
		return $logs === '' ? null : $logs;
	}

	protected function systemPrompt(): string {
		$path = (string) ($this->config['paths']['prompt'] ?? dirname(__DIR__) . '/config/prompts/system.md');
		$prompt = is_file($path) ? (string) file_get_contents($path) : '';
		$prompt = str_replace('{bot_username}', $this->bot->username, $prompt);
		return self::withPersonaName($prompt, (string) ($this->config['persona_name'] ?? ''));
	}

	/**
		BOT_PERSONA_NAME: when set, the prompt tells the model her name (after the first line).
	*/
	public static function withPersonaName(string $prompt, string $name): string {
		$name = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 50);
		if ($name === '') {
			return $prompt;
		}
		$line = sprintf('Тебя зовут %s. Если спрашивают, как тебя зовут, представляйся так.', $name);
		$parts = explode("\n", $prompt, 2);
		return $parts[0] . "\n" . $line . (isset($parts[1]) ? "\n" . $parts[1] : '');
	}

	/**
		@param array<string, mixed> $config
	*/
	public static function fromConfig(array $config, ?Logger $logger = null): self {
		return new self(
			Database::fromConfig($config['db']),
			new Support\SystemClock(),
			$config,
			null,
			$logger ?? Logger::fromConfig($config),
		);
	}

	/**
		The owner always has a player row and the default balance scale exists.
	*/
	public function ensureOwner(): void {
		if ($this->bot->owner_tg_id === 0) {
			return;
		}
		$owner = $this->players->ensureTelegramId($this->bot->owner_tg_id, 'Владелец бота', $this->clock->now());
		$this->balances->ensureDefault($owner->id);
	}
}
