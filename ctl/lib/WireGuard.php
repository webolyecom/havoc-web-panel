<?php
declare(strict_types=1);

namespace Havoc\Ctl;

/**
 * WireGuard VPN add-on: one interface (havoc0, 10.66.0.0/24, server .1, UDP 51820) whose devices ("peers") the panel
 * keeps in its database. Everything a device sends leaves through this server (NAT); devices cannot reach one another.
 * The server's private key lives only in /etc/wireguard (root, 0600); the panel sees its public key.
 */
final class WireGuard
{
    public const IFACE = 'havoc0';
    public const UNIT = 'wg-quick@havoc0';
    public const CONF = '/etc/wireguard/havoc0.conf';
    public const KEYFILE = '/etc/wireguard/havoc0.key';
    public const NET = '10.66.0.';
    public const PORT = 51820;

    public static function installed(): bool
    {
        return is_executable('/usr/bin/wg') && is_file(self::KEYFILE);
    }

    private static function key(mixed $k): string
    {
        $k = (string)$k;
        if (!preg_match('#^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw480]=$#D', $k)) {
            throw new \InvalidArgumentException('Invalid WireGuard key');
        }
        return $k;
    }

    private static function ip(mixed $ip): string
    {
        $ip = (string)$ip;
        if (!preg_match('/^10\.66\.0\.([0-9]{1,3})$/D', $ip, $m) || (int)$m[1] < 2 || (int)$m[1] > 254) {
            throw new \InvalidArgumentException('Invalid device address');
        }
        return $ip;
    }

    private static function serverPublic(): string
    {
        $priv = base64_decode(trim((string)@file_get_contents(self::KEYFILE)), true);
        return $priv !== false && strlen($priv) === 32 ? base64_encode(sodium_crypto_scalarmult_base($priv)) : '';
    }

    /** State for the add-on page; never the server's private key. */
    public static function status(): array
    {
        $installed = self::installed();
        $out = ['installed' => $installed, 'port' => self::PORT, 'net' => self::NET . '0/24', 'public_key' => '', 'peers' => [], 'conf_peers' => [],
                'active' => '', 'forwarding' => trim((string)@file_get_contents('/proc/sys/net/ipv4/ip_forward')) === '1'];
        if (!$installed) {
            return $out;
        }
        $out['public_key'] = self::serverPublic();
        $out['active'] = Stack::state(self::UNIT)['active'];
        if (preg_match_all('/^PublicKey\s*=\s*(\S+)/m', (string)@file_get_contents(self::CONF), $m)) {
            $out['conf_peers'] = $m[1];
        }
        [$c, $o] = Sys::run(['wg', 'show', self::IFACE, 'dump'], null, 10);
        if ($c === 0) {
            foreach (array_slice(explode("\n", trim($o)), 1) as $l) {       // first line: the interface (with its private key)
                $f = explode("\t", $l);
                if (count($f) >= 7) {
                    $out['peers'][$f[0]] = ['endpoint' => $f[2] === '(none)' ? '' : $f[2], 'handshake' => (int)$f[4], 'rx' => (int)$f[5], 'tx' => (int)$f[6]];
                }
            }
        }
        return $out;
    }

    /**
     * Writes the interface with exactly these devices and applies it without dropping the others' connections.
     * $a['peers']: [{public_key, ip}]
     */
    public static function sync(array $a): array
    {
        if (!self::installed()) {
            throw new \RuntimeException('WireGuard is not installed');
        }
        $priv = trim((string)file_get_contents(self::KEYFILE));
        self::key($priv);
        $seenKeys = $seenIps = [];
        $peers = '';
        foreach ((array)($a['peers'] ?? []) as $p) {
            $k = self::key($p['public_key'] ?? '');
            $ip = self::ip($p['ip'] ?? '');
            if (isset($seenKeys[$k]) || isset($seenIps[$ip])) {
                throw new \InvalidArgumentException('Duplicate device');
            }
            $seenKeys[$k] = $seenIps[$ip] = true;
            $peers .= "\n[Peer]\nPublicKey = $k\nAllowedIPs = $ip/32\n";
        }
        $n = self::NET . '0/24';
        // FORWARD rules go in front of ufw's chains (inserted in reverse: the last one ends up first):
        // device -> device: dropped; device -> internet: allowed; replies: allowed. NAT for the devices' addresses,
        // and MSS clamping so pages do not hang on paths with a smaller MTU.
        $rules = [
            ['-I', 'FORWARD', '1', '-o', '%i', '-m', 'conntrack', '--ctstate', 'RELATED,ESTABLISHED', '-j', 'ACCEPT'],
            ['-I', 'FORWARD', '1', '-i', '%i', '!', '-o', '%i', '-j', 'ACCEPT'],
            ['-I', 'FORWARD', '1', '-i', '%i', '-o', '%i', '-j', 'DROP'],
            ['-t', 'nat', '-I', 'POSTROUTING', '1', '-s', $n, '!', '-o', '%i', '-j', 'MASQUERADE'],
            ['-t', 'mangle', '-I', 'FORWARD', '1', '-i', '%i', '-p', 'tcp', '--tcp-flags', 'SYN,RST', 'SYN', '-j', 'TCPMSS', '--clamp-mss-to-pmtu'],
        ];
        $up = ['sysctl -q -w net.ipv4.ip_forward=1'];
        $down = [];
        foreach ($rules as $r) {
            $up[] = 'iptables ' . implode(' ', $r);
            $d = $r;
            $i = array_search('-I', $d, true);
            $d[$i] = '-D';
            array_splice($d, $i + 2, 1);                                   // drop the position
            $down[] = 'iptables ' . implode(' ', $d) . ' || true';
        }
        $conf = "# Managed by Havoc WEB Panel (Add-ons > WireGuard). Changes made here are overwritten.\n"
            . "[Interface]\nAddress = " . self::NET . "1/24\nListenPort = " . self::PORT . "\nPrivateKey = $priv\n"
            . 'PostUp = ' . implode('; ', $up) . "\nPostDown = " . implode('; ', $down) . "\n" . $peers;
        Sys::write(self::CONF, $conf, 0600);

        [$c] = Sys::run(['ip', 'link', 'show', self::IFACE], null, 10);
        if ($c === 0) {
            // live update: only the peer list changes, existing sessions stay up
            [, $stripped] = Sys::run(['wg-quick', 'strip', self::IFACE], null, 20);
            $tmp = '/run/havoc-wg-' . bin2hex(random_bytes(6)) . '.conf';
            Sys::write($tmp, $stripped, 0600);
            try {
                Sys::ok(['wg', 'syncconf', self::IFACE, $tmp], null, 20);
            } finally {
                @unlink($tmp);
            }
        } else {
            Sys::run(['systemctl', 'enable', self::UNIT], null, 30);
            Sys::ok(['systemctl', 'restart', self::UNIT], null, 60);
        }
        return ['peers' => count($seenKeys)];
    }

    /** QR code (SVG) of a device configuration, for the phone app. */
    public static function qr(array $a): array
    {
        $text = (string)($a['text'] ?? '');
        if ($text === '' || strlen($text) > 2000 || !str_starts_with($text, '[Interface]')) {
            throw new \InvalidArgumentException('Invalid configuration');
        }
        return ['svg' => Sys::ok(['qrencode', '-t', 'SVG', '-m', '2', '-s', '6', '-o', '-'], $text, 20)];
    }
}
