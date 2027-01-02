<?php

declare(strict_types=1);

namespace Tests\Intelligence\NervousSystem\Orchestrator;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Exceptions\StructuredReadCutOffException;
use Kanvas\Intelligence\Agents\Support\StructuredRead;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\SegmentSignalAction;
use Kanvas\NervousSystem\Orchestrator\Signals\DataTransferObject\InboundSignal;
use Kanvas\NervousSystem\Orchestrator\Signals\Enums\SignalSourceEnum;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SegmentSignalActionTest extends TestCase
{
    private function signal(string $content): InboundSignal
    {
        return new InboundSignal(
            source: SignalSourceEnum::READ_AI,
            kind: ProjectIngestTypeEnum::TRANSCRIPT,
            externalId: 'sess_x',
            title: 'Sync',
            content: $content,
            occurredAt: null,
            actors: [['name' => 'A', 'email' => 'a@x.io']],
        );
    }

    public function testChunkTitlesIgnoreCasePunctuationAndWhitespace(): void
    {
        StructuredRead::fake([
            ['segments' => [['title' => 'Pilot: launch', 'content' => 'Start']]],
            ['segments' => [
                ['title' => ' PILOT   launch!', 'content' => 'Finish'],
                ['title' => 'Other', 'content' => 'Separate'],
            ]],
        ]);
        $signal = $this->signal(str_repeat('x', 15000));
        $items = new SegmentSignalAction($signal, app(Apps::class))->execute();
        $this->assertCount(2, $items);
        $this->assertSame("Start\nFinish", $items[0]->content);
    }

    public function testShortSignalSkipsSegmentationAndReturnsItself(): void
    {
        $signal = $this->signal('Too short to be multi-topic.');

        $segments = new SegmentSignalAction($signal, app(Apps::class))->execute();

        $this->assertCount(1, $segments);
        $this->assertSame($signal, $segments[0]);
    }

    public function testSplitsLongSignalIntoDerivedSegments(): void
    {
        StructuredRead::fake([
            ['segments' => [
                ['title' => 'Topic A', 'content' => 'All about A.'],
                ['title' => 'Topic B', 'content' => 'All about B.'],
            ]],
        ]);

        $signal = $this->signal(str_repeat('Long multi-topic content here. ', 60));

        $segments = new SegmentSignalAction($signal, app(Apps::class))->execute();

        $this->assertCount(2, $segments);
        $this->assertSame('Topic A', $segments[0]->title);
        $this->assertSame('sess_x#seg-1', $segments[0]->externalId);
        $this->assertSame('sess_x#seg-2', $segments[1]->externalId);
        // Actors stay parent-wide on every segment (topic split, not attendee split).
        $this->assertSame(['a@x.io'], $segments[0]->actorEmails());
    }

    public function testSingleSegmentResponseCollapsesToWholeSignal(): void
    {
        StructuredRead::fake([
            ['segments' => [['title' => 'Only', 'content' => 'One topic.']]],
        ]);

        $signal = $this->signal(str_repeat('Long single-topic content. ', 60));

        $segments = new SegmentSignalAction($signal, app(Apps::class))->execute();

        $this->assertCount(1, $segments);
        $this->assertSame($signal, $segments[0]);
    }

    #[TestWith([2000, 7])]
    #[TestWith([2000, 0])]
    #[TestWith([2000, 2, true])]
    public function testIncompleteSegmentationTriggersWholeSignalRecovery(
        int $size,
        int $count,
        bool $partial = false
    ): void {
        $segments = array_fill(0, $count, ['title' => 'Topic', 'content' => 'Details']);
        if ($partial) {
            $segments[] = ['title' => 'Incomplete'];
        }
        StructuredRead::fake([['segments' => $segments]]);
        $this->expectException(StructuredReadCutOffException::class);
        new SegmentSignalAction($this->signal(str_repeat('x', $size)), app(Apps::class))->execute();
    }

    public function testSixCompleteSegmentsRemainValid(): void
    {
        StructuredRead::fake([['segments' => array_fill(0, 6, ['title' => 'Topic', 'content' => 'Details'])]]);
        $signals = new SegmentSignalAction($this->signal(str_repeat('x', 2000)), app(Apps::class))->execute();
        $this->assertSame('sess_x#seg-6', $signals[5]->externalId);
    }
}
