-- Player levels may sit on a half point (3.5 = «Тяжёлый БТР»), so points are stored with one decimal.
-- Existing whole levels and caps keep their values (4 becomes 4.0). The CHECK 1..6 stays valid.
-- reference_team lists the levels of a whole team (up to 12 players, «3.5» is 3 chars): widen it.

ALTER TABLE balance_ratings MODIFY level DECIMAL(3,1) UNSIGNED NOT NULL;
ALTER TABLE tournaments MODIFY max_points DECIMAL(5,1) UNSIGNED NULL;
ALTER TABLE tournaments MODIFY reference_team VARCHAR(64) NULL;
