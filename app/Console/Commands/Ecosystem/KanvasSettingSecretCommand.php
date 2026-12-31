<?php

declare(strict_types=1);

namespace App\Console\Commands\Ecosystem;

use Baka\Contracts\HashTableInterface;
use Baka\Support\SecretSetting;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Users\Models\UserCompanyApps;

class KanvasSettingSecretCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:setting-secret
                            {app_id}
                            {--company= : id of the company whose settings these are, the app\'s own when left out}
                            {--key=* : name of the setting to encrypt (repeatable, or separated by commas)}
                            {--undo : store the named settings in plain again}
                            {--force : also encrypt a setting whose name does not look like a credential}';

    protected $description = 'Encrypt settings that already exist; with no --key it lists which ones look like credentials';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $owner = $this->option('company') === null ? $app : $this->companyOf($app);

        if ($owner === null) {
            $this->error('Company ' . $this->option('company') . ' is not in app ' . $app->getId() . '.');

            return self::FAILURE;
        }

        $settings = $owner->getAll(publicFormat: true, fromRedis: false);
        $names = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', implode(',', $this->option('key')))),
            strlen(...)
        )));

        if ($names === []) {
            $this->list($settings);

            return self::SUCCESS;
        }

        if ($missing = array_diff($names, array_map(strval(...), array_keys($settings)))) {
            $this->error('No such setting, nothing changed: ' . implode(', ', $missing));

            return self::FAILURE;
        }

        return $this->option('undo') ? $this->undo($owner, $names) : $this->encrypt($owner, $names, $settings);
    }

    private function companyOf(Apps $app): ?Companies
    {
        $companyId = (int) $this->option('company');
        $isInApp = UserCompanyApps::where('companies_id', $companyId)->where('apps_id', $app->getId())->exists();

        return $isInApp ? Companies::getById($companyId) : null;
    }

    /**
     * @param array<int, string> $names
     * @param array<string, array{value: mixed, public: bool}> $settings
     */
    private function encrypt(HashTableInterface $owner, array $names, array $settings): int
    {
        $unlikely = array_filter($names, fn (string $name): bool => ! $this->looksSecret($name, $settings[$name]['value'])
            && ! $owner::isEncryptedValue($settings[$name]['value']));

        // Kanvas finds companies and users by the value of some settings (a dealer id, a page id), and an
        // encrypted value cannot be searched.
        if ($unlikely !== [] && ! $this->option('force')) {
            $this->error('These do not look like credentials, nothing changed: ' . implode(', ', $unlikely));
            $this->line('Kanvas may search by their value, which stops working once encrypted. Use --force if you are sure.');

            return self::FAILURE;
        }

        foreach ($names as $name) {
            $this->line($name . ': ' . match (true) {
                $owner::isEncryptedValue($settings[$name]['value']) => 'already secret',
                $owner->markAsSecret($name) => 'now secret',
                default => 'could not be encrypted',
            });
        }

        return self::SUCCESS;
    }

    /**
     * @param array<int, string> $names
     */
    private function undo(HashTableInterface $owner, array $names): int
    {
        foreach ($names as $name) {
            $this->line($name . ': ' . ($owner->unmarkAsSecret($name) ? 'no longer secret' : 'was not secret'));
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string, array{value: mixed, public: bool}> $settings
     */
    private function list(array $settings): void
    {
        $rows = [];

        foreach ($settings as $name => $setting) {
            $isSecret = Apps::isEncryptedValue($setting['value']);

            if ($isSecret || $this->looksSecret((string) $name, $setting['value'])) {
                $rows[] = [$name, $isSecret ? 'secret' : 'looks secret', $setting['public'] ? 'yes' : 'no'];
            }
        }

        $this->table(['setting', 'state', 'public'], $rows);
        $this->line(count($settings) - count($rows) . ' other settings do not look like credentials.');
    }

    private function looksSecret(string $name, mixed $value): bool
    {
        return SecretSetting::isHidden($name, $value, isPublic: false);
    }
}
