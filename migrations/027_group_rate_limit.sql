-- Per-user limit of requests to the bot in groups: one row per handled group request (commands,
-- mentions, replies to the bot). Counted per user across all groups over a sliding window.
-- notified_at on group_rate_notices: when the user was told once that they are over the limit.

CREATE TABLE IF NOT EXISTS group_rate_hits (
	id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
	player_id   INT UNSIGNED NOT NULL,
	created_at  DATETIME NOT NULL,
	KEY idx_group_rate_hits_player (player_id, created_at),
	CONSTRAINT fk_group_rate_hits_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS group_rate_notices (
	player_id    INT UNSIGNED NOT NULL PRIMARY KEY,
	notified_at  DATETIME NOT NULL,
	CONSTRAINT fk_group_rate_notices_player FOREIGN KEY (player_id) REFERENCES players(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
