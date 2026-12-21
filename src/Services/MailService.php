<?php
declare(strict_types=1);

namespace Havoc\Services;

use Havoc\Core\{Audit, Ctl, DB};

/**
 * E-mail add-on, panel side: which sites receive mail, their mailboxes and forwarders. Everything is kept here and
 * sent to the root helper (mail.sync), which writes the files Postfix and Dovecot read.
 */
final class MailService
{
    public const MIN_PASSWORD = 10;
    private const LOCAL = '/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/D';
    private const RESERVED = ['postmaster', 'abuse', 'mailer-daemon'];

    public static function installed(): bool
    {
        return is_file('/etc/havoc/mail/.configured');
    }

    /** Host name of the mail server: the panel address. */
    public static function host(): string
    {
        return trim((string)@file_get_contents('/etc/havoc/panel-host'));
    }

    public static function sync(): void
    {
        if (!self::installed()) {
            return;
        }
        $domains = DB::all("SELECT id, name FROM domains WHERE mail_enabled = 1 AND type <> 'alias' ORDER BY name");
        $names = array_column($domains, 'name', 'id');
        $mailboxes = $aliases = [];
        if ($names) {
            $in = implode(',', array_map('intval', array_keys($names)));
            foreach (DB::all("SELECT * FROM mailboxes WHERE domain_id IN ($in) ORDER BY id") as $m) {
                $mailboxes[] = ['address' => $m['local_part'] . '@' . $names[$m['domain_id']], 'hash' => $m['password_hash'],
                    'quota_mb' => (int)$m['quota_mb'], 'enabled' => (int)$m['enabled']];
            }
            foreach (DB::all("SELECT * FROM mail_forwarders WHERE domain_id IN ($in) ORDER BY id") as $f) {
                $aliases[] = ['address' => $f['local_part'] . '@' . $names[$f['domain_id']], 'to' => self::targets((string)$f['destinations'])];
            }
        }
        Ctl::call('mail.sync', ['domains' => array_values($names), 'mailboxes' => $mailboxes, 'aliases' => $aliases], 60);
    }

    /** @return string[] */
    public static function targets(string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', strtolower($list)))));
    }

    private static function local(string $l): string
    {
        $l = strtolower(trim($l));
        if (!preg_match(self::LOCAL, $l) || str_contains($l, '..')) {
            throw new \InvalidArgumentException(t('mail.e_local'));
        }
        return $l;
    }

    // ---- sites ------------------------------------------------------------------------------------------------------

    /**
     * Turns mail on for a site: DKIM key, DNS records (when the panel hosts its DNS), delivery.
     * Returns the reason the DNS records could not be added (mail is on regardless), or null.
     */
    public static function enable(array $actor, array $d): ?string
    {
        if (!self::installed()) {
            throw new \RuntimeException(t('mail.not_installed'));
        }
        if ($d['type'] === 'alias') {
            throw new \InvalidArgumentException(t('mail.e_alias'));
        }
        DB::update('domains', (int)$d['id'], ['mail_enabled' => 1]);
        try {
            Ctl::call('mail.dkim', ['domain' => $d['name']], 60);
            self::sync();
        } catch (\Throwable $e) {
            DB::update('domains', (int)$d['id'], ['mail_enabled' => 0]);
            throw $e;
        }
        $dnsError = null;
        if ((int)($d['dns_enabled'] ?? 0)) {
            try {
                self::addDnsRecords($d);
            } catch (\Throwable $e) {
                $dnsError = $e->getMessage();
            }
        }
        Audit::log('mail.enable', $d['name'], [], $actor);
        return $dnsError;
    }

    public static function disable(array $actor, array $d): void
    {
        DB::update('domains', (int)$d['id'], ['mail_enabled' => 0]);
        self::sync();
        Audit::log('mail.disable', $d['name'], [], $actor);
    }

    /**
     * The DNS records mail for $d needs: [type, name (relative), value, prio, purpose].
     * MX points to the panel address; SPF allows this server; DKIM is the site's public key; DMARC starts at p=none.
     */
    public static function records(array $d): array
    {
        $host = self::host();
        $dkim = Ctl::call('mail.dkim', ['domain' => $d['name']], 60);
        return [
            ['type' => 'MX', 'name' => '@', 'value' => $host, 'prio' => 10, 'what' => 'mx'],
            ['type' => 'TXT', 'name' => '@', 'value' => 'v=spf1 mx a:' . $host . ' ~all', 'prio' => null, 'what' => 'spf'],
            ['type' => 'TXT', 'name' => $dkim['name'], 'value' => $dkim['value'], 'prio' => null, 'what' => 'dkim'],
            ['type' => 'TXT', 'name' => '_dmarc', 'value' => 'v=DMARC1; p=none; adkim=r; aspf=r', 'prio' => null, 'what' => 'dmarc'],
        ];
    }

