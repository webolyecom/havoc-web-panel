<?php
declare(strict_types=1);

namespace Havoc\Ctl;

/**
 * E-mail add-on: Postfix (SMTP), Dovecot (IMAP/POP3, LMTP delivery, quota, Sieve), Rspamd (spam filter, DKIM signing)
 * and Roundcube webmail (see Webmail).
 *
 * The panel keeps domains, mailboxes and forwarders in its database and sends them here (mail.sync); this class writes
 * them as plain files that Postfix and Dovecot read. Neither service ever sees the panel database.
 *   /etc/havoc-mail/domains    Postfix: domains this server receives mail for
 *   /etc/havoc-mail/mailboxes  Postfix: existing mailboxes (anything else is rejected at SMTP time)
 *   /etc/havoc-mail/aliases    Postfix: forwarders
 *   /etc/havoc-mail/senders    Postfix: which login may send as which address
 *   /etc/havoc-mail/users      Dovecot: passwd-file with bcrypt hashes and per-mailbox quota
 * Mail is stored as Maildir under /var/mail/vhosts/<domain>/<user>/Maildir, owned by the system user "vmail".
 * The server's host name for mail is the panel address (its Let's Encrypt certificate secures SMTP and IMAP).
 */
final class Mail
{
    // Outside /etc/havoc (root:havoc 0750): Postfix and Dovecot read these files as their own users.
    public const DIR = '/etc/havoc-mail';
    private const OLD_DIR = '/etc/havoc/mail';   // up to 0.15.1, unreadable for Dovecot's auth process
    public const VHOSTS = '/var/mail/vhosts';
    public const CERT_DIR = '/etc/letsencrypt/live/havoc-panel';
    public const SELECTOR = 'havoc';
    public const DKIM_DIR = '/var/lib/rspamd/dkim';
    public const SERVICES = ['postfix', 'dovecot', 'rspamd'];
    public const PORTS = [25, 465, 587, 993, 995];
    public const MARK = '/etc/havoc-mail/.configured';
    private const HOOK = '/etc/letsencrypt/renewal-hooks/deploy/havoc-mail';
    private const DOMAIN = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D';
    private const LOCAL = '/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/D';

    public static function installed(): bool
    {
        return is_file(self::MARK) && is_executable('/usr/sbin/postfix') && is_executable('/usr/sbin/dovecot');
    }

    // ---- validation --------------------------------------------------------------------------------------------------

    public static function domain(mixed $d): string
    {
        $d = strtolower(trim((string)$d));
        if (!preg_match(self::DOMAIN, $d)) {
            throw new \InvalidArgumentException('Invalid mail domain');
        }
        return $d;
    }

    /** @return array{0: string, 1: string} [local part, domain] */
    public static function address(mixed $a): array
    {
        $a = strtolower(trim((string)$a));
        $p = strrpos($a, '@');
        if ($p === false || !preg_match(self::LOCAL, substr($a, 0, $p)) || str_contains(substr($a, 0, $p), '..')) {
            throw new \InvalidArgumentException('Invalid e-mail address');
        }
        return [substr($a, 0, $p), self::domain(substr($a, $p + 1))];
    }

    /** Any external address a forwarder may point to (looser local part, but no spaces, commas or control characters). */
    private static function target(mixed $a): string
    {
        $a = strtolower(trim((string)$a));
        if (strlen($a) > 254 || !preg_match('/^[a-z0-9!#$%&\'*+\/=?^_`{|}~.-]{1,64}@[a-z0-9.-]+$/D', $a)) {
            throw new \InvalidArgumentException('Invalid forwarding address');
        }
        self::domain(substr($a, strrpos($a, '@') + 1));
        return $a;
    }

    // ---- versions ----------------------------------------------------------------------------------------------------

    public static function dovecotVersion(): string
    {
        [$c, $o] = Sys::run(['dovecot', '--version'], null, 10);
        return $c === 0 && preg_match('/^(\d+\.\d+(\.\d+)?)/', trim($o), $m) ? $m[1] : '';
    }

