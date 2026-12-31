<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\AdminActionLog;
use Kanvas\Apps\Models\Apps;

class KanvasAdminActionsCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:admin-actions
                            {app_id? : only this app, every app when left out}
                            {--user= : id of the user it ran as}
                            {--key= : client_id of the app key}
                            {--ip= : address it came from}
                            {--action= : name of the mutation}
                            {--since=24 hours ago : how far back to look}
                            {--failed : only the ones that did not work}
                            {--limit=100}';

    protected $description = 'List admin actions: who did what, with which credential and from where';

    public function handle(): int
    {
        $app = $this->argument('app_id') === null ? null : Apps::getById((int) $this->argument('app_id'));

        if ($app !== null) {
            $this->overwriteAppService($app);
        }

        $logs = AdminActionLog::query()
            ->where('created_at', '>=', Carbon::parse((string) $this->option('since')))
            ->when($app, fn ($query) => $query->where('apps_id', $app->getId()))
            ->when($this->option('user'), fn ($query, $user) => $query->where('users_id', (int) $user))
            ->when($this->option('key'), fn ($query, $key) => $query->where('client_id', $key))
            ->when($this->option('ip'), fn ($query, $ip) => $query->where('ip', $ip))
            ->when($this->option('action'), fn ($query, $action) => $query->where('action', $action))
            ->when($this->option('failed'), fn ($query) => $query->where('succeeded', false))
            ->orderByDesc('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $this->table(
            ['when', 'app', 'user', 'with', 'key', 'ip', 'action', 'arguments', 'result'],
            $logs->map(fn (AdminActionLog $log) => [
                $log->created_at,
                $log->apps_id,
                $log->users_id ?? '-',
                $log->credential->value,
                $log->client_id === null ? '-' : substr($log->client_id, 0, 8),
                $log->ip,
                $log->action,
                json_encode($log->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $log->succeeded ? 'ok' : $log->error,
            ])->all()
        );

        return self::SUCCESS;
    }
}
