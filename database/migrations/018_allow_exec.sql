-- Per-site exception, admins only: allow PHP to start programs (exec, shell_exec, system, passthru, proc_open, popen),
-- e.g. ffmpeg. Off by default; the functions stay disabled for every other site.
ALTER TABLE domains ADD COLUMN allow_exec INTEGER NOT NULL DEFAULT 0;
