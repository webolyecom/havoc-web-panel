-- A backup uploaded to a remote target can skip the copy on this server (restore downloads it again).
ALTER TABLE backups ADD COLUMN local INTEGER NOT NULL DEFAULT 1;
ALTER TABLE backup_jobs ADD COLUMN keep_local INTEGER NOT NULL DEFAULT 1;

-- Before 0.13.3 no upload ever reached a remote target (the archive was copied into a local "@BASE" folder instead), so
-- no existing backup is on its target, whatever was recorded.
UPDATE backups SET remote = 0;
