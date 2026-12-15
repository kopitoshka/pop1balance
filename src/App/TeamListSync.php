<?php

declare(strict_types=1);

namespace P1Bot\App;

use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Exception\NotFound;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\TeamListRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Database;
use P1Bot\Support\Logger;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\TelegramError;
use Throwable;

/**
	Keeps the last «👥 Команды» list of every user up to date (see team_list_messages).

	Nothing calls it per change. flush() runs once at the end of a webhook update, of a Mini App
	request and of the cron run; it looks at whether anything it depends on was written through the
	database connection since the last time (Database::writeCount), and only then re-renders each
	tracked list for its viewer and edits the message when text or buttons differ. So every path that
	changes teams, solo players, levels, limits or names is covered, whoever calls the services.
	Never throws: a failed edit must not break the action that caused it.
*/
class TeamListSync {
	/**
		Tables whose changes can change a list: tournaments (title, size, limit, status, organizer),
		teams, team_members, solo_players, players (names, nicks), balances and balance_ratings (levels).
	*/
	public const TABLES = ['tournaments', 'teams', 'team_members', 'solo_players', 'players', 'balances', 'balance_ratings'];

	/**
		The buttons carry Mini App links valid for TeamForm::TTL_SECONDS; a list older than this
		many seconds gets fresh links the next time anything changes.
	*/
	public const LINKS_REFRESH_AFTER_SECONDS = TeamForm::TTL_SECONDS - 1800;

	protected int $seen;

	public function __construct(
		protected TelegramApi $api,
		protected TeamListRepository $lists,
		protected TournamentService $tournaments,
		protected PlayerRepository $players,
		protected AccessPolicy $access,
		protected OrganizerTeams $organizer,
		protected Database $db,
		protected Clock $clock,
		protected Logger $logger,
	) {
		$this->seen = $this->db->writeCount(self::TABLES);
	}

	public function flush(): void {
		try {
			$count = $this->db->writeCount(self::TABLES);
			if ($count === $this->seen) {
				return;
			}
			$this->seen = $count;
			foreach ($this->lists->all() as $row) {
				$this->refresh($row);
			}
		} catch (Throwable $e) {
			$this->logger->exception($e, 'team list sync');
		}
	}

	/**
		@param array{player_id: int, tournament_id: int, chat_id: int, message_id: int, signature: string, updated_at: \DateTimeImmutable, screen: string} $row
	*/
	protected function refresh(array $row): void {
		try {
			if ($row['screen'] !== 'list') {
				// A solo card or confirmation opened from the list: do not overwrite it.
				return;
			}
			$viewer = $this->players->find($row['player_id']);
			try {
				$t = $this->tournaments->get($row['tournament_id']);
			} catch (NotFound $e) {
				$this->lists->forget($row['player_id']);
				return;
			}
			if ($viewer === null || !$this->access->canManageTournament($t, $viewer->id)) {
				// Lost the right to manage it: nothing more is shown to this user.
				$this->lists->forget($row['player_id']);
				return;
			}
			$open = in_array($t->status, [TournamentStatus::REGISTRATION, TournamentStatus::CLOSED], true);
			$view = $this->organizer->view($t, $open ? null : $this->closedNote($t->status));
			$signature = $this->organizer->signature($view, $viewer);
			$age = $this->clock->now()->getTimestamp() - $row['updated_at']->getTimestamp();
			$links_old = $open && $age >= self::LINKS_REFRESH_AFTER_SECONDS;
			if ($signature === $row['signature'] && !$links_old) {
				return;
			}
			$keyboard = $open ? $this->organizer->keyboard($view, $viewer, $row['chat_id'], $t->id) : [];
			try {
				$this->api->editMessageText($row['chat_id'], $row['message_id'], $view['text'], ['reply_markup' => ['inline_keyboard' => $keyboard]]);
			} catch (TelegramError $e) {
				if ($e->isMessageGone()) {
					$this->lists->forget($row['player_id']);
					return;
				}
				if (!$e->isNotModified()) {
					$this->logger->exception($e, sprintf('team list %d for player %d', $t->id, $viewer->id));
					return;
				}
			}
			if ($open) {
				$this->lists->touch($row['player_id'], $signature, $this->clock->now());
			} else {
				// The final state is shown; the list is not updated any more.
				$this->lists->forget($row['player_id']);
			}
		} catch (Throwable $e) {
			$this->logger->exception($e, 'team list ' . $row['tournament_id'] . ' for player ' . $row['player_id']);
		}
	}

	protected function closedNote(string $status): string {
		$what = match ($status) {
			TournamentStatus::RUNNING => 'начался',
			TournamentStatus::FINISHED => 'завершён',
			TournamentStatus::CANCELLED => 'отменён',
			default => 'закрыт',
		};
		return '🔒 Турнир ' . $what . ' — список больше не обновляется.';
	}
}