    /** What public DNS currently answers for each needed record (ok = found as needed). */
    public static function checkRecords(array $d, array $records): array
    {
        $out = [];
        foreach ($records as $i => $r) {
            $fq = $r['name'] === '@' ? $d['name'] : $r['name'] . '.' . $d['name'];
            $ok = false;
            if ($r['type'] === 'MX') {
                foreach (@dns_get_record($fq, DNS_MX) ?: [] as $x) {
                    $ok = $ok || strtolower(rtrim((string)$x['target'], '.')) === strtolower($r['value']);
                }
            } else {
                foreach (@dns_get_record($fq, DNS_TXT) ?: [] as $x) {
                    $txt = (string)($x['txt'] ?? implode('', (array)($x['entries'] ?? [])));
                    $ok = $ok || match ($r['what']) {
                        'spf'   => self::spfAllows($txt),
                        'dmarc' => str_starts_with($txt, 'v=DMARC1'),
                        default => str_replace(' ', '', $txt) === str_replace(' ', '', $r['value']),
                    };
                }
            }
            $out[$i] = $ok;
        }
        return $out;
    }

    /** Whether an SPF record lets this server send: it names "mx" or the mail host. */
    public static function spfAllows(string $spf): bool
    {
        $spf = strtolower(trim($spf, " \""));
        if (!str_starts_with($spf, 'v=spf1')) {
            return false;
        }
        $host = strtolower(self::host());
        return (bool)preg_match('/(^|\s)[+]?mx(\s|$)/', $spf) || ($host !== '' && str_contains($spf, 'a:' . $host));
    }

    /**
     * Adds the missing mail records to a zone the panel hosts. An existing MX or DMARC record is left alone; an existing
     * SPF record that does not cover this server gets "mx a:<host>" added (its other senders stay).
     */
    public static function addDnsRecords(array $d): int
    {
        $have = DB::all('SELECT type, name, content FROM dns_records WHERE domain_id = ?', [$d['id']]);
        $has = static function (string $type, string $name, callable $match) use ($have): bool {
            foreach ($have as $h) {
                if (strtoupper($h['type']) === $type && in_array(strtolower($h['name']), [$name, $name === '@' ? '' : $name], true) && $match((string)$h['content'])) {
                    return true;
                }
            }
            return false;
        };
        $added = $changed = [];
        foreach (self::records($d) as $r) {
            if ($r['what'] === 'spf') {
                $spf = DB::one("SELECT id, content FROM dns_records WHERE domain_id = ? AND type = 'TXT' AND name IN ('@', '') AND content LIKE '%v=spf1%'", [$d['id']]);
                if ($spf && !self::spfAllows((string)$spf['content'])) {
                    $old = trim((string)$spf['content'], " \"");
                    DB::update('dns_records', (int)$spf['id'], ['content' => preg_replace('/^v=spf1/i', 'v=spf1 mx a:' . self::host(), $old)]);
                    $changed[(int)$spf['id']] = $old;
                    continue;
                }
            }
            $exists = match ($r['what']) {
                'mx'    => $has('MX', '@', static fn() => true),
                'spf'   => $has('TXT', '@', static fn($c) => str_starts_with(trim($c, '"'), 'v=spf1')),
                'dmarc' => $has('TXT', '_dmarc', static fn($c) => str_starts_with(trim($c, '"'), 'v=DMARC1')),
                default => $has('TXT', $r['name'], static fn($c) => str_contains($c, 'v=DKIM1')),
            };
            if (!$exists) {
                $added[] = DB::insert('dns_records', ['domain_id' => $d['id'], 'type' => $r['type'], 'name' => $r['name'],
                    'content' => $r['type'] === 'MX' ? rtrim($r['value'], '.') . '.' : $r['value'], 'ttl' => 3600, 'prio' => $r['prio']]);
            }
        }
        if ($added || $changed) {
            try {
                DnsService::sync($d);
            } catch (\Throwable $e) {
                if ($added) {
                    DB::q('DELETE FROM dns_records WHERE id IN (' . implode(',', array_map('intval', $added)) . ')');
                }
                foreach ($changed as $rid => $old) {
                    DB::update('dns_records', $rid, ['content' => $old]);
                }
                throw $e;
            }
        }
        return count($added) + count($changed);
    }

    // ---- mailboxes ---------------------------------------------------------------------------------------------------

    public static function mailboxes(int $domainId): array
    {
        return DB::all('SELECT id, local_part, quota_mb, enabled, created_at FROM mailboxes WHERE domain_id = ? ORDER BY local_part', [$domainId]);
    }

    public static function forwarders(int $domainId): array
    {
        return DB::all('SELECT id, local_part, destinations, created_at FROM mail_forwarders WHERE domain_id = ? ORDER BY local_part', [$domainId]);
    }

    private static function password(string $p): string
    {
        if (mb_strlen($p) < self::MIN_PASSWORD || mb_strlen($p) > 200) {
            throw new \InvalidArgumentException(t('mail.e_password', ['n' => self::MIN_PASSWORD]));
        }
        return password_hash($p, PASSWORD_BCRYPT, ['cost' => 11]);
    }

    private static function quota(int $mb): int
    {
        if ($mb < 0 || $mb > 1048576) {
            throw new \InvalidArgumentException(t('mail.e_quota'));
        }
        return $mb;
    }

