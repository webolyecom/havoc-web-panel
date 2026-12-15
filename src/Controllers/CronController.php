<?php
declare(strict_types=1);

namespace Havoc\Controllers;

use Havoc\Core\{Audit, Ctl, DB, Response, Scope};
use Havoc\Ctl\Validator;
use Havoc\Services\CronService;

final class CronController extends Controller
{
    private function job(): array
    {
        return Scope::row($this->user(), 'cron_jobs', (int)$this->param('id')) ?? $this->abort(404);
    }

    /** Where to go after an action: the site's cron page when it was sent from there, otherwise the cron list. */
    private function back(): string
    {
        $b = (string)$this->req->post('back', '');
        return preg_match('#^/domains/\d+/cron$#D', $b) ? $b : '/cron';
    }

    /** Sites jobs can belong to (no aliases: they share their parent's folder). */
    private function sites(): array
    {
        return array_values(array_filter(Scope::domains($this->user()), static fn($d) => $d['type'] !== 'alias'));
    }

    public function index(): Response
    {
        $u = $this->user();
        $sites = $this->sites();
        $filter = (int)($_GET['domain'] ?? 0);
        if ($filter && !in_array($filter, array_map('intval', array_column($sites, 'id')), true)) {
            $filter = 0;
        }
        $run = $_SESSION['cron_run'] ?? null;
        unset($_SESSION['cron_run']);
        return view('cron/index', ['rows' => CronService::jobs($u, $filter ?: null), 'domains' => $sites, 'filter' => $filter,
            'counts' => array_column(DB::all('SELECT domain_id, COUNT(*) AS n FROM cron_jobs GROUP BY domain_id'), 'n', 'domain_id'),
            'run' => $run, 'tz' => CronService::timezone()->getName(), 'presets' => CronService::PRESETS]);
    }

    private function sync(int $userId): void
    {
        try {
            CronService::sync($userId);
        } catch (\Throwable $e) {
            $this->flash('error', t('common.failed') . ': ' . $e->getMessage());
        }
    }

    /** The site a job is saved for: required, visible to the actor, never an alias. */
    private function site(?int $ownerId = null): ?array
    {
        $d = Scope::domain($this->user(), (int)$this->req->post('domain_id', 0));
        if (!$d || $d['type'] === 'alias' || ($ownerId !== null && (int)$d['user_id'] !== $ownerId)) {
            return null;
        }
        return $d;
    }

    public function store(): Response
    {
        $u = $this->user();
        $back = $this->back();
        $d = $this->site();
        if (!$d) {
            $this->flash('error', t('cron.e_site'));
            return $this->to($back);
        }
        // the job runs as the site's hosting account
        $ownerId = (int)$d['user_id'];
        $owner = DB::one('SELECT * FROM users WHERE id = ?', [$ownerId]);
        if (!$owner || !Scope::canManageUser($u, $owner)) {
            $this->abort(404);
        }
        try {
            $sched = Validator::cronSchedule($this->req->str('schedule'));
            $cmd   = Validator::cronCommand($this->req->str('command'));
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            return $this->to($back);
        }
        if ($owner['package_id']) {
            $max = (int)DB::q('SELECT max_cron FROM packages WHERE id = ?', [$owner['package_id']])->fetchColumn();
            if ((int)DB::q('SELECT COUNT(*) FROM cron_jobs WHERE user_id = ?', [$ownerId])->fetchColumn() >= $max) {
                $this->flash('error', t('cron.quota'));
                return $this->to($back);
            }
        }
        DB::insert('cron_jobs', ['user_id' => $ownerId, 'domain_id' => (int)$d['id'], 'schedule' => $sched, 'command' => $cmd,
            'label' => mb_substr($this->req->str('label'), 0, 80), 'log_output' => (int)(bool)$this->req->post('log_output'),
            'run_in_home' => (int)($this->req->str('cwd') === 'home')]);
        Audit::log('cron.create', $d['name'], ['schedule' => $sched]);
        $this->sync($ownerId);
        $this->flash('success', t('common.saved'));
        return $this->to($back);
    }

    public function update(): Response
    {
        $j = $this->job();
        $back = $this->back();
        $d = $this->site((int)$j['user_id']);
        if (!$d) {
            $this->flash('error', t('cron.e_site'));
            return $this->to($back);
        }
        try {
            DB::update('cron_jobs', (int)$j['id'], ['schedule' => Validator::cronSchedule($this->req->str('schedule')),
                'command' => Validator::cronCommand($this->req->str('command')), 'domain_id' => (int)$d['id'],
                'label' => mb_substr($this->req->str('label'), 0, 80), 'log_output' => (int)(bool)$this->req->post('log_output'),
                'run_in_home' => (int)($this->req->str('cwd') === 'home')]);
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            return $this->to($back);
        }
        Audit::log('cron.update', (string)$j['id'], ['site' => $d['name']]);
        $this->sync((int)$j['user_id']);
        $this->flash('success', t('common.saved'));
        return $this->to($back);
    }

    public function toggle(): Response
    {
        $j = $this->job();
        DB::update('cron_jobs', (int)$j['id'], ['enabled' => $j['enabled'] ? 0 : 1]);
        $this->sync((int)$j['user_id']);
        return $this->to($this->back());
    }

    public function delete(): Response
    {
        $j = $this->job();
        DB::q('DELETE FROM cron_jobs WHERE id = ?', [$j['id']]);
        Audit::log('cron.delete', (string)$j['id']);
        $this->sync((int)$j['user_id']);
        return $this->to($this->back());
    }

    /** Runs the job once right now (as the hosting user, max. 40 s) and shows its output. */
    public function run(): Response
    {
        $j = $this->job();
        $dom = $j['domain_id'] && !$j['run_in_home'] ? DB::q('SELECT name FROM domains WHERE id = ?', [$j['domain_id']])->fetchColumn() : null;
        try {
            $r = Ctl::call('cron.run', ['account' => 'hv' . $j['user_id'], 'command' => $j['command'], 'domain' => $dom ?: null], 75);
            $_SESSION['cron_run'] = ['id' => (int)$j['id'], 'label' => $j['label'] ?: $j['command']] + $r;
            Audit::log('cron.run', (string)$j['id'], ['code' => $r['code']]);
        } catch (\Throwable $e) {
            $this->flash('error', t('common.failed') . ': ' . $e->getMessage());
        }
        return $this->to($this->back());
    }

    public function log(): Response
    {
        $j = $this->job();
        $data = ['exists' => false, 'mtime' => null, 'data' => ''];
        try {
            $data = Ctl::call('cron.log', ['account' => 'hv' . $j['user_id'], 'id' => (int)$j['id']], 30);
        } catch (\Throwable $e) {
            $this->flash('error', $e->getMessage());
        }
        return view('cron/log', ['j' => $j, 'log' => $data, 'tz' => CronService::timezone()]);
    }

    /** Live preview for the schedule builder: description + next runs (JSON). */
    public function preview(): Response
    {
        return Response::json(CronService::explain($this->req->str('schedule'), 5));
    }
}
