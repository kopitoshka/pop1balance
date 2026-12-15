-- Auto-delete of bot replies in groups: only replies explicitly queued here (allow-list) are
-- deleted, GROUP_AUTO_DELETE_SECONDS after they were sent. bin/cron.php deletes due rows and
-- drops rows older than 48 hours (Telegram cannot delete older messages).

CREATE TABLE group_message_deletions (
	id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
	chat_id     BIGINT NOT NULL,
	message_id  BIGINT NOT NULL,
	delete_after DATETIME NOT NULL,
	attempts    INT UNSIGNED NOT NULL DEFAULT 0,
	created_at  DATETIME NOT NULL,
	UNIQUE KEY uq_group_deletions_message (chat_id, message_id),
	KEY idx_group_deletions_due (delete_after),
	KEY idx_group_deletions_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
