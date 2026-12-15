-- When each player signed up for a tournament by themselves (solo, or as the captain who created a team).
-- The time belongs to the player in the tournament, not to a team row, so moving between teams,
-- going from solo to a team or back keeps it. Players a captain added to a team have no row (unknown time).
-- The row stays after the player leaves; the next sign-up by the player replaces its time.

CREATE TABLE IF NOT EXISTS tournament_signups (
	tournament_id   INT UNSIGNED NOT NULL,
	player_id       INT UNSIGNED NOT NULL,
	signed_up_at    DATETIME NOT NULL,
	PRIMARY KEY (tournament_id, player_id),
	CONSTRAINT fk_signups_tournament FOREIGN KEY (tournament_id) REFERENCES tournaments(id) ON DELETE CASCADE,
	CONSTRAINT fk_signups_player     FOREIGN KEY (player_id)     REFERENCES players(id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill from real data only: a solo player's sign-up time is solo_players.created_at.
-- Team members get no backfill: who added them and when they first signed up is not recorded.
INSERT INTO tournament_signups (tournament_id, player_id, signed_up_at)
	SELECT s.tournament_id, s.player_id, s.created_at FROM solo_players s
	WHERE NOT EXISTS (
		SELECT 1 FROM tournament_signups x
		WHERE x.tournament_id = s.tournament_id AND x.player_id = s.player_id
	);
