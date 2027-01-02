<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Companies;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Activities\Models\Activity;
use Kanvas\Companies\Actions\RecordCompanySettingChangeAction;
use Kanvas\Companies\Enums\ConfigurationEnum;
use Kanvas\Companies\Enums\SpecialDayTypeEnum;
use Kanvas\Companies\Models\Companies;
use Tests\TestCase;

class CompanySettingAuditTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testSettingAnAuditedKeyLogsOldAndNewValueAndCauser(): void
    {
        $company = Companies::factory()->create();
        $key = ConfigurationEnum::SPECIAL_DAYS->value;
        $first = [$this->closedDay('2026-12-24')];
        $second = [$this->closedDay('2026-12-31')];

        $company->set($key, $first);
        $company->set($key, $second);

        $activities = $this->auditOf($company);

        $this->assertSame(['created', 'updated'], $activities->pluck('event')->all());
        $this->assertEquals($first, $activities->last()->attribute_changes['old'][$key]);
        $this->assertEquals($second, $activities->last()->attribute_changes['attributes'][$key]);
        $this->assertSame($key, $activities->last()->properties['key']);
        $this->assertEquals(auth()->user()->getId(), $activities->last()->causer_id);
    }

    public function testDeletingAnAuditedKeyLogsTheOldValue(): void
    {
        $company = Companies::factory()->create();
        $key = ConfigurationEnum::SPECIAL_DAYS->value;
        $days = [$this->closedDay('2026-12-24')];

        $company->set($key, $days);
        $company->del($key);

        $deletion = $this->auditOf($company)->last();

        $this->assertSame('deleted', $deletion->event);
        $this->assertEquals($days, $deletion->attribute_changes['old'][$key]);
        $this->assertNull($deletion->attribute_changes['attributes'][$key]);
    }

    public function testAnUnchangedValueIsNotLoggedAgain(): void
    {
        $company = Companies::factory()->create();
        $key = ConfigurationEnum::SPECIAL_DAYS->value;
        $days = [$this->closedDay('2026-12-24')];

        $company->set($key, $days);
        $company->set($key, $days);
        $company->set($key, json_encode($days));

        $this->assertCount(1, $this->auditOf($company));
    }

    public function testDeletingAMissingAuditedKeyLogsNothing(): void
    {
        $company = Companies::factory()->create();

        $company->del(ConfigurationEnum::SPECIAL_DAYS->value);

        $this->assertCount(0, $this->auditOf($company));
    }

    public function testANonAuditedKeyLogsNothing(): void
    {
        $company = Companies::factory()->create();

        $company->set('unaudited_setting', 'first');
        $company->set('unaudited_setting', 'second');
        $company->del('unaudited_setting');

        $this->assertCount(0, $this->auditOf($company));
    }

    public function testAnEncryptedValueIsNeverWrittenToTheLog(): void
    {
        $company = Companies::factory()->create();
        $key = ConfigurationEnum::SPECIAL_DAYS->value;

        $company->set($key, 'plain-before-secret');
        $company->setEncrypted($key, 'top-secret');
        $company->del($key);

        $activities = $this->auditOf($company)->slice(1)->values();

        $this->assertSame(['updated', 'deleted'], $activities->pluck('event')->all());

        foreach ($activities as $activity) {
            $this->assertTrue($activity->properties['encrypted']);
            $this->assertStringNotContainsString('secret', $activity->attribute_changes->toJson());
            $this->assertStringNotContainsString('top-secret', $activity->properties->toJson());
        }
    }

    private function auditOf(Companies $company): Collection
    {
        return Activity::query()
            ->inLog(RecordCompanySettingChangeAction::LOG_NAME)
            ->forSubject($company)
            ->orderBy('id')
            ->get();
    }

    private function closedDay(string $date): array
    {
        return ['date' => $date, 'type' => SpecialDayTypeEnum::FULL_DAY->value];
    }
}
