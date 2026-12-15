<?php
declare(strict_types=1);

namespace Havoc\Ctl;

/**
 * Looks up a name's A/AAAA addresses the way Let's Encrypt will see them.
 *
 * The system resolver (usually systemd-resolved, and the hosting provider's DNS behind it) keeps a "no such name"
 * answer for minutes up to an hour. A record added just after a failed attempt therefore stays invisible to this
 * server while Let's Encrypt already sees it. So: system resolver first; if it finds nothing, flush its cache and ask
 * again; if still nothing, ask public resolvers directly (a minimal DNS client over UDP, no extra package needed).
 */
final class Resolver
{
    private const PUBLIC = ['1.1.1.1', '8.8.8.8', '9.9.9.9'];

    /** @return array{ips: string[], via: string} via: system | system-flushed | public:<ip> | '' (nothing found) */
    public static function addresses(string $name): array
    {
        $ips = self::system($name);
        if ($ips) {
            return ['ips' => $ips, 'via' => 'system'];
        }
        if (is_executable('/usr/bin/resolvectl')) {
            Sys::run(['resolvectl', 'flush-caches'], null, 10);
            $ips = self::system($name);
            if ($ips) {
                return ['ips' => $ips, 'via' => 'system-flushed'];
            }
        }
        foreach (self::PUBLIC as $server) {
            $ips = array_merge(self::query($server, $name, 1), self::query($server, $name, 28));
            if ($ips) {
                return ['ips' => array_values(array_unique($ips)), 'via' => 'public:' . $server];
            }
        }
        return ['ips' => [], 'via' => ''];
    }

    /** @return string[] */
    private static function system(string $name): array
    {
        $ips = [];
        foreach (@dns_get_record($name, DNS_A | DNS_AAAA) ?: [] as $r) {
            if (isset($r['ip'])) {
                $ips[] = $r['ip'];
            } elseif (isset($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * One recursive query (type 1 = A, 28 = AAAA) to $server over UDP. Returns the addresses of that type in the answer
     * (a CNAME chain is resolved by the server; the CNAME records themselves are skipped). Empty on any error.
     * @return string[]
     */
    public static function query(string $server, string $name, int $type, float $timeout = 2.0): array
    {
        $id = random_int(0, 0xFFFF);
        $q = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0);                 // recursion desired, one question
        foreach (explode('.', rtrim($name, '.')) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return [];
            }
            $q .= chr(strlen($label)) . $label;
        }
        $q .= "\0" . pack('nn', $type, 1);
        $s = @stream_socket_client("udp://$server:53", $errno, $err, $timeout);
        if (!$s) {
            return [];
        }
        stream_set_timeout($s, (int)$timeout, (int)(($timeout - (int)$timeout) * 1e6));
        @fwrite($s, $q);
        $r = (string)@fread($s, 4096);
        fclose($s);
        return self::parse($r, $id, $type);
    }

    /** @return string[] */
    public static function parse(string $r, int $id, int $type): array
    {
        if (strlen($r) < 12) {
            return [];
        }
        $h = unpack('nid/nflags/nqd/nan', substr($r, 0, 8));
        if ($h['id'] !== $id || !($h['flags'] & 0x8000) || ($h['flags'] & 0x000F) !== 0) {
            return [];                                                // not our answer, or NXDOMAIN / SERVFAIL / ...
        }
        $p = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $p = self::skipName($r, $p) + 4;
        }
        $out = [];
        for ($i = 0; $i < $h['an'] && $p > 0 && $p + 10 <= strlen($r); $i++) {
            $p = self::skipName($r, $p);
            if ($p < 0 || $p + 10 > strlen($r)) {
                break;
            }
            $rr = unpack('ntype/nclass/Nttl/nlen', substr($r, $p, 10));
            $p += 10;
            $data = substr($r, $p, $rr['len']);
            $p += $rr['len'];
            if ($rr['type'] === $type && $rr['class'] === 1 && strlen($data) === ($type === 1 ? 4 : 16)) {
                $ip = inet_ntop($data);
                if ($ip !== false) {
                    $out[] = $ip;
                }
            }
        }
        return $out;
    }

    /** Position after a (possibly compressed) name at $p, -1 if malformed. */
    private static function skipName(string $r, int $p): int
    {
        $n = strlen($r);
        for ($guard = 0; $p < $n && $guard < 128; $guard++) {
            $len = ord($r[$p]);
            if ($len === 0) {
                return $p + 1;
            }
            if (($len & 0xC0) === 0xC0) {
                return $p + 2;                                       // compression pointer ends the name
            }
            $p += 1 + $len;
        }
        return -1;
    }
}
