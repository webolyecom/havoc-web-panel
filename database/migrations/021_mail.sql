-- E-mail add-on: which sites receive mail, their mailboxes and forwarders. Passwords are bcrypt hashes (Dovecot
-- BLF-CRYPT); the plain password is never stored.
ALTER TABLE domains ADD COLUMN mail_enabled INTEGER NOT NULL DEFAULT 0;
ALTER TABLE packages ADD COLUMN max_mailboxes INTEGER NOT NULL DEFAULT 10;
CREATE TABLE IF NOT EXISTS mailboxes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  domain_id INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  local_part TEXT NOT NULL,
  password_hash TEXT NOT NULL,
  quota_mb INTEGER NOT NULL DEFAULT 1024,
  enabled INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (domain_id, local_part)
);
CREATE TABLE IF NOT EXISTS mail_forwarders (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  domain_id INTEGER NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  local_part TEXT NOT NULL,
  destinations TEXT NOT NULL,
  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (domain_id, local_part)
);
