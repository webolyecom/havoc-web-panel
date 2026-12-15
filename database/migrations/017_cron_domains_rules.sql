-- Cron jobs belong to a site; Nginx rules that came with a transfer wait for an admin's approval.

-- 1 = the job starts in the hosting account's home folder (how jobs without a site always ran), 0 = in the site's document root
ALTER TABLE cron_jobs ADD COLUMN run_in_home INTEGER NOT NULL DEFAULT 0;

-- jobs without a site keep starting where they always did
UPDATE cron_jobs SET run_in_home = 1 WHERE domain_id IS NULL;

-- link them to the site their command names (/home/hvN/domains/<site>/...), the longest matching name wins
UPDATE cron_jobs SET domain_id = (
    SELECT d.id FROM domains d
    WHERE d.user_id = cron_jobs.user_id AND d.type <> 'alias'
      AND (instr(cron_jobs.command || ' ', '/domains/' || d.name || '/') > 0 OR instr(cron_jobs.command || ' ', '/domains/' || d.name || ' ') > 0)
    ORDER BY length(d.name) DESC LIMIT 1)
WHERE domain_id IS NULL;

-- otherwise to the account's only site
UPDATE cron_jobs SET domain_id = (SELECT d.id FROM domains d WHERE d.user_id = cron_jobs.user_id AND d.type <> 'alias')
WHERE domain_id IS NULL AND (SELECT COUNT(*) FROM domains d WHERE d.user_id = cron_jobs.user_id AND d.type <> 'alias') = 1;

ALTER TABLE domains ADD COLUMN nginx_custom_pending TEXT;
ALTER TABLE domains ADD COLUMN nginx_custom_pending_from TEXT;
