<?php
declare(strict_types=1);

namespace Havoc\Ctl;

/**
 * Roundcube webmail, served by the panel's own nginx under https://<panel address>/webmail/.
 * Unlike phpMyAdmin it is not behind the panel login: mailbox owners sign in with their e-mail address and password.
 * - Isolation: own PHP-FPM master as system user "havoc-webmail" (no access to the panel, its database or the sites).
 * - Files: /opt/havoc-roundcube (root-owned, read-only for PHP); only its public_html/ is served (Roundcube 1.7 refuses
 *   to run otherwise). State (SQLite database, temp files, logs) in /var/lib/havoc-roundcube. Installed by
 *   bin/havoc-webmail-install, switched on and off here.
 */
final class Webmail
{
    public const DIR = '/opt/havoc-roundcube';
    public const STATE = '/var/lib/havoc-roundcube';
    public const USER = 'havoc-webmail';
    private const NGINX = '/etc/havoc/nginx/conf.d/webmail.conf';
    private const FPM = '/etc/havoc/webmail-fpm.conf';
    private const UNIT_FILE = '/etc/systemd/system/havoc-webmail-fpm.service';
    public const UNIT = 'havoc-webmail-fpm';

    public static function installed(): bool
    {
        return is_file(self::DIR . '/index.php') && is_file(self::DIR . '/config/config.inc.php');
    }

    public static function version(): string
    {
        $f = (string)@file_get_contents(self::DIR . '/program/include/iniset.php');
        return preg_match("/define\('RCMAIL_VERSION',\s*'([^']+)'\)/", $f, $m) ? $m[1] : '';
    }

    public static function status(): array
    {
        $installed = self::installed();
        return ['installed' => $installed, 'enabled' => $installed && is_file(self::NGINX), 'version' => $installed ? self::version() : '',
                'active' => $installed ? Stack::state(self::UNIT)['active'] : ''];
    }

    /** PHP version for Roundcube: the one it runs on, else the panel's, else the newest with SQLite (PDO). */
    private static function php(): string
    {
        $cands = [];
        foreach ([self::UNIT_FILE, '/etc/systemd/system/havoc-panel-fpm.service'] as $u) {
            if (preg_match('#/usr/sbin/php-fpm(\d\.\d)#', (string)@file_get_contents($u), $m)) {
                $cands[] = $m[1];
            }
        }
        $all = array_map(static fn($f) => substr($f, -3), glob('/usr/sbin/php-fpm[0-9].[0-9]') ?: []);
        usort($all, 'version_compare');
        foreach (array_merge($cands, array_reverse($all)) as $v) {
            if (is_executable("/usr/sbin/php-fpm$v") && is_file("/etc/php/$v/mods-available/pdo_sqlite.ini")) {
                return $v;
            }
        }
        throw new \RuntimeException('No PHP-FPM version with SQLite (pdo_sqlite) is installed');
    }

    public static function enable(array $a = []): array
    {
        if (!self::installed()) {
            throw new \RuntimeException('Roundcube is not installed');
        }
        $v = self::php();
        $dir = self::DIR;
        $st = self::STATE;
        Sys::write(self::FPM, <<<FPM
[global]
pid = /run/havoc-webmail-fpm.pid
error_log = /var/log/havoc/panel/webmail-fpm.log
daemonize = no
[webmail]
user = havoc-webmail
group = havoc-webmail
listen = /run/havoc-webmail.sock
listen.owner = havoc
listen.group = havoc
listen.mode = 0660
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 30s
php_admin_value[open_basedir] = $dir/:$st/:/usr/share/php/:/tmp/
php_admin_value[upload_tmp_dir] = $st/temp
php_admin_value[upload_max_filesize] = 25M
php_admin_value[post_max_size] = 30M
php_admin_value[memory_limit] = 256M
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,proc_open,popen,pcntl_exec
php_admin_flag[expose_php] = off
php_admin_flag[display_errors] = off
php_admin_value[session.cookie_secure] = 1
php_admin_value[session.cookie_httponly] = 1

FPM, 0644);
        Sys::write(self::UNIT_FILE, <<<UNIT
[Unit]
Description=Roundcube webmail PHP-FPM (Havoc WEB Panel)
After=network.target dovecot.service postfix.service

[Service]
ExecStart=/usr/sbin/php-fpm$v --nodaemonize --fpm-config /etc/havoc/webmail-fpm.conf
ExecReload=/bin/kill -USR2 \$MAINPID
Restart=on-failure
PrivateTmp=true
ProtectSystem=full
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target

UNIT, 0644);
        Sys::write(self::NGINX, <<<'NGX'
# Roundcube webmail (Havoc WEB Panel, Add-ons > E-mail). Mailbox owners log in with their e-mail address.
# Only public_html/ is reachable: index.php runs the application (also the fallback for any other path),
# static.php serves skins, plugins and scripts (Roundcube 1.7); 1.6 links those folders into public_html.
location = /webmail { return 301 /webmail/; }
location ^~ /webmail/ {
    alias /opt/havoc-roundcube/public_html/;
    index index.php;
    client_max_body_size 30m;
    add_header X-Robots-Tag "noindex, nofollow" always;
    try_files $uri @havoc_webmail;

    location ~ ^/webmail/static\.php(/.+)$ {
        include /etc/nginx/fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /opt/havoc-roundcube/public_html/static.php;
        fastcgi_param SCRIPT_NAME /webmail/static.php;
        fastcgi_param PATH_INFO $1;
        fastcgi_param HTTPS on;
        fastcgi_pass unix:/run/havoc-webmail.sock;
    }
    location ~ ^/webmail/(index\.php)?$ {
        try_files /nonexistent @havoc_webmail;
    }
    location = /webmail/favicon.ico { try_files /nonexistent /webmail/static.php/skins/elastic/images/favicon.ico; }
    # anything else ending in .php (the installer, PHP files behind 1.6's links) and dot files: never
    location ~ \.php(/|$) { deny all; }
    location ~ /\. { deny all; }
}
location @havoc_webmail {
    include /etc/nginx/fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /opt/havoc-roundcube/public_html/index.php;
    fastcgi_param SCRIPT_NAME /webmail/index.php;
    fastcgi_param HTTPS on;
    fastcgi_read_timeout 300s;
    client_max_body_size 30m;
    fastcgi_pass unix:/run/havoc-webmail.sock;
}

NGX, 0644);
        Sys::run(['systemctl', 'daemon-reload'], null, 30);
        Sys::run(['systemctl', 'enable', self::UNIT], null, 30);
        Sys::ok(['systemctl', 'restart', self::UNIT], null, 60);
        self::reloadPanelNginx();
        return self::status();
    }

    public static function disable(array $a = []): array
    {
        @unlink(self::NGINX);
        self::reloadPanelNginx();
        Sys::run(['systemctl', 'disable', '--now', self::UNIT], null, 60);
        return self::status();
    }

    private static function reloadPanelNginx(): void
    {
        [$c, , $e] = Sys::run(['/usr/sbin/nginx', '-t', '-c', '/etc/havoc/nginx/nginx.conf'], null, 30);
        if ($c !== 0) {
            @unlink(self::NGINX);
            throw new \RuntimeException('Panel web server configuration test failed: ' . trim($e));
        }
        Sys::run(['systemctl', 'reload', 'havoc-panel-nginx'], null, 30);
    }
}