    public static function addMailbox(array $actor, array $d, string $local, string $password, int $quotaMb): void
    {
        $local = self::local($local);
        if (in_array($local, self::RESERVED, true) && ($actor['role'] ?? '') !== 'admin') {
            throw new \InvalidArgumentException(t('mail.e_reserved'));
        }
        if (DB::one('SELECT id FROM mailboxes WHERE domain_id = ? AND local_part = ?', [$d['id'], $local])
            || DB::one('SELECT id FROM mail_forwarders WHERE domain_id = ? AND local_part = ?', [$d['id'], $local])) {
            throw new \InvalidArgumentException(t('mail.e_exists'));
        }
        $owner = DB::one('SELECT package_id FROM users WHERE id = ?', [$d['user_id']]);
        if ($owner && $owner['package_id']) {
            $max = (int)DB::q('SELECT max_mailboxes FROM packages WHERE id = ?', [$owner['package_id']])->fetchColumn();
            $used = (int)DB::q('SELECT COUNT(*) FROM mailboxes m JOIN domains d ON d.id = m.domain_id WHERE d.user_id = ?', [$d['user_id']])->fetchColumn();
            if ($used >= $max) {
                throw new \RuntimeException(t('mail.e_limit', ['n' => $max]));
            }
        }
        $id = DB::insert('mailboxes', ['domain_id' => $d['id'], 'local_part' => $local, 'password_hash' => self::password($password),
            'quota_mb' => self::quota($quotaMb), 'enabled' => 1]);
        try {
            self::sync();
        } catch (\Throwable $e) {
            DB::q('DELETE FROM mailboxes WHERE id = ?', [$id]);
            throw $e;
        }
        Audit::log('mail.mailbox_add', "$local@{$d['name']}", ['quota_mb' => $quotaMb], $actor);
    }

    /** Changes quota, on/off and (when given) the password. */
    public static function updateMailbox(array $actor, array $d, int $id, ?string $password, int $quotaMb, bool $enabled): void
    {
        $m = DB::one('SELECT * FROM mailboxes WHERE id = ? AND domain_id = ?', [$id, $d['id']]);
        if (!$m) {
            throw new \RuntimeException(t('mail.e_not_found'));
        }
        $fields = ['quota_mb' => self::quota($quotaMb), 'enabled' => (int)$enabled];
        if ($password !== null && $password !== '') {
            $fields['password_hash'] = self::password($password);
        }
        DB::update('mailboxes', $id, $fields);
        self::sync();
        Audit::log('mail.mailbox_update', "{$m['local_part']}@{$d['name']}", ['quota_mb' => $quotaMb, 'enabled' => $enabled, 'password' => isset($fields['password_hash'])], $actor);
    }

    /** Deletes the mailbox and the mail stored in it. */
    public static function deleteMailbox(array $actor, array $d, int $id): void
    {
        $m = DB::one('SELECT * FROM mailboxes WHERE id = ? AND domain_id = ?', [$id, $d['id']]);
        if (!$m) {
            return;
        }
        DB::q('DELETE FROM mailboxes WHERE id = ?', [$id]);
        self::sync();
        $addr = "{$m['local_part']}@{$d['name']}";
        try {
            Ctl::call('mail.purge_mailbox', ['address' => $addr], 300);
        } catch (\Throwable $e) {
            error_log('mailbox purge: ' . $e->getMessage());
        }
        Audit::log('mail.mailbox_delete', $addr, [], $actor);
    }

    // ---- forwarders --------------------------------------------------------------------------------------------------

    public static function addForwarder(array $actor, array $d, string $local, string $to): void
    {
        $local = self::local($local);
        $targets = self::targets($to);
        if (!$targets || count($targets) > 20) {
            throw new \InvalidArgumentException(t('mail.e_targets'));
        }
        foreach ($targets as $t) {
            if (!filter_var($t, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException(t('mail.e_target', ['a' => $t]));
            }
        }
        if (DB::one('SELECT id FROM mail_forwarders WHERE domain_id = ? AND local_part = ?', [$d['id'], $local])) {
            throw new \InvalidArgumentException(t('mail.e_exists'));
        }
        $id = DB::insert('mail_forwarders', ['domain_id' => $d['id'], 'local_part' => $local, 'destinations' => implode(', ', $targets)]);
        try {
            self::sync();
        } catch (\Throwable $e) {
            DB::q('DELETE FROM mail_forwarders WHERE id = ?', [$id]);
            throw $e;
        }
        Audit::log('mail.forwarder_add', "$local@{$d['name']}", ['to' => $targets], $actor);
    }

    public static function deleteForwarder(array $actor, array $d, int $id): void
    {
        $f = DB::one('SELECT * FROM mail_forwarders WHERE id = ? AND domain_id = ?', [$id, $d['id']]);
        if (!$f) {
            return;
        }
        DB::q('DELETE FROM mail_forwarders WHERE id = ?', [$id]);
        self::sync();
        Audit::log('mail.forwarder_delete', "{$f['local_part']}@{$d['name']}", [], $actor);
    }

    /** Storage used per address, in bytes. */
    public static function usage(): array
    {
        try {
            return Ctl::call('mail.usage', [], 60)['usage'] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }
}
