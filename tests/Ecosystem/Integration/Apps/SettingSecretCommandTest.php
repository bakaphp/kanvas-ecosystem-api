<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Apps;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesSettings;
use Override;
use Tests\TestCase;

final class SettingSecretCommandTest extends TestCase
{
    private const string VALUE = 'secret-command-value';

    private Companies $company;
    private string $token;
    private string $dealerId;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $suffix = Str::lower(Str::random(10));
        $this->company = auth()->user()->getCurrentCompany();
        $this->token = 'dealer_token_' . $suffix;
        $this->dealerId = 'dealer_id_' . $suffix;

        $this->company->set($this->token, self::VALUE);
        $this->company->set($this->dealerId, '0012');
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->company->del($this->token);
        $this->company->del($this->dealerId);

        parent::tearDown();
    }

    public function testItListsWhatLooksSecretWithoutItsValue(): void
    {
        $this->assertSame(0, $this->runFor());
        $output = Artisan::output();

        $this->assertStringContainsString($this->token, $output);
        $this->assertStringNotContainsString($this->dealerId, $output);
        $this->assertStringNotContainsString(self::VALUE, $output);
        $this->assertFalse($this->company->isSecret($this->token));
    }

    public function testItEncryptsTheNamedSettingAndCanUndoIt(): void
    {
        $this->assertSame(0, $this->runFor(['--key' => [$this->token]]));
        $this->assertTrue($this->company->isSecret($this->token));
        $this->assertSame(self::VALUE, $this->company->get($this->token));
        $this->assertStringNotContainsString(self::VALUE, (string) $this->storedValue($this->token));

        $this->assertSame(0, $this->runFor(['--key' => [$this->token], '--undo' => true]));
        $this->assertFalse($this->company->isSecret($this->token));
        $this->assertSame(self::VALUE, $this->storedValue($this->token));
    }

    public function testItGoesByTheRowAndNotByTheCachedValue(): void
    {
        $this->company->setEncrypted($this->token, self::VALUE);
        CompaniesSettings::where('companies_id', $this->company->getId())
            ->where('name', $this->token)
            ->update(['value' => self::VALUE]);

        $this->assertSame(0, $this->runFor(['--key' => [$this->token]]));
        $this->assertTrue($this->company::isEncryptedValue($this->storedValue($this->token)));
        $this->assertSame(self::VALUE, $this->company->get($this->token));
    }

    public function testUndoRestoresTheValueAsItWas(): void
    {
        foreach (['0012', '{"id":"0012"}'] as $value) {
            $this->company->set($this->token, $value);
            $plain = [$this->storedValue($this->token), $this->company->get($this->token)];

            $this->runFor(['--key' => [$this->token], '--force' => true]);
            $this->runFor(['--key' => [$this->token], '--undo' => true]);

            $this->assertSame($plain, [$this->storedValue($this->token), $this->company->get($this->token)], $value);
        }
    }

    public function testASettingThatDoesNotLookSecretNeedsForce(): void
    {
        $both = ['--key' => [$this->token . ',' . $this->dealerId]];

        $this->assertSame(1, $this->runFor($both));
        $this->assertFalse($this->company->isSecret($this->token), 'All or nothing.');

        $this->assertSame(0, $this->runFor([...$both, '--force' => true]));
        $this->assertTrue($this->company->isSecret($this->dealerId));
        $this->assertSame('0012', $this->company->get($this->dealerId));
    }

    public function testAnUnknownSettingOrCompanyChangesNothing(): void
    {
        $this->assertSame(1, $this->runFor(['--key' => [$this->token, 'not-a-setting']]));
        $this->assertSame(1, $this->runFor(['--key' => [$this->token], '--company' => 0]));
        $this->assertFalse($this->company->isSecret($this->token));
    }

    private function runFor(array $options = []): int
    {
        return Artisan::call('kanvas:setting-secret', [
            'app_id' => app(Apps::class)->getId(),
            '--company' => $this->company->getId(),
            ...$options,
        ]);
    }

    private function storedValue(string $name): mixed
    {
        return CompaniesSettings::where('companies_id', $this->company->getId())->where('name', $name)->value('value');
    }
}
