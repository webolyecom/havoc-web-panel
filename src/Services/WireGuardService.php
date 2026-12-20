<?php
declare(strict_types=1);

namespace Havoc\Services;

use Havoc\Core\{Audit, Crypt, Ctl, DB, Settings};

/**
 * WireGuard VPN devices. Keys are made here (Curve25519 via sodium, as `wg genkey` / `wg pubkey` do); the root helper
 * only receives public keys and addresses (wg.sync). Devices get 10.66.0.2 - .254 and send all their traffic through
 * this server, with Cloudflare's DNS (so DNS-based blocking does not apply).
 */
final class WireGuardService
{
    public const MAX = 253;
    public const DNS = '1.1.1.1, 1.0.0.1';
    public const PORT = 51820;

    public static function peers(): array
    {
        return DB::all('SELECT id, name, ip, public_key, created_at FROM wg_peers ORDER BY id');
    }

    public static function endpoint(): string
    {
        return (string)Settings::get('wg.endpoint', '') ?: TransferService::serverIp();
    }

    public static function setEndpoint(string $host): void
    {
        $host = strtolower(trim($host));
        if ($host !== '' && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) {
            throw new \InvalidArgumentException(t('wg.e_endpoint'));
        }
        Settings::set('wg.endpoint', $host);
    }

    public static function sync(): void
    {
        Ctl::call('wg.sync', ['peers' => array_map(static fn($p) => ['public_key' => $p['public_key'], 'ip' => $p['ip']], self::peers())], 60);
    }

    /** @return array{0: string, 1: string} [private, public], base64 */
    private static function keypair(): array
    {
        $priv = random_bytes(32);
        $priv[0] = chr(ord($priv[0]) & 248);                       // Curve25519 clamping, as wg genkey
        $priv[31] = chr((ord($priv[31]) & 127) | 64);
        return [base64_encode($priv), base64_encode(sodium_crypto_scalarmult_base($priv))];
    }

    public static function add(string $name, array $actor): int
    {
        $name = trim($name);
        if (!preg_match('/^[\p{L}\p{N} ._\-]{1,40}$/uD', $name)) {
            throw new \InvalidArgumentException(t('wg.e_name'));
        }
        $used = array_flip(array_column(DB::all('SELECT ip FROM wg_peers'), 'ip'));
        $ip = null;
        for ($i = 2; $i <= 254; $i++) {
            if (!isset($used["10.66.0.$i"])) {
                $ip = "10.66.0.$i";
                break;
            }
        }
        if ($ip === null) {
            throw new \RuntimeException(t('wg.e_full'));
        }
        [$priv, $pub] = self::keypair();
        $id = DB::insert('wg_peers', ['name' => $name, 'ip' => $ip, 'public_key' => $pub, 'private_enc' => Crypt::encrypt($priv)]);
        try {
            self::sync();
        } catch (\Throwable $e) {
            DB::q('DELETE FROM wg_peers WHERE id = ?', [$id]);
            throw $e;
        }
        Audit::log('wireguard.device_add', $name, ['ip' => $ip], $actor);
        return $id;
    }

    public static function remove(int $id, array $actor): void
    {
        $p = DB::one('SELECT * FROM wg_peers WHERE id = ?', [$id]);
        if (!$p) {
            return;
        }
        DB::q('DELETE FROM wg_peers WHERE id = ?', [$id]);
        self::sync();
        Audit::log('wireguard.device_delete', $p['name'], ['ip' => $p['ip']], $actor);
    }

    /** The device's configuration file (wg-quick format). */
    public static function config(int $id, string $serverPublicKey): ?string
    {
        $p = DB::one('SELECT * FROM wg_peers WHERE id = ?', [$id]);
        $priv = $p ? Crypt::decrypt((string)$p['private_enc']) : null;
        if (!$p || !$priv || $serverPublicKey === '') {
            return null;
        }
        $host = self::endpoint();
        return "[Interface]\nPrivateKey = $priv\nAddress = {$p['ip']}/32\nDNS = " . self::DNS . "\n\n"
            . "[Peer]\nPublicKey = $serverPublicKey\nEndpoint = $host:" . self::PORT . "\n"
            . "AllowedIPs = 0.0.0.0/0, ::/0\nPersistentKeepalive = 25\n";
    }

    /** File name the WireGuard apps accept as tunnel name (max 15 characters). */
    public static function fileName(int $id): string
    {
        return 'havoc-vpn' . $id . '.conf';
    }
}
