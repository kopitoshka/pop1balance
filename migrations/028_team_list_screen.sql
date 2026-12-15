-- Which screen the tracked «👥 Команды» message shows now: 'list', or a solo player card /
-- removal confirmation opened from it. While it is not 'list', auto-update leaves the message
-- alone; going back to the list makes it 'list' again.

ALTER TABLE team_list_messages ADD COLUMN screen VARCHAR(16) NOT NULL DEFAULT 'list';
