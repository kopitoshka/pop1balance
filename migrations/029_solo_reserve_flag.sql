-- The organizer can mark a solo player «Запасной»: such a player is запас whatever the limit.
-- The mark lives with the solo sign-up and goes away with it.

ALTER TABLE solo_players ADD COLUMN is_reserve TINYINT(1) NOT NULL DEFAULT 0;
