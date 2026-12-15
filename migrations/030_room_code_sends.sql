-- «🔑 Отправить код»: the organizer sends the room code to everyone in the tournament.
-- room_code_sends is the log of every send (who, when, which code, counts); room_code_deliveries is
-- the queue of one send, one row per recipient. A send is processed in batches after the Mini App
-- answered, and by bin/cron.php when something is left.

CREATE TABLE room_code_sends (
	id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
	tournament_id   INT UNSIGNED NOT NULL,
	actor_player_id INT UNSIGNED NOT NULL,
	code            VARCHAR(6) NOT NULL,
	is_repeat       TINYINT(1) NOT NULL DEFAULT 0,
	status          VARCHAR(8) NOT NULL DEFAULT 'queued',
	total           INT UNSIGNED NOT NULL DEFAULT 0,
	delivered       INT UNSIGNED NOT NULL DEFAULT 0,
	failed          INT UNSIGNED NOT NULL DEFAULT 0,
	created_at      DATETIME NOT NULL,
	finished_at     DATETIME NULL,
	KEY idx_room_sends_tournament (tournament_id),
	KEY idx_room_sends_status (status),
	CONSTRAINT fk_room_sends_tournament FOREIGN KEY (tournament_id)   REFERENCES tournaments(id) ON DELETE CASCADE,
	CONSTRAINT fk_room_sends_actor      FOREIGN KEY (actor_player_id) REFERENCES players(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE room_code_deliveries (
	send_id         INT UNSIGNED NOT NULL,
	player_id       INT UNSIGNED NOT NULL,
	is_reserve      TINYINT(1) NOT NULL DEFAULT 0,
	status          VARCHAR(8) NOT NULL DEFAULT 'pending',
	reason          VARCHAR(120) NULL,
	claimed_at      DATETIME NULL,
	sent_at         DATETIME NULL,
	PRIMARY KEY (send_id, player_id),
	CONSTRAINT fk_room_deliveries_send   FOREIGN KEY (send_id)   REFERENCES room_code_sends(id) ON DELETE CASCADE,
	CONSTRAINT fk_room_deliveries_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
