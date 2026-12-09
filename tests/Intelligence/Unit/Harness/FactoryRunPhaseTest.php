<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Intelligence\AgentRuntime\Harness\Enums\FactoryRunPhaseEnum;
use Kanvas\Intelligence\AgentRuntime\Harness\Enums\LaunchStageEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The steps are worded by `OpenCodeHarness::describeStep()`; these are its exact shapes.
 */
final class FactoryRunPhaseTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: FactoryRunPhaseEnum|null}>
     */
    public static function steps(): array
    {
        return [
            'reading a file' => ['reading `src/api/extraction/contract.ts`', FactoryRunPhaseEnum::WORKING],
            'searching' => ['searching the code', FactoryRunPhaseEnum::WORKING],
            'editing a file' => ['editing `src/api/extraction/schema.ts`', FactoryRunPhaseEnum::WORKING],
            'git' => ['running `git push origin HEAD:factory/integration`', FactoryRunPhaseEnum::WORKING],
            'an install' => ['running `yarn install`', FactoryRunPhaseEnum::WORKING],
            'type check' => ['running `yarn tsc --noEmit`', FactoryRunPhaseEnum::TESTING],
            'tests' => ['running `yarn test src/api`', FactoryRunPhaseEnum::TESTING],
            'the device' => ['running `.kanvas/device ios --env dev`', FactoryRunPhaseEnum::TESTING],
            'argent' => ['using argent_screenshot', FactoryRunPhaseEnum::TESTING],
            'no step' => ['  ', null],
        ];
    }

    #[DataProvider('steps')]
    public function testAStepShowsWhetherTheSessionIsWorkingOrTesting(string $step, ?FactoryRunPhaseEnum $phase): void
    {
        $this->assertSame($phase, FactoryRunPhaseEnum::ofStep($step));
    }

    public function testEachLaunchStageIsWhereTheSessionIsGettingOntoTheMac(): void
    {
        $this->assertSame(
            FactoryRunPhaseEnum::WAITING,
            FactoryRunPhaseEnum::ofLaunchStage(LaunchStageEnum::WAITING_FOR_FACTORY)
        );
        $this->assertSame(
            FactoryRunPhaseEnum::OPENING_FOLDER,
            FactoryRunPhaseEnum::ofLaunchStage(LaunchStageEnum::PREPARING_WORKTREE)
        );
        $this->assertSame(
            FactoryRunPhaseEnum::STARTING_OPENCODE,
            FactoryRunPhaseEnum::ofLaunchStage(LaunchStageEnum::PROMPTING)
        );
    }

    public function testAPhaseNeverGoesBackward(): void
    {
        $this->assertSame(
            FactoryRunPhaseEnum::TESTING,
            FactoryRunPhaseEnum::furthest(FactoryRunPhaseEnum::TESTING, FactoryRunPhaseEnum::WORKING),
            'reading a file while testing does not undo the testing'
        );
        $this->assertSame(
            FactoryRunPhaseEnum::WORKING,
            FactoryRunPhaseEnum::furthest(null, FactoryRunPhaseEnum::WORKING)
        );
        $this->assertSame(
            FactoryRunPhaseEnum::WORKING,
            FactoryRunPhaseEnum::furthest(FactoryRunPhaseEnum::WORKING, null)
        );
    }

    public function testTheTrackIsTheSessionsLife(): void
    {
        $this->assertSame(
            ['Open the app\'s folder', 'Start opencode', 'Do the work', 'Test', 'Close'],
            array_map(static fn (FactoryRunPhaseEnum $phase): string => $phase->label(), FactoryRunPhaseEnum::track())
        );
    }
}
