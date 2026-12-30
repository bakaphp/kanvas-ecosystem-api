<?php

declare(strict_types=1);

namespace Tests\Unit;

use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Pipelines\Models\PipelineStage;
use Kanvas\Intelligence\Enums\ConfigurationEnum;
use Kanvas\Intelligence\FollowUp\DataTransferObject\FollowUpConfig;
use Kanvas\Intelligence\FollowUp\Services\LeadFollowUpEligibilityService;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A company adds a window to the stage's follow-up interval while the lead is in support mode.
 */
final class FollowUpSupportDelayTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const int STAGE_INTERVAL = 60;

    public function testTheDelayCountsOnlyForALeadInSupportMode(): void
    {
        $service = new LeadConfigurationService();

        $this->assertSame(120, $service->getFollowUpSupportDelayMinutes($this->lead(120, inSupport: true)));
        $this->assertSame(120, $service->getFollowUpSupportDelayMinutes($this->lead('120', inSupport: true)));
        $this->assertSame(0, $service->getFollowUpSupportDelayMinutes($this->lead(120, inSupport: false)));
    }

    public function testAnUnsetOrUnreadableDelayAddsNothing(): void
    {
        foreach ([null, '', 0, '0', -30, 'soon', []] as $value) {
            $this->assertSame(
                0,
                new LeadConfigurationService()->getFollowUpSupportDelayMinutes($this->lead($value, inSupport: true)),
                json_encode($value),
            );
        }
    }

    public function testASupportLeadIsTooSoonUntilTheStageIntervalPlusTheDelayHasPassed(): void
    {
        $eligibility = new LeadFollowUpEligibilityService();
        $config = $this->stageConfig();

        $this->assertSame(180, $eligibility->stageWaitMinutes($this->lead(120, inSupport: true), $config));
        $this->assertSame(
            'too_soon',
            $eligibility->tooSoonReason($this->lead(120, inSupport: true, silentFor: 90), $config)
        );
        $this->assertSame(
            'too_soon',
            $eligibility->tooSoonReason($this->lead(120, inSupport: true, silentFor: 179), $config)
        );
        $this->assertNull($eligibility->tooSoonReason($this->lead(120, inSupport: true, silentFor: 180), $config));
    }

    public function testALeadOutOfSupportModeOrACompanyWithoutTheDelayWaitsOnlyTheStageInterval(): void
    {
        $eligibility = new LeadFollowUpEligibilityService();
        $config = $this->stageConfig();

        $this->assertNull($eligibility->tooSoonReason($this->lead(120, inSupport: false, silentFor: 90), $config));
        $this->assertNull($eligibility->tooSoonReason($this->lead(null, inSupport: true, silentFor: 90), $config));
        $this->assertSame(
            'too_soon',
            $eligibility->tooSoonReason($this->lead(null, inSupport: true, silentFor: 30), $config)
        );
    }

    private function stageConfig(): FollowUpConfig
    {
        $stage = Mockery::mock(PipelineStage::class);
        $stage->shouldReceive('offsetExists')->with('config')->andReturn(true);
        $stage->shouldReceive('getAttribute')->with('config')->andReturn([
            'follow_up' => ['enabled' => true, 'time_based' => ['interval_minutes' => self::STAGE_INTERVAL]],
        ]);

        return FollowUpConfig::fromStage($stage);
    }

    private function lead(mixed $delay, bool $inSupport, int $silentFor = 0): Lead
    {
        $company = Mockery::mock(Companies::class);
        $company->shouldReceive('get')
            ->with(ConfigurationEnum::LEAD_FOLLOW_UP_SUPPORT_DELAY_MINUTES->value)
            ->andReturn($delay);

        $lead = Mockery::mock(Lead::class);
        $lead->shouldReceive('getAttribute')->with('company')->andReturn($company);
        $lead->shouldReceive('getAttribute')->with('people_id')->andReturn(null);
        $lead->shouldReceive('isAiSupport')->andReturn($inSupport);
        $lead->shouldReceive('followUpSilenceMinutesSince')->with(null)->andReturn($silentFor);

        return $lead;
    }
}
