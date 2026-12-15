<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateInterval;
use DateTimeImmutable;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Exception\DomainError;
use P1Bot\Domain\Exception\NotFound;
use P1Bot\Domain\Exception\PermissionDenied;
use P1Bot\Domain\Levels;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\TeamService;
use P1Bot\Domain\TournamentService;
use P1Bot\Domain\TournamentStatus;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\SoloPlayerRepository;
use P1Bot\Repository\WebAppContextRepository;
use P1Bot\Support\Clock;
use P1Bot\Support\Logger;
use P1Bot\Telegram\TelegramApi;
use P1Bot\Telegram\WebAppInitData;
use P1Bot\View\DeepLink;
use P1Bot\View\Html;
use P1Bot\View\Messages;
use P1Bot\View\WebAppUrl;

/**
	Solo player Mini App (public/webapp/solo.html), opened by a solo button of the organizer list
	«👥 Команды», the same way a team button opens the team form.

	Shows the player (nick, level, sign-up time, main or запас, tournament) with a checkbox
	«Запасной» (saved at once: the organizer marks the player as запас whatever the limit),
	and «❌ Удалить из турнира»; the confirm step has
	a checkbox «Сообщить игроку об удалении» (unchecked each time it opens, not shown for a player without a linked
	Telegram account). Removal uses the same service, permission and
	lineup rules as the inline osoloyes flow; the player gets a DM only when the checkbox is on
	and they are linked.

	A context token keeps the tournament and the solo player and belongs to the manager who got the button.
*/
class SoloForm {
	public const ACTION = 'solo_form';
	public const TTL_SECONDS = 21600;

	public const EXPIRED_TEXT = 'Карточка устарела. Закрой её и открой заново из списка «👥 Команды».';
	public const UNAVAILABLE_TEXT = 'Карточка соло игрока сейчас недоступна. Попробуй чуть позже.';
	public const STALE_TEXT = 'Этот игрок уже не записан соло на турнир.';
	public const FORBIDDEN_TEXT = 'Соло игроков турнира правит только организатор или главный админ.';

	public function __construct(
		protected WebAppContextRepository $contexts,
		protected PlayerRepository $players,
		protected SoloPlayerRepository $solos,
		protected TeamService $teams,
		protected TournamentService $tournaments,
		protected AccessPolicy $access,
		protected Announcer $announcer,
		protected TelegramApi $api,
		protected Clock $clock,
		protected string $bot_token,
		protected string $webhook_url,
		protected string $bot_username,
		protected ?Logger $logger = null,
	) {
	}

	public function isAvailable(): bool {
		return WebAppUrl::page($this->webhook_url, WebAppUrl::SOLO_FORM) !== null;
	}

	/**
		web_app button that opens the solo player popup, or null when the Mini App is not available
		(the caller then falls back to the inline solo card).

		@return array<string, mixed>|null
	*/
	public function button(Player $actor, int $chat_id, int $tournament_id, int $player_id, string $text): ?array {
		if (!$this->isAvailable() || $actor->tg_user_id === null || $chat_id < 0) {
			return null;
		}
		$now = $this->clock->now();
		$this->contexts->purgeExpired($now);
		$token = bin2hex(random_bytes(16));
		$this->contexts->create(
			$token,
			$actor->id,
			$chat_id,
			self::ACTION,
			['tournament_id' => $tournament_id, 'player_id' => $player_id],
			$now->add(new DateInterval('PT' . self::TTL_SECONDS . 'S')),
			$now,
		);
		$url = WebAppUrl::soloForm($this->webhook_url, $token);
		return $url === null ? null : ['text' => $text, 'web_app' => ['url' => $url]];
	}

	/**
		@return array<string, mixed>
	*/
	public function bootstrap(string $init_data, string $token): array {
		[$actor, , $t, $player_id] = $this->authorize($init_data, $token);
		$solo = $this->solos->find($t->id, $player_id);
		if ($solo === null) {
			throw new WebAppFormError(self::STALE_TEXT, '', WebAppFormError::EXPIRED);
		}
		$player = $this->players->find($player_id);
		$level = $this->teams->liveLevel($player_id);
		$name = $player !== null ? $player->name() : '#' . $player_id;
		$username = $player !== null && $player->username !== null && $player->username !== ''
			? '@' . $player->username
			: null;
		return [
			'ok' => true,
			'action' => self::ACTION,
			'player' => [
				'id' => $player_id,
				'name' => $name,
				'username' => $username !== null && $username !== $name ? $username : null,
				'level' => Levels::format($level),
				'level_name' => Levels::name($level),
				'signed_up' => $solo->created_at !== null
					? DateTimeImmutable::createFromInterface($solo->created_at)->setTimezone(MoscowTime::zone())->format('d.m H:i') . ' МСК'
					: null,
				'linked' => $player !== null && $player->tg_user_id !== null,
			] + $this->placement($t, $player_id),
			'tournament' => [
				'id' => $t->id,
				'title' => $t->title,
			],
		];
	}