    private static function dovecot24(): bool
    {
        return version_compare(self::dovecotVersion(), '2.4', '>=');
    }

    // ---- configuration -----------------------------------------------------------------------------------------------

    /** Host name for mail (the panel address); its certificate must exist. */
    public static function host(): string
    {
        $h = PanelHost::host();
        if ($h === '' || !is_file(self::CERT_DIR . '/fullchain.pem')) {
            throw new \RuntimeException('Set the panel address and its certificate first (Configuration > Panel address): it becomes the mail server\'s host name.');
        }
        return $h;
    }

    /**
     * Writes the whole configuration of Postfix, Dovecot and Rspamd (idempotent) and (re)starts them.
     * Run by the install job and after upgrades.
     */
    public static function configure(array $a = []): array
    {
        $host = self::host();
        $vmail = posix_getpwnam('vmail');
        if (!$vmail) {
            throw new \RuntimeException('System user vmail is missing');
        }
        if (is_dir(self::OLD_DIR) && !is_dir(self::DIR)) {
            rename(self::OLD_DIR, self::DIR);
        }
        is_dir(self::DIR) || mkdir(self::DIR, 0755, true);
        chown(self::DIR, 'root');
        chgrp(self::DIR, 'root');
        chmod(self::DIR, 0755);
        is_dir(self::VHOSTS) || mkdir(self::VHOSTS, 0770, true);
        chown(self::VHOSTS, 'vmail');
        chgrp(self::VHOSTS, 'vmail');
        chmod(self::VHOSTS, 0770);
        foreach (['domains', 'mailboxes', 'aliases', 'senders'] as $f) {
            if (!is_file(self::DIR . "/$f")) {
                Sys::write(self::DIR . "/$f", '', 0644);
            }
        }
        if (!is_file(self::DIR . '/users')) {
            Sys::write(self::DIR . '/users', '', 0640, 'root', 'dovecot');
        }

        self::writePostfix($host);
        self::writeDovecot($host, (int)$vmail['uid']);
        self::writeRspamd();
        self::postmapAll();

        Sys::write(self::HOOK, "#!/bin/sh\n# Havoc WEB Panel: the mail server uses the panel certificate\n"
            . "[ \"\$RENEWED_LINEAGE\" = " . self::CERT_DIR . " ] || exit 0\n"
            . "systemctl reload postfix 2>/dev/null || true\nsystemctl reload dovecot 2>/dev/null || true\n", 0755);

        [$c, , $e] = Sys::run(['postfix', 'check'], null, 30);
        if ($c !== 0) {
            throw new \RuntimeException('Postfix configuration: ' . trim($e));
        }
        [$c, , $e] = Sys::run(['doveconf', '-n'], null, 30);
        if ($c !== 0) {
            throw new \RuntimeException('Dovecot configuration: ' . trim($e));
        }
        foreach (self::SERVICES as $s) {
            Sys::run(['systemctl', 'enable', $s], null, 30);
            Sys::ok(['systemctl', 'restart', $s], null, 120);
        }
        Sys::write(self::MARK, date('c') . "\n", 0644);
        return ['host' => $host, 'dovecot' => self::dovecotVersion()];
    }

