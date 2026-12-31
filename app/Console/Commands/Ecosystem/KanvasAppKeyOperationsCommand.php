<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem;

use App\Console\Commands\Ecosystem\Concerns\ResolvesAppKey;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Kanvas\Apps\Enums\AppKeyOperationsModeEnum;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeyOperation;
use Kanvas\Apps\Models\Apps;

class KanvasAppKeyOperationsCommand extends Command
{
    use KanvasJobsTrait;
    use ResolvesAppKey;

    private const int RECENT_DAYS = 7;

    protected $signature = 'kanvas:app-key-operations
                            {app_id}
                            {--key= : client_id or client_secret_id of the key}
                            {--name= : name of the key}
                            {--allow=* : query or mutation the key may run (repeatable, or separated by commas)}
                            {--allow-signed-in=* : the same, only when a signed-in person sends it}
                            {--remove=* : query or mutation to take off the list}
                            {--record : keep a record of what the key runs and limit nothing}
                            {--enforce : anything not on the list runs with the caller\'s own login, or is refused without one}
                            {--off : let the key run anything again, keeping its list}
                            {--force : skip the confirmation prompt}';

    protected $description = 'Limit a Kanvas App Key to a list of queries and mutations; with no option it shows what it runs';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $key = $this->resolveKey($app);

        if ($key === null) {
            $this->error('No active app key found for app ' . $app->getId() . ' with the given --key/--name.');

            return self::FAILURE;
        }

        $modes = $this->requestedModes();
        $allow = $this->names('allow');
        $allowSignedIn = $this->names('allow-signed-in');
        $remove = $this->names('remove');

        if ($modes === [] && [...$allow, ...$allowSignedIn, ...$remove] === []) {
            $this->show($key);

            return self::SUCCESS;
        }

        if (count($modes) > 1) {
            $this->error('Use only one of --record, --enforce and --off.');

            return self::FAILURE;
        }

        if ($invalid = preg_grep('/^[a-zA-Z]\w*$/', [...$allow, ...$allowSignedIn], PREG_GREP_INVERT)) {
            $this->error('Not the name of a query or mutation: ' . implode(', ', $invalid));

            return self::FAILURE;
        }

        if ($both = array_intersect($allow, $allowSignedIn)) {
            $this->error('In both --allow and --allow-signed-in: ' . implode(', ', $both));

            return self::FAILURE;
        }

        $operations = array_diff_key(
            [
                ...$key->allowed_operations ?? [],
                ...array_fill_keys($allow, false),
                ...array_fill_keys($allowSignedIn, true),
            ],
            array_flip($remove)
        );
        ksort($operations);

        $key->allowed_operations = $operations === [] ? null : $operations;
        $key->operations_mode = $modes[0] ?? $key->operations_mode ?? AppKeyOperationsModeEnum::OPEN;

        return $this->save($key);
    }

    private function save(AppKey $key): int
    {
        if ($key->enforcesOperations() && empty($key->allowed_operations)) {
            $this->error('With an empty list the key could not run anything. Add to it with --allow first.');

            return self::FAILURE;
        }

        if (! $this->confirmed($key)) {
            $this->info('Aborted, nothing changed.');

            return self::SUCCESS;
        }

        $key->saveOrFail();
        $this->show($key);

        return self::SUCCESS;
    }

    private function confirmed(AppKey $key): bool
    {
        if (! $key->enforcesOperations()) {
            return true;
        }

        $unlisted = $this->recorded($key)
            ->where('last_seen_at', '>=', now()->subDays(self::RECENT_DAYS)->toDateTimeString())
            ->reject(fn (AppKeyOperation $used): bool => $key->allowsOperation($used->operation, $used->signed_in));

        if ($unlisted->isEmpty()) {
            return true;
        }

        $this->warn('Run in the last ' . self::RECENT_DAYS . ' days and not on this list:');
        $this->table(
            ['operation', 'signed in', 'client', 'last ip', 'last seen', 'from now on'],
            $unlisted->map(fn (AppKeyOperation $used) => [
                $used->operation,
                $used->signed_in ? 'yes' : 'no',
                $used->client ?: '-',
                $used->ip,
                $used->last_seen_at,
                $used->signed_in ? 'runs without the key' : 'refused',
            ])->all()
        );

        return $this->option('force') || $this->confirm('Save the list?');
    }

    private function show(AppKey $key): void
    {
        $this->info(sprintf(
            'App key "%s" operations: %s',
            $key->name,
            ($key->operations_mode ?? AppKeyOperationsModeEnum::OPEN)->value
        ));

        foreach ($key->allowed_operations ?? [] as $operation => $needsSignIn) {
            $this->line('  ' . $operation . ($needsSignIn ? ' (signed in)' : ''));
        }

        $recorded = $this->recorded($key);

        if ($recorded->isEmpty()) {
            $this->line('Nothing recorded.');

            return;
        }

        $this->table(
            [
                'operation',
                'signed in',
                'client',
                'last ip',
                'first seen',
                'last seen',
                'result',
                'on the list',
            ],
            $recorded->map(fn (AppKeyOperation $used) => [
                $used->operation,
                $used->signed_in ? 'yes' : 'no',
                $used->client ?: '-',
                $used->ip,
                $used->first_seen_at,
                $used->last_seen_at,
                $used->result?->value ?? '-',
                $key->allowsOperation($used->operation, $used->signed_in) ? 'yes' : 'no',
            ])->all()
        );
    }

    /**
     * @return Collection<int, AppKeyOperation>
     */
    private function recorded(AppKey $key): Collection
    {
        return AppKeyOperation::query()
            ->where('client_id', $key->client_id)
            ->orderBy('operation')
            ->orderByDesc('last_seen_at')
            ->get();
    }

    /**
     * @return array<int, AppKeyOperationsModeEnum>
     */
    private function requestedModes(): array
    {
        return array_values(array_filter([
            $this->option('off') ? AppKeyOperationsModeEnum::OPEN : null,
            $this->option('record') ? AppKeyOperationsModeEnum::RECORD : null,
            $this->option('enforce') ? AppKeyOperationsModeEnum::ENFORCE : null,
        ]));
    }

    /**
     * @return array<int, string>
     */
    private function names(string $option): array
    {
        $names = array_map(trim(...), explode(',', implode(',', $this->option($option))));

        return array_values(array_unique(array_filter($names)));
    }
}