	/**
		«Запасной» checkbox: saved at once. Same permission and lineup rules as the removal. Returns
		the new status line, because the mark can move other players between the main lineup and запас.

		@return array<string, mixed>
	*/
	public function setReserve(string $init_data, string $token, bool $reserve): array {
		[$actor, , $t, $player_id] = $this->authorize($init_data, $token);
		try {
			$this->teams->setSoloReserveByOrganizer($actor->id, $t->id, $player_id, $reserve);
		} catch (NotFound $e) {
			throw new WebAppFormError(self::STALE_TEXT, '', WebAppFormError::EXPIRED);
		} catch (PermissionDenied $e) {
			throw new WebAppFormError($e->getMessage(), '', WebAppFormError::FORBIDDEN);
		} catch (DomainError $e) {
			throw new WebAppFormError($e->getMessage());
		}
		$this->logger?->info(sprintf(
			'organizer %d %s solo player %d reserve mark in tournament %d (Mini App)',
			$actor->id,
			$reserve ? 'set' : 'cleared',
			$player_id,
			$t->id,
		));
		$this->announcer->refresh($t->id);
		return ['ok' => true] + $this->placement($t, $player_id);
	}

	/**
		Where the player is now: «в основе», «запас» or «запас (отмечен вручную)».

		@return array{status: string, reserve_manual: bool}
	*/
	protected function placement(Tournament $t, int $player_id): array {
		$lineup = $this->tournaments->lineup($t->id);
		$manual = $lineup->isManualReserve($player_id);
		$reserve = $lineup->placementOf($player_id) === 'reserve';
		return [
			'status' => $manual ? 'запас (отмечен вручную)' : ($reserve ? 'запас' : 'в основе'),
			'reserve_manual' => $manual,
		];
	}

	/**
		«Да, удалить» in the popup: removes the solo player and tells them by DM only when asked
		and they are linked.

		@return array<string, mixed>
	*/
	public function remove(string $init_data, string $token, bool $notify): array {
		[$actor, , $t, $player_id] = $this->authorize($init_data, $token);
		$player = $this->players->find($player_id);
		$linked = $player !== null && $player->tg_user_id !== null;
		try {
			$this->teams->removeSoloByOrganizer($actor->id, $t->id, $player_id);
		} catch (NotFound $e) {
			throw new WebAppFormError(self::STALE_TEXT, '', WebAppFormError::EXPIRED);
		} catch (PermissionDenied $e) {
			throw new WebAppFormError($e->getMessage(), '', WebAppFormError::FORBIDDEN);
		} catch (DomainError $e) {
			throw new WebAppFormError($e->getMessage());
		}
		$this->logger?->info(sprintf(
			'organizer %d removed solo player %d from tournament %d (Mini App)',
			$actor->id,
			$player_id,
			$t->id,
		));
		if ($notify && $linked) {
			$this->dmRemovedSolo($t, $player_id);
		}
		$this->contexts->delete($token);
		$this->announcer->refresh($t->id);
		return ['ok' => true, 'close' => true];
	}

	/**
		@return array{0: Player, 1: array<string, mixed>, 2: Tournament, 3: int}
	*/
	protected function authorize(string $init_data, string $token): array {
		$now = $this->clock->now();
		$this->contexts->purgeExpired($now);
		try {
			$parsed = WebAppInitData::parse($init_data, $this->bot_token, $now->getTimestamp());
		} catch (DomainError $e) {
			throw new WebAppFormError(self::EXPIRED_TEXT, '', WebAppFormError::EXPIRED);
		}
		$token = trim($token);
		if (preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) {
			throw new WebAppFormError(self::EXPIRED_TEXT, '', WebAppFormError::EXPIRED);
		}
		$ctx = $this->contexts->find($token, $now);
		if ($ctx === null || $ctx['action'] !== self::ACTION) {
			throw new WebAppFormError(self::EXPIRED_TEXT, '', WebAppFormError::EXPIRED);
		}
		$actor = $this->players->find($ctx['actor_player_id']);
		if ($actor === null || $actor->tg_user_id === null || $actor->tg_user_id !== $parsed['user_id']) {
			throw new WebAppFormError('Эта карточка открыта для другого человека.', '', WebAppFormError::FORBIDDEN);
		}
		try {
			$t = $this->tournaments->get((int) ($ctx['payload']['tournament_id'] ?? 0));
		} catch (DomainError $e) {
			throw new WebAppFormError('Этого турнира уже нет.', '', WebAppFormError::EXPIRED);
		}
		if (!$this->access->canManageTournament($t, $actor->id)) {
			throw new WebAppFormError(self::FORBIDDEN_TEXT, '', WebAppFormError::FORBIDDEN);
		}
		if (!in_array($t->status, [TournamentStatus::REGISTRATION, TournamentStatus::CLOSED], true)) {
			throw new WebAppFormError(sprintf(
				'Турнир «%s» %s, заявки уже не меняются.',
				$t->title,
				TournamentStatus::label($t->status),
			), '', WebAppFormError::EXPIRED);
		}
		return [$actor, $ctx, $t, (int) ($ctx['payload']['player_id'] ?? 0)];
	}

	/**
		«Организатор убрал тебя из турнира …» to the removed player, only if they can get DMs.
		Never throws.
	*/
	protected function dmRemovedSolo(Tournament $t, int $player_id): void {
		try {
			$player = $this->players->find($player_id);
			if ($player === null || $player->tg_user_id === null || !$this->players->dmOk($player_id)) {
				return;
			}
			$this->api->sendMessage(
				$player->tg_user_id,
				'Организатор убрал тебя из турнира «' . Html::e($t->title) . '».',
				null,
				DeepLink::button(Messages::GROUP_REDIRECT_BUTTON, DeepLink::tournament($this->bot_username, $t->id)),
			);
		} catch (\Throwable $e) {
			$this->logger?->exception($e, sprintf('solo removed DM to player %d (tournament %d)', $player_id, $t->id));
		}
	}
}