    private static function writePostfix(string $host): void
    {
        $crt = self::CERT_DIR;
        $d = self::DIR;
        $main = <<<CF
# Managed by Havoc WEB Panel (Add-ons > E-mail). Changes made here are overwritten.
compatibility_level = 3.6
myhostname = $host
myorigin = \$myhostname
mydestination = localhost
mynetworks = 127.0.0.0/8 [::1]/128
inet_interfaces = all
# IPv4 only: a server without a reverse DNS (PTR) name on IPv6 gets its mail refused by the big providers
inet_protocols = ipv4
smtpd_banner = \$myhostname ESMTP
biff = no
append_dot_mydomain = no
recipient_delimiter = +
mailbox_size_limit = 0
message_size_limit = 52428800
default_database_type = lmdb
alias_maps = lmdb:/etc/aliases
alias_database = lmdb:/etc/aliases
readme_directory = no

virtual_mailbox_domains = lmdb:$d/domains
virtual_mailbox_maps = lmdb:$d/mailboxes
virtual_alias_maps = lmdb:$d/aliases
virtual_transport = lmtp:unix:private/dovecot-lmtp

smtpd_tls_chain_files = $crt/privkey.pem, $crt/fullchain.pem
smtpd_tls_security_level = may
smtpd_tls_auth_only = yes
smtpd_tls_protocols = >=TLSv1.2
smtpd_tls_mandatory_protocols = >=TLSv1.2
smtpd_tls_loglevel = 1
smtpd_tls_received_header = yes
smtpd_tls_session_cache_database = lmdb:\${data_directory}/smtpd_scache
smtp_tls_security_level = may
smtp_tls_CApath = /etc/ssl/certs
smtp_tls_loglevel = 1
smtp_tls_session_cache_database = lmdb:\${data_directory}/smtp_scache

smtpd_sasl_type = dovecot
smtpd_sasl_path = private/auth
smtpd_sasl_auth_enable = no
smtpd_sender_login_maps = lmdb:$d/senders
smtpd_helo_required = yes
disable_vrfy_command = yes
smtpd_relay_restrictions = permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination
smtpd_recipient_restrictions = permit_mynetworks, permit_sasl_authenticated, reject_unauth_destination, reject_unknown_recipient_domain
smtpd_client_connection_rate_limit = 60

# Rspamd: spam filter for incoming mail, DKIM signature for outgoing mail (also mail sent by the sites' PHP)
smtpd_milters = inet:127.0.0.1:11332
non_smtpd_milters = \$smtpd_milters
milter_default_action = accept
milter_protocol = 6
milter_mail_macros = i {mail_addr} {client_addr} {client_name} {auth_authen}

CF;
        Sys::write('/etc/postfix/main.cf', $main, 0644);
        // submission (587, STARTTLS) and submissions (465, TLS): logged-in senders only, and only as their own address
        $opts = ['smtpd_tls_auth_only=yes', 'smtpd_sasl_auth_enable=yes', 'smtpd_client_restrictions=permit_sasl_authenticated,reject',
            'smtpd_sender_restrictions=reject_sender_login_mismatch', 'smtpd_relay_restrictions=permit_sasl_authenticated,reject',
            'smtpd_recipient_restrictions=permit_sasl_authenticated,reject', 'milter_macro_daemon_name=ORIGINATING'];
        foreach (['submission' => ['smtpd_tls_security_level=encrypt'], 'submissions' => ['smtpd_tls_wrappermode=yes']] as $svc => $own) {
            Sys::ok(['postconf', '-M', "$svc/inet=$svc inet n - y - - smtpd"], null, 20);
            $set = [];
            foreach (array_merge(["syslog_name=postfix/$svc"], $own, $opts) as $o) {
                $set[] = "$svc/inet/$o";
            }
            Sys::ok(['postconf', '-P', ...$set], null, 20);
        }
        if (!is_file('/etc/aliases')) {
            Sys::write('/etc/aliases', "postmaster: root\n", 0644);
        }
        Sys::run(['newaliases'], null, 30);
    }

