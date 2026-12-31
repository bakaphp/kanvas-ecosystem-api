<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\VinSolution;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Tests\TestCase;

final class EnableCreditAppVerificationTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = ['ecosystem'];

    public function testOnlyExplicitEligibleFixtureWithoutPreferenceCanChange(): void
    {
        $command = 'vinsolutions:enable-credit-app-verification';
        $companies = Companies::factory()->count(5)->create();
        [$dealer, $other, $optedOut, $unconfigured, $deleted] = $companies;
        $key = ConfigurationEnum::VERIFY_CREDIT_APP_SYNC->value;
        try {
            foreach ([$dealer, $other, $optedOut, $deleted] as $company) {
                $company->set(ConfigurationEnum::COMPANY->value, '123');
            }
            $deleted->softDelete();
            $optedOut->set($key, '0');
            $this->artisan($command)->assertExitCode(2);
            $this->assertNull($dealer->get($key));
            foreach ([$unconfigured, $deleted] as $company) {
                $this->artisan($command, ['--company' => $company->getId()])->assertFailed();
                $this->assertNull($company->get($key));
            }
            $this->artisan($command, ['--company' => $optedOut->getId()])->assertSuccessful();
            $this->assertSame(0, $optedOut->get($key));
            $target = ['--company' => $dealer->getId()];
            $this->artisan($command, $target)->expectsOutput('Enabled: 1')->assertSuccessful();
            Redis::hDel($dealer->getSettingsRedisPrimaryKey(), $key);
            $this->artisan($command, $target)->expectsOutput('Enabled: 0, existing preference preserved: 1')
                ->assertSuccessful();
            $this->assertTrue(ConfigurationEnum::verifyCreditAppSync($dealer));
            $this->assertNull($other->get($key));
        } finally {
            foreach ($companies as $company) {
                Redis::del($company->getSettingsRedisPrimaryKey());
            }
        }
    }
}
