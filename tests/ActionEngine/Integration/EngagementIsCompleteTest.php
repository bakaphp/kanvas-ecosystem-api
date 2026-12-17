<?php

declare(strict_types=1);

namespace Tests\ActionEngine\Integration;

use Kanvas\ActionEngine\Engagements\Models\Engagement;
use Kanvas\ActionEngine\Pipelines\Models\PipelineStage;
use Mockery;
use Tests\TestCase;

final class EngagementIsCompleteTest extends TestCase
{
    public function testCompleteWhenOneEntryIsSubmittedAmongOpenedOnes(): void
    {
        $this->assertTrue($this->parentWith(['opened', 'opened', 'submitted'])->isComplete());
    }

    public function testNotCompleteWhenNoEntryIsSubmitted(): void
    {
        $this->assertFalse($this->parentWith(['opened', 'opened'])->isComplete());
    }

    public function testNotCompleteWithoutEntries(): void
    {
        $this->assertFalse($this->parentWith([])->isComplete());
    }

    public function testNotCompleteWhenNotAParent(): void
    {
        $this->assertFalse($this->parentWith(['submitted'], isParent: false)->isComplete());
    }

    /**
     * @param list<string> $stages
     */
    private function parentWith(array $stages, bool $isParent = true): Engagement
    {
        $children = collect($stages)->map(function (string $slug): Engagement {
            $stage = new PipelineStage();
            $stage->slug = $slug;

            return (new Engagement())->setRelation('stage', $stage);
        });

        $parent = Mockery::mock(Engagement::class)->makePartial();
        $parent->shouldReceive('isParent')->andReturn($isParent);
        $parent->shouldReceive('childEngagements->get')->andReturn($children);

        return $parent;
    }
}
