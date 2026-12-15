<?php

declare(strict_types=1);

namespace P1Bot\App;

use DateInterval;
use P1Bot\Domain\AccessPolicy;
use P1Bot\Domain\Exception\DomainError;
use P1Bot\Domain\Model\Player;
use P1Bot\Domain\Model\Tournament;
use P1Bot\Domain\MoscowTime;
use P1Bot\Domain\TournamentService;
use P1Bot\Repository\PlayerRepository;
use P1Bot\Repository\WebAppContextRepository;
use P1Bot\Support\Clock;
use P1Bot\Telegram\WebAppInitData;
use P1Bot\View\WebAppUrl;

/**
	Room code Mini App (public/webapp/room.html), opened by the «🔑 Отправить код» button of the
	tournament card and of the «👥 Команды» list, for whoever manages the tournament.

	One field, «Код комнаты» (6 characters A–Z, 0–9; any case is accepted and sent in upper case),
	and the buttons «Отправить» and «Отмена». Same initData check and context token as the team and
	solo forms (action room_form, TTL 6 h). The permission and the sending window are checked again
	on every request. The code can be sent again, as many times as needed.
*/
class RoomCodeForm {
	public const ACTION = 'room_form';
	public const TTL_SECONDS = 21600;

	public const EXPIRED_TEXT = 'Окно устарело. Закрой его и открой заново кнопкой «🔑 Отправить код».';
	public const UNAVAILABLE_TEXT = 'Отправка кода сейчас недоступна. Попробуй чуть позже.';
	public const FORBIDDEN_TEXT = 'Код комнаты отправляет только организатор или главный админ.';

	public function __construct(
		protected WebAppContextRepository $contexts,
		protected PlayerRepository $players,
		protected TournamentService $tournaments,
		protected AccessPolicy $access,
		protected RoomCode $room_code,
		protected Clock $clock,
		protected string $bot_token,
		protected string $webhook_url,
	) {
	}

	public function isAvailable(): bool {
		return WebAppUrl::page($this->webhook_url, WebAppUrl::ROOM_FORM) !== null;
	}

	/**
		web_app button that opens the popup, or null when the Mini App is not available (private chats only).

		@return array<string, mixed>|null
	*/
	public function button(Player $actor, int $chat_id, int $tournament_id, string $text = RoomCode::BUTTON): ?array {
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
			['tournament_id' => $tournament_id],
			$now->add(new DateInterval('PT' . self::TTL_SECONDS . 'S')),
			$now,
		);
		$url = WebAppUrl::roomForm($this->webhook_url, $token);
		return $url === null ? null : ['text' => $text, 'web_app' => ['url' => $url]];
	}

	/**
		@return array<string, mixed>
	*/
	public function bootstrap(string $init_data, string $token): array {
		[, $t] = $this->authorize($init_data, $token);
		return [
			'ok' => true,
			'action' => self::ACTION,
			'tournament' => [
				'id' => $t->id,
				'title' => $t->title,
				'starts_at' => MoscowTime::format($t->starts_at, 'H:i'),
			],
			'recipients' => count($this->room_code->recipients($t)),
			'repeat' => $this->room_code->sentBefore($t),
		];
	}

	/**
		«Отправить»: validates the code, queues it for everyone in the tournament and answers at once;
		the messages go out after the answer (see webapp_api.php) and by cron.

		@return array<string, mixed>
	*/
	public function send(string $init_data, string $token, string $code): array {
		[$actor, $t] = $this->authorize($init_data, $token);
		$normalized = RoomCode::normalize($code);
		if ($normalized === null) {
			throw new WebAppFormError(RoomCode::INVALID_TEXT, 'code');
		}
		$queued = $this->room_code->send($actor, $t, $normalized);
		return ['ok' => true, 'close' => true, 'total' => $queued['total'], 'repeat' => $queued['repeat']];
	}

	/**
		@return array{0: Player, 1: Tournament}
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
			throw new WebAppFormError('Это окно открыто для другого человека.', '', WebAppFormError::FORBIDDEN);
		}
		try {
			$t = $this->tournaments->get((int) ($ctx['payload']['tournament_id'] ?? 0));
		} catch (DomainError $e) {
			throw new WebAppFormError('Этого турнира уже нет.', '', WebAppFormError::EXPIRED);
		}
		if (!$this->access->canManageTournament($t, $actor->id)) {
			throw new WebAppFormError(self::FORBIDDEN_TEXT, '', WebAppFormError::FORBIDDEN);
		}
		$error = $this->room_code->windowError($t);
		if ($error !== null) {
			throw new WebAppFormError($error, '', WebAppFormError::EXPIRED);
		}
		return [$actor, $t];
	}
}