    private static function writeDovecot(string $host, int $vmailUid): void
    {
        $crt = self::CERT_DIR;
        $users = self::DIR . '/users';
        $sieve = self::DIR . '/sieve';
        is_dir($sieve) || mkdir($sieve, 0755, true);
        // messages Rspamd marks as spam go to the Junk folder
        Sys::write("$sieve/spam.sieve", "require [\"fileinto\", \"mailbox\"];\nif header :contains \"X-Spam\" \"Yes\" {\n  fileinto :create \"Junk\";\n  stop;\n}\n", 0644);
        $orig = '/etc/dovecot/dovecot.conf';
        if (is_file($orig) && !is_file("$orig.havoc-orig") && !str_contains((string)file_get_contents($orig), 'Havoc WEB Panel')) {
            copy($orig, "$orig.havoc-orig");
        }
        $mailboxes = <<<NS
namespace inbox {
  inbox = yes
  separator = /
  mailbox Drafts {
    special_use = \\Drafts
    auto = subscribe
  }
  mailbox Sent {
    special_use = \\Sent
    auto = subscribe
  }
  mailbox Junk {
    special_use = \\Junk
    auto = subscribe
  }
  mailbox Trash {
    special_use = \\Trash
    auto = subscribe
  }
  mailbox Archive {
    special_use = \\Archive
    auto = create
  }
}
NS;
        $services = <<<SV
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}
service imap-login {
  # plain IMAP only for the webmail on this server; mail apps use 993
  inet_listener imap {
    ADDRLISTEN
    port = 143
  }
  inet_listener imaps {
    port = 993
    ssl = yes
  }
}
service pop3-login {
  inet_listener pop3 {
    port = 0
  }
  inet_listener pop3s {
    port = 995
    ssl = yes
  }
}
SV;
        $services = str_replace('ADDRLISTEN', self::dovecot24() ? 'listen = 127.0.0.1' : 'address = 127.0.0.1', $services);
        if (self::dovecot24()) {
            $conf = <<<CF
# Managed by Havoc WEB Panel (Add-ons > E-mail). Changes made here are overwritten.
# Dovecot 2.4. The package's original file: dovecot.conf.havoc-orig
dovecot_config_version = 2.4.0
dovecot_storage_version = 2.4.0
protocols = imap pop3 lmtp
listen = *
log_path = syslog
postmaster_address = postmaster@$host

mail_driver = maildir
mail_home = /var/mail/vhosts/%{user | domain}/%{user | username}
mail_path = ~/Maildir
mail_uid = vmail
mail_gid = vmail
first_valid_uid = $vmailUid
mail_privileged_group = vmail

ssl = required
ssl_server_cert_file = $crt/fullchain.pem
ssl_server_key_file = $crt/privkey.pem
ssl_min_protocol = TLSv1.2

auth_allow_cleartext = no
auth_mechanisms = plain login
auth_username_format = %{user | lower}
passdb passwd-file {
  passwd_file_path = $users
  default_password_scheme = BLF-CRYPT
}
userdb passwd-file {
  passwd_file_path = $users
}

mail_plugins {
  quota = yes
}
quota "User quota" {
  driver = count
}
quota_storage_size = 1G
quota_storage_grace = 10M
protocol imap {
  mail_plugins {
    imap_quota = yes
  }
}
protocol lmtp {
  mail_plugins {
    sieve = yes
  }
}
sieve_script spam {
  type = before
  path = $sieve/spam.sieve
}
sieve_script personal {
  driver = file
  path = ~/sieve
  active_path = ~/.dovecot.sieve
}

$mailboxes

$services

CF;
        } else {
            $conf = <<<CF
# Managed by Havoc WEB Panel (Add-ons > E-mail). Changes made here are overwritten.
# Dovecot 2.3. The package's original file: dovecot.conf.havoc-orig
protocols = imap pop3 lmtp
listen = *
log_path = syslog
postmaster_address = postmaster@$host

mail_location = maildir:~/Maildir
mail_uid = vmail
mail_gid = vmail
first_valid_uid = $vmailUid
mail_privileged_group = vmail
mail_plugins = \$mail_plugins quota

ssl = required
ssl_cert = <$crt/fullchain.pem
ssl_key = <$crt/privkey.pem
ssl_min_protocol = TLSv1.2
ssl_dh = </usr/share/dovecot/dh.pem

disable_plaintext_auth = yes
auth_mechanisms = plain login
auth_username_format = %Lu
passdb {
  driver = passwd-file
  args = scheme=BLF-CRYPT $users
}
userdb {
  driver = passwd-file
  args = $users
  default_fields = home=/var/mail/vhosts/%d/%n
}

protocol imap {
  mail_plugins = \$mail_plugins imap_quota
}
protocol lmtp {
  mail_plugins = \$mail_plugins sieve
}
plugin {
  quota = count:User quota
  quota_vsizes = yes
  quota_rule = *:storage=1G
  quota_grace = 10M
  sieve = file:~/sieve;active=~/.dovecot.sieve
  sieve_before = $sieve/spam.sieve
}

$mailboxes

$services

CF;
        }
        Sys::write($orig, $conf, 0644);
        if (!is_file('/usr/share/dovecot/dh.pem') && !self::dovecot24()) {
            Sys::ok(['openssl', 'dhparam', '-out', '/usr/share/dovecot/dh.pem', '2048'], null, 600);
        }
        // the precompiled spam script is written by Dovecot's own compiler (as root here, read by vmail)
        Sys::run(['sievec', "$sieve/spam.sieve"], null, 30);
    }

    private static function writeRspamd(): void
    {
        $l = '/etc/rspamd/local.d';
        is_dir($l) || mkdir($l, 0755, true);
        is_dir(self::DKIM_DIR) || mkdir(self::DKIM_DIR, 0750, true);
        $ru = posix_getpwnam('_rspamd') ? '_rspamd' : 'rspamd';
        chown(self::DKIM_DIR, $ru);
        chgrp(self::DKIM_DIR, $ru);
        $hdr = "# Managed by Havoc WEB Panel (Add-ons > E-mail)\n";
        Sys::write("$l/worker-proxy.inc", $hdr . "bind_socket = \"127.0.0.1:11332\";\nmilter = yes;\ntimeout = 120s;\nupstream \"local\" {\n  default = yes;\n  self_scan = yes;\n}\n", 0644);
        Sys::write("$l/worker-controller.inc", $hdr . "bind_socket = \"127.0.0.1:11334\";\n", 0644);
        $dkim = $hdr . "path = \"" . self::DKIM_DIR . "/\$domain.\$selector.key\";\nselector = \"" . self::SELECTOR . "\";\n"
            . "allow_username_mismatch = true;\nsign_local = true;\nsign_authenticated = true;\nuse_esld = false;\ntry_fallback = true;\n";
        Sys::write("$l/dkim_signing.conf", $dkim, 0644);
        Sys::write("$l/arc.conf", $dkim, 0644);
        // add_header: the message is delivered with "X-Spam: Yes" (Dovecot files it into Junk); reject: refused at SMTP time
        Sys::write("$l/actions.conf", $hdr . "reject = 15;\nadd_header = 6;\ngreylist = null;\n", 0644);
        Sys::write("$l/milter_headers.conf", $hdr . "use = [\"x-spam-status\", \"x-spamd-bar\", \"authentication-results\"];\nauthenticated_headers = [\"authentication-results\"];\n", 0644);
        Sys::write("$l/greylist.conf", $hdr . "enabled = false;\n", 0644);
        Sys::write("$l/phishing.conf", $hdr . "openphish_enabled = false;\nphishtank_enabled = false;\n", 0644);
        Sys::write("$l/options.inc", $hdr . "local_addrs = [\"127.0.0.0/8\", \"::1\"];\n", 0644);
        // statistics (Bayes) need Redis: use the Redis add-on when it is installed, otherwise Rspamd runs without them
        $redis = @stream_socket_client('tcp://127.0.0.1:6379', $en, $es, 1);
        if ($redis) {
            fclose($redis);
            Sys::write("$l/redis.conf", $hdr . "servers = \"127.0.0.1\";\n", 0644);
        } else {
            @unlink("$l/redis.conf");
        }
    }

    // ---- data from the panel -----------------------------------------------------------------------------------------

    /**
     * $a: domains [name], mailboxes [{address, hash (bcrypt), quota_mb, enabled}], aliases [{address, to: []}]
     * Disabled mailboxes keep receiving mail but cannot log in.
     */
    public static function sync(array $a): array
    {
        if (!self::installed()) {
            throw new \RuntimeException('The e-mail add-on is not installed');
        }
        $domains = [];
        foreach ((array)($a['domains'] ?? []) as $d) {
            $domains[self::domain($d)] = true;
        }
        $mb = $users = $senders = [];
        $d24 = self::dovecot24();
        foreach ((array)($a['mailboxes'] ?? []) as $m) {
            [$local, $dom] = self::address($m['address'] ?? '');
            if (!isset($domains[$dom])) {
                throw new \InvalidArgumentException("Mailbox outside the mail domains: $local@$dom");
            }
            $hash = (string)($m['hash'] ?? '');
            if (!preg_match('#^\$2[aby]\$\d\d\$[./A-Za-z0-9]{53}$#D', $hash)) {
                throw new \InvalidArgumentException('Invalid password hash');
            }
            $q = max(0, min(1048576, (int)($m['quota_mb'] ?? 0)));
            $addr = "$local@$dom";
            $mb[$addr] = "$dom/$local/";
            $senders[$addr] = $addr;
            if (!empty($m['enabled'])) {
                $quota = $q > 0 ? ($d24 ? "userdb_quota_storage_size={$q}M" : "userdb_quota_rule=*:storage={$q}M") : ($d24 ? 'userdb_quota_storage_size=unlimited' : 'userdb_quota_rule=*:storage=0');
                // user:password:uid:gid:gecos:home:shell:extra fields (uid/gid: the global vmail)
                $users[] = implode(':', [$addr, '{BLF-CRYPT}' . $hash, '', '', '', self::VHOSTS . "/$dom/$local", '', $quota]);
            }
        }
        $aliases = [];
        foreach ((array)($a['aliases'] ?? []) as $al) {
            [$local, $dom] = self::address($al['address'] ?? '');
            if (!isset($domains[$dom])) {
                throw new \InvalidArgumentException('Forwarder outside the mail domains');
            }
            $to = array_values(array_unique(array_map([self::class, 'target'], (array)($al['to'] ?? []))));
            if (!$to || count($to) > 20) {
                throw new \InvalidArgumentException('A forwarder needs 1 to 20 targets');
            }
            if (isset($mb["$local@$dom"])) {
                $to[] = "$local@$dom";                                      // a mailbox with a forwarder keeps a copy
            }
            $aliases["$local@$dom"] = implode(', ', array_unique($to));
        }
        $map = static function (array $kv): string {
            $o = "# Managed by Havoc WEB Panel\n";
            foreach ($kv as $k => $v) {
                $o .= "$k $v\n";
            }
            return $o;
        };
        Sys::write(self::DIR . '/domains', $map(array_fill_keys(array_keys($domains), 'OK')), 0644);
        Sys::write(self::DIR . '/mailboxes', $map($mb), 0644);
        Sys::write(self::DIR . '/aliases', $map($aliases), 0644);
        Sys::write(self::DIR . '/senders', $map($senders), 0644);
        Sys::write(self::DIR . '/users', "# Managed by Havoc WEB Panel\n" . implode("\n", $users) . ($users ? "\n" : ''), 0640, 'root', 'dovecot');
        self::postmapAll();
        return ['domains' => count($domains), 'mailboxes' => count($mb), 'aliases' => count($aliases)];
    }

    private static function postmapAll(): void
    {
        foreach (['domains', 'mailboxes', 'aliases', 'senders'] as $f) {
            Sys::ok(['postmap', 'lmdb:' . self::DIR . "/$f"], null, 30);
        }
    }

    /** DKIM key of a domain (made on first use) and the TXT record for havoc._domainkey.<domain>. */
    public static function dkim(array $a): array
    {
        $dom = self::domain($a['domain'] ?? '');
        $key = self::DKIM_DIR . "/$dom." . self::SELECTOR . '.key';
        $pub = self::DKIM_DIR . "/$dom." . self::SELECTOR . '.txt';
        if (!is_file($key)) {
            is_dir(self::DKIM_DIR) || mkdir(self::DKIM_DIR, 0750, true);
            $out = Sys::ok(['rspamadm', 'dkim_keygen', '-s', self::SELECTOR, '-d', $dom, '-b', '2048', '-k', $key], null, 60);
            $ru = posix_getpwnam('_rspamd') ? '_rspamd' : 'rspamd';
            chown($key, $ru);
            chgrp($key, $ru);
            chmod($key, 0600);
            Sys::write($pub, $out, 0644);
        }
        $txt = (string)@file_get_contents($pub);
        if (!preg_match('/p=([A-Za-z0-9+\/="\s]+)/', $txt, $m)) {
            throw new \RuntimeException('DKIM public key not found');
        }
        $p = preg_replace('/[^A-Za-z0-9+\/=]/', '', $m[1]);
        return ['selector' => self::SELECTOR, 'name' => self::SELECTOR . '._domainkey', 'value' => "v=DKIM1; k=rsa; p=$p"];
    }

    /** Storage used per mailbox, in bytes (Dovecot quota). */
    public static function usage(array $a = []): array
    {
        $out = [];
        [$c, $o] = Sys::run(['doveadm', '-f', 'tab', 'quota', 'get', '-A'], null, 60);
        if ($c === 0) {
            foreach (array_slice(explode("\n", trim($o)), 1) as $l) {
                $f = explode("\t", $l);
                // user, quota name, type, value, limit, %
                if (count($f) >= 5 && strtoupper($f[2]) === 'STORAGE') {
                    $out[strtolower($f[0])] = ['used' => (int)$f[3] * 1024, 'limit' => $f[4] === '-' ? 0 : (int)$f[4] * 1024];
                }
            }
        }
        return ['usage' => $out];
    }

    /** Deletes the stored mail of a mailbox that the panel removed. */
    public static function purgeMailbox(array $a): array
    {
        [$local, $dom] = self::address($a['address'] ?? '');
        $dir = self::VHOSTS . "/$dom/$local";
        if (is_dir($dir) && !is_link($dir) && str_starts_with((string)realpath($dir), self::VHOSTS . '/')) {
            Sys::ok(['rm', '-rf', '--one-file-system', '--', $dir], null, 300);
        }
        return [];
    }

    // ---- status ------------------------------------------------------------------------------------------------------

    public static function status(): array
    {
        $installed = self::installed();
        $out = ['installed' => $installed, 'host' => PanelHost::host(), 'cert' => is_file(self::CERT_DIR . '/fullchain.pem'),
                'services' => [], 'dovecot' => '', 'queue' => 0, 'webmail' => Webmail::status(), 'ports' => self::PORTS];
        if (!$installed) {
            return $out;
        }
        foreach (self::SERVICES as $s) {
            $out['services'][$s] = Stack::state($s)['active'];
        }
        $out['dovecot'] = self::dovecotVersion();
        [$c, $o] = Sys::run(['postqueue', '-j'], null, 20);
        $out['queue'] = $c === 0 ? count(array_filter(explode("\n", trim($o)))) : 0;
        [, $o] = Sys::run(['du', '-sb', self::VHOSTS], null, 60);
        $out['storage'] = (int)$o;
        return $out;
    }

    /**
     * Delivery checks: reverse DNS (PTR) of the server address must name the mail host, and outgoing port 25 must
     * be open (many providers block it until asked).
     */
    public static function check(array $a = []): array
    {
        $host = PanelHost::host();
        $ip = (string)($a['ip'] ?? '');
        $ptr = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? (string)@gethostbyaddr($ip) : '';
        $fwd = $host !== '' ? Resolver::addresses($host)['ips'] : [];
        $port25 = false;
        foreach (['gmail-smtp-in.l.google.com', 'mx1.mail.icloud.com'] as $mx) {
            $s = @stream_socket_client("tcp://$mx:25", $errno, $err, 6);
            if ($s) {
                $line = (string)fgets($s, 512);
                fclose($s);
                if (str_starts_with($line, '220')) {
                    $port25 = true;
                    break;
                }
            }
        }
        return ['ip' => $ip, 'ptr' => $ptr === $ip ? '' : strtolower(rtrim($ptr, '.')), 'host' => $host,
                'host_ok' => $ip !== '' && in_array($ip, $fwd, true), 'port25' => $port25];
    }
}
