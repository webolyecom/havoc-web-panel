<?php
declare(strict_types=1);

namespace Havoc\Controllers;

use Havoc\Core\{Audit, Ctl, Response};
use Havoc\Services\WireGuardService;

/**
 * Admin-only: optional server add-ons (Redis, Meilisearch, Memcached, Fail2ban, Node.js, PostgreSQL, FFmpeg, WireGuard): overview, one page per
 * add-on, install / uninstall in the background and their settings. Redis and Meilisearch settings stay in
 * StackController; everything is a shared, server-wide service.
 */
final class AddonController extends Controller
{
    public const ADDONS = ['redis', 'meilisearch', 'memcached', 'fail2ban', 'nodejs', 'postgresql', 'ffmpeg', 'wireguard', 'mail'];
    private const SERVICES = ['redis' => 'redis-server', 'meilisearch' => 'meilisearch', 'memcached' => 'memcached', 'fail2ban' => 'fail2ban', 'postgresql' => 'postgresql',
        'wireguard' => 'wg-quick@havoc0', 'mail' => 'postfix'];
    public const POLICIES = ['noeviction', 'allkeys-lru', 'allkeys-lfu', 'volatile-lru', 'volatile-lfu', 'allkeys-random', 'volatile-random', 'volatile-ttl'];

    private function call(string $action, array $args = [], int $timeout = 120): ?array
    {
        try {
            return Ctl::call($action, $args, $timeout);
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
            return null;
        }
    }

    private function name(): string
    {
        $n = $this->param('name');
        return in_array($n, self::ADDONS, true) ? $n : $this->abort(404);
    }

    public function index(): Response
    {
        return view('addons/index', ['addons' => $this->call('addon.overview')['addons'] ?? []]);
    }

    public function show(): Response
    {
        $n = $this->name();
        $secret = $_SESSION['new_secret'] ?? null;
        unset($_SESSION['new_secret']);
        $data = match ($n) {
            'redis'       => $this->call('redis.status'),
            'meilisearch' => $this->call('meili.status'),
            default       => $this->call('addon.status', ['name' => $n]),
        } ?? [];
        $wg = $mail = [];
        if ($n === 'wireguard') {
            $wg = $this->wgData($data);
        }
        if ($n === 'mail') {
            $mail = $this->mailData($data);
        }
        return view('addons/show', ['name' => $n, 'st' => $data, 'secret' => $secret, 'policies' => self::POLICIES, 'myIp' => $this->req->ip(),
            'wg' => $wg, 'mail' => $mail]);
    }

