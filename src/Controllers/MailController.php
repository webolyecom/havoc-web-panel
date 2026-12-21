<?php
declare(strict_types=1);

namespace Havoc\Controllers;

use Havoc\Core\{Ctl, Response, Scope};
use Havoc\Services\MailService;

/**
 * E-mail of a site (Site > E-mail): mail on/off, DNS records, mailboxes and forwarders. Site owners manage their own
 * sites (Scope), within their package's mailbox limit. The add-on itself (install, webmail) is under Add-ons > E-mail.
 */
final class MailController extends Controller
{
    private function domain(): array
    {
        return Scope::domain($this->user(), (int)$this->param('id')) ?? $this->abort(404);
    }

    private function back(array $d, string $anchor = ''): Response
    {
        return $this->to('/domains/' . (int)$d['id'] . '/mail' . $anchor);
    }

    /** Runs $fn, flashes the outcome and returns to the site's mail page. */
    private function act(array $d, callable $fn, string $ok = 'common.saved', string $anchor = ''): Response
    {
        try {
            $fn();
            $this->flash('success', t($ok));
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->back($d, $anchor);
    }

    public function enable(): Response
    {
        $d = $this->domain();
        return $this->act($d, function () use ($d): void {
            $dnsError = MailService::enable($this->user(), $d);
            if ($dnsError !== null) {
                $this->flash('error', t('mail.dns_failed', ['e' => $dnsError]));
            }
        }, 'mail.enabled');
    }

    public function disable(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::disable($this->user(), $d), 'mail.disabled');
    }

    public function dns(): Response
    {
        $d = $this->domain();
        if (!(int)$d['dns_enabled']) {
            $this->abort(404);
        }
        return $this->act($d, function () use ($d): void {
            $n = MailService::addDnsRecords($d);
            if (!$n) {
                throw new \RuntimeException(t('mail.dns_none'));
            }
        }, 'mail.dns_added', '#dns');
    }

    public function mailboxAdd(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::addMailbox($this->user(), $d, $this->req->str('local'), (string)$this->req->post('password', ''),
            (int)$this->req->post('quota_mb', 1024)), 'mail.mb_added', '#mailboxes');
    }

    public function mailboxUpdate(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::updateMailbox($this->user(), $d, (int)$this->param('mid'), (string)$this->req->post('password', ''),
            (int)$this->req->post('quota_mb', 0), (bool)$this->req->post('enabled')), 'common.saved', '#mailboxes');
    }

    public function mailboxDelete(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::deleteMailbox($this->user(), $d, (int)$this->param('mid')), 'mail.mb_deleted', '#mailboxes');
    }

    public function forwarderAdd(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::addForwarder($this->user(), $d, $this->req->str('local'), (string)$this->req->post('to', '')),
            'mail.fw_added', '#forwarders');
    }

    public function forwarderDelete(): Response
    {
        $d = $this->domain();
        return $this->act($d, fn() => MailService::deleteForwarder($this->user(), $d, (int)$this->param('fid')), 'mail.fw_deleted', '#forwarders');
    }

    // ---- add-on page actions (admins) --------------------------------------------------------------------------------

    public function webmail(): Response
    {
        $op = (string)$this->param('op');
        try {
            match ($op) {
                'on'      => Ctl::call('webmail.enable', [], 120),
                'off'     => Ctl::call('webmail.disable', [], 60),
                'install' => Ctl::call('webmail.install', [], 30),
                default   => $this->abort(404),
            };
            \Havoc\Core\Audit::log('mail.webmail_' . $op, 'roundcube');
            $this->flash('success', t($op === 'install' ? 'mail.wm_installing' : 'common.saved'));
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->to('/addons/mail');
    }

    /** Re-checks reverse DNS and outgoing port 25 (cached for the add-on page). */
    public function check(): Response
    {
        try {
            $_SESSION['mail_check'] = Ctl::call('mail.check', ['ip' => \Havoc\Services\TransferService::serverIp()], 60);
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->to('/addons/mail#checks');
    }
}
