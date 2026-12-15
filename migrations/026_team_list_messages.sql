-- The last «👥 Команды» list the bot sent to each user in private: only that message is kept
-- up to date (edited) when the teams of its tournament change. One row per user; a new list replaces it.
-- signature is a hash of the text and the buttons last shown, to skip edits that would change nothing.

CREATE TABLE IF NOT EXISTS team_list_messages (
	player_id       INT UNSIGNED NOT NULL PRIMARY KEY,
	tournament_id   INT UNSIGNED NOT NULL,
	chat_id         BIGINT NOT NULL,
	message_id      BIGINT NOT NULL,
	signature       CHAR(40) NOT NULL,
	updated_at      DATETIME NOT NULL,
	KEY idx_team_list_message (chat_id, message_id),
	KEY idx_team_list_tournament (tournament_id),
	CONSTRAINT fk_team_list_player     FOREIGN KEY (player_id)     REFERENCES players(id)     ON DELETE CASCADE,
	CONSTRAINT fk_team_list_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