    /** Sites with mail and their mailbox counts; puts the mail server back in line with the database (e.g. after a reinstall). */
    private function mailData(array $st): array
    {
        if (!empty($st['installed']) && !in_array($st['job'] ?? '', ['active', 'activating'], true) && empty($_SESSION['mail_synced'])) {
            try {
                \Havoc\Services\MailService::sync();
                $_SESSION['mail_synced'] = 1;
            } catch (\Throwable $e) {
                $this->flash('error', $e->getMessage());
            }
        }
        $check = $_SESSION['mail_check'] ?? null;
        return ['check' => $check, 'domains' => \Havoc\Core\DB::all("SELECT d.id, d.name, d.dns_enabled, u.username,
            (SELECT COUNT(*) FROM mailboxes m WHERE m.domain_id = d.id) AS boxes, (SELECT COUNT(*) FROM mail_forwarders f WHERE f.domain_id = d.id) AS fwd
            FROM domains d JOIN users u ON u.id = d.user_id WHERE d.mail_enabled = 1 ORDER BY d.name")];
    }

    // ---- WireGuard ----------------------------------------------------------------------------------------------

    /** Devices, endpoint and (on request) one device's QR code; puts the interface back in line with the database. */
    private function wgData(array $st): array
    {
        $peers = WireGuardService::peers();
        if (!empty($st['installed']) && !in_array($st['job'] ?? '', ['active', 'activating'], true)) {
            $want = array_column($peers, 'public_key');
            $have = (array)($st['conf_peers'] ?? []);
            sort($want);
            sort($have);
            if ($want !== $have) {
                // e.g. after a reinstall: the interface was written without the devices the panel knows
                try {
                    WireGuardService::sync();
                } catch (\Throwable $e) {
                    $this->flash('error', $e->getMessage());
                }
            }
        }
        $qr = null;
        $qid = (int)($_GET['device'] ?? 0);
        if ($qid && ($conf = WireGuardService::config($qid, (string)($st['public_key'] ?? '')))) {
            $svg = $this->call('wg.qr', ['text' => $conf])['svg'] ?? '';
            $qr = ['id' => $qid, 'conf' => $conf, 'svg' => $svg !== '' ? 'data:image/svg+xml;base64,' . base64_encode($svg) : ''];
            Audit::log('wireguard.device_show', (string)$qid);
        }
        return ['peers' => $peers, 'endpoint' => WireGuardService::endpoint(), 'endpoint_set' => \Havoc\Core\Settings::get('wg.endpoint') !== '', 'qr' => $qr];
    }

    public function wgAdd(): Response
    {
        try {
            $id = WireGuardService::add($this->req->str('name'), $this->user());
            $this->flash('success', t('wg.added'));
            return $this->to('/addons/wireguard?device=' . $id . '#device');
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
            return $this->to('/addons/wireguard');
        }
    }

    public function wgDelete(): Response
    {
        try {
            WireGuardService::remove((int)$this->param('id'), $this->user());
            $this->flash('success', t('wg.deleted'));
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->to('/addons/wireguard');
    }

    public function wgEndpoint(): Response
    {
        try {
            WireGuardService::setEndpoint($this->req->str('endpoint'));
            $this->flash('success', t('common.saved'));
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->to('/addons/wireguard');
    }

    /** The device's .conf file, for the desktop apps. */
    public function wgConf(): Response
    {
        $id = (int)$this->param('id');
        $st = $this->call('addon.status', ['name' => 'wireguard']) ?? [];
        $conf = WireGuardService::config($id, (string)($st['public_key'] ?? ''));
        if ($conf === null) {
            $this->abort(404);
        }
        Audit::log('wireguard.device_download', (string)$id);
        return new Response($conf, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store',
            'Content-Disposition' => 'attachment; filename="' . WireGuardService::fileName($id) . '"', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function install(): Response
    {
        $n = $this->name();
        $r = match ($n) {
            'redis'       => $this->call('redis.install'),
            'meilisearch' => $this->call('meili.install'),
            'nodejs'      => $this->call('addon.install', ['name' => $n, 'version' => $this->req->str('version', '24'), 'globals' => (array)$this->req->post('globals', [])]),
            default       => $this->call('addon.install', ['name' => $n]),
        };
        if ($r !== null) {
            Audit::log('addon.install', $n);
            $this->flash('success', t('stack.installing_started'));
        }
        return $this->to('/addons/' . $n);
    }

    public function uninstall(): Response
    {
        $n = $this->name();
        $purge = (bool)$this->req->post('purge');
        $r = match ($n) {
            'redis'       => $this->call('redis.uninstall', ['purge' => $purge]),
            'meilisearch' => $this->call('meili.uninstall', ['purge' => $purge]),
            default       => $this->call('addon.uninstall', ['name' => $n, 'purge' => $purge]),
        };
        if ($r !== null && $n === 'mail' && $purge) {
            // all stored mail is deleted: the mailboxes and forwarders go too
            \Havoc\Core\DB::q('DELETE FROM mailboxes');
            \Havoc\Core\DB::q('DELETE FROM mail_forwarders');
            \Havoc\Core\DB::q('UPDATE domains SET mail_enabled = 0');
        }
        unset($_SESSION['mail_synced']);
        if ($r !== null) {
            Audit::log('addon.uninstall', $n, ['purge' => $purge]);
            $this->flash('success', t($n === 'meilisearch' ? 'stack.meili_removed' : 'stack.removing_started'));
        }
        return $this->to('/addons/' . $n);
    }

    /** "Activate" = enable at boot + start, "Deactivate" = stop + disable. */
    public function service(): Response
    {
        $n = $this->name();
        $unit = self::SERVICES[$n] ?? $this->abort(404);
        $op = $this->param('op');
        $steps = ['activate' => ['enable', 'start'], 'deactivate' => ['stop', 'disable'], 'restart' => ['restart']][$op] ?? $this->abort(404);
        // the e-mail add-on is three services
        foreach ($n === 'mail' ? ['rspamd', 'dovecot', 'postfix'] : [$unit] as $u) {
            foreach ($steps as $s) {
                if ($this->call('service.control', ['name' => $u, 'op' => $s], 180) === null) {
                    return $this->to('/addons/' . $n);
                }
            }
        }
        Audit::log('addon.' . $op, $n);
        $this->flash('success', t('common.done'));
        return $this->to('/addons/' . $n);
    }

    public function memcachedSave(): Response
    {
        if ($this->call('memcached.set', ['memory' => (int)$this->req->post('memory', 0), 'conns' => (int)$this->req->post('conns', 0)], 90) !== null) {
            Audit::log('memcached.set');
            $this->flash('success', t('common.saved'));
        }
        return $this->to('/addons/memcached');
    }

    public function memcachedFlush(): Response
    {
        if ($this->call('memcached.flush') !== null) {
            Audit::log('memcached.flush');
            $this->flash('success', t('addon.mc_flushed'));
        }
        return $this->to('/addons/memcached');
    }

    public function f2bSave(): Response
    {
        $ips = preg_split('/[\s,]+/', $this->req->str('ignoreip')) ?: [];
        $jails = [];
        foreach ((array)$this->req->post('jails', []) as $j => $v) {
            $jails[(string)$j] = (bool)$v;
        }
        $args = ['bantime' => (int)$this->req->post('bantime', 0), 'findtime' => (int)$this->req->post('findtime', 0),
            'maxretry' => (int)$this->req->post('maxretry', 0), 'ignoreip' => array_values(array_filter($ips, 'strlen')), 'jails' => $jails];
        if ($this->call('fail2ban.apply', $args, 90) !== null) {
            Audit::log('fail2ban.settings');
            $this->flash('success', t('common.saved'));
        }
        return $this->to('/addons/fail2ban');
    }

    public function f2bBan(): Response
    {
        $op = $this->param('op');
        in_array($op, ['ban', 'unban'], true) || $this->abort(404);
        $unban = $op === 'unban';
        $ip = $this->req->str('ip');
        if ($this->call('fail2ban.ban', ['ip' => $ip, 'jail' => $this->req->str('jail', 'sshd'), 'unban' => $unban]) !== null) {
            Audit::log($unban ? 'fail2ban.unban' : 'fail2ban.ban', $ip);
            $this->flash('success', t($unban ? 'addon.f2b_unbanned' : 'addon.f2b_banned', ['ip' => $ip]));
        }
        return $this->to('/addons/fail2ban');
    }

    public function nodeGlobals(): Response
    {
        if ($this->call('node.globals', ['globals' => (array)$this->req->post('globals', [])]) !== null) {
            Audit::log('nodejs.globals');
            $this->flash('success', t('stack.installing_started'));
        }
        return $this->to('/addons/nodejs');
    }

    public function pgSave(): Response
    {
        $args = ['shared_buffers' => (int)$this->req->post('shared_buffers', 0), 'max_connections' => (int)$this->req->post('max_connections', 0)];
        if ($this->call('pg.set', $args, 180) !== null) {
            Audit::log('postgresql.set', '', $args);
            $this->flash('success', t('common.saved'));
        }
        return $this->to('/addons/postgresql');
    }

    /** Shows the new credentials once, as a password plus a ready-to-use connection URL. */
    private function pgSecret(array $r): void
    {
        $_SESSION['new_secret'] = ['label' => t('addon.pg_secret', ['db' => $r['name']]), 'value' => $r['password'],
            'extra' => "postgresql://{$r['user']}:{$r['password']}@{$r['host']}:{$r['port']}/{$r['name']}"];
    }

    public function pgDbCreate(): Response
    {
        if (($r = $this->call('pg.db_create', ['name' => strtolower(trim($this->req->str('db')))])) !== null) {
            Audit::log('postgresql.db_create', $r['name']);
            $this->pgSecret($r);
            $this->flash('success', t('addon.pg_created', ['db' => $r['name']]));
        }
        return $this->to('/addons/postgresql');
    }

    public function pgDbPassword(): Response
    {
        if (($r = $this->call('pg.db_password', ['name' => $this->param('db')])) !== null) {
            Audit::log('postgresql.db_password', $r['name']);
            $this->pgSecret($r);
        }
        return $this->to('/addons/postgresql');
    }

    public function pgDbDrop(): Response
    {
        $db = $this->param('db');
        if ($this->req->str('confirm') !== $db) {
            $this->flash('error', t('addon.pg_drop_mismatch'));
            return $this->to('/addons/postgresql');
        }
        if (($r = $this->call('pg.db_drop', ['name' => $db])) !== null) {
            Audit::log('postgresql.db_drop', $r['name']);
            $this->flash('success', t($r['role_kept'] ? 'addon.pg_dropped_role_kept' : 'addon.pg_dropped', ['db' => $r['name']]));
        }
        return $this->to('/addons/postgresql');
    }
}
