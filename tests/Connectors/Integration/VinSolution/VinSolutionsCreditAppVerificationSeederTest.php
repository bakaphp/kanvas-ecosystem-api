<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Baka\Contracts\HashTableInterface;
use Database\Seeders\VinSolutionsCreditAppVerificationSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('serial')]
final class VinSolutionsCreditAppVerificationSeederTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['ecosystem'];

    public function testRolloutOnlyEnablesActiveDealersWithoutAnExistingSetting(): void
    {
        $companies = Companies::factory()->count(6)->create();
        [$broken, $dealer, $unconfigured, $optedOut, $inactive, $deleted] = $companies;
        $key = ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value;
        $scopes = Companies::getAllGlobalScopes();

        try {
            // Restrict the rollout to synthetic fixtures even on a shared test database.
            Companies::addGlobalScope('fixtures', fn ($query) => $query->whereKey($companies->modelKeys()));
            $broken->set(ConfigurationEnum::COMPANY->value, HashTableInterface::SECRET_PREFIX . 'invalid');
            $dealer->set(ConfigurationEnum::COMPANY->value, '123');
            $optedOut->set(ConfigurationEnum::COMPANY->value, '456');
            $optedOut->set($key, '0');
            $inactive->set(ConfigurationEnum::COMPANY->value, '0');
            $deleted->set(ConfigurationEnum::COMPANY->value, '789');
            $deleted->softDelete();
            $this->assertFalse(ConfigurationEnum::verifyCreditAppSync($dealer));

            $options = ['--class' => VinSolutionsCreditAppVerificationSeeder::class, '--force' => true];
            $this->artisan('db:seed', $options)
                ->expectsOutput('Enabled: 1, skipped (already set): 0, skipped (opted out): 1, failed: 1')
                ->assertSuccessful();
            Redis::hDel($dealer->getSettingsRedisPrimaryKey(), $key);
            $this->assertTrue(ConfigurationEnum::verifyCreditAppSync($dealer));

            $this->artisan('db:seed', $options)
                ->expectsOutput('Enabled: 0, skipped (already set): 1, skipped (opted out): 1, failed: 1')
                ->assertSuccessful();
            $this->assertTrue(ConfigurationEnum::verifyCreditAppSync($dealer));
            $this->assertSame(0, $optedOut->get($key));
            $this->assertNull($broken->get($key));
            $this->assertNull($unconfigured->get($key));
            $this->assertNull($inactive->get($key));
            $this->assertNull($deleted->get($key));
        } finally {
            Companies::setAllGlobalScopes($scopes);
            foreach ($companies as $company) {
                Redis::del($company->getSettingsRedisPrimaryKey());
            }
        }
    }
}
