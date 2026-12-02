<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use Kanvas\Intelligence\Agents\ChatHistory\KanvasHistoryTrimmer;
use NeuronAI\Chat\Messages\UserMessage;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Guards the duplicate-email feedback loop fix: the fold merges consecutive same-role turns but must
 * NOT concatenate two identical copies of the same turn (which the agent's dual-persistence produces).
 * See KanvasHistoryTrimmer::coalesce.
 */
class SalesAssistHistoryCoalesceTest extends TestCase
{
    private function coalesce(string $existing, string $incoming): string
    {
        return new ReflectionMethod(KanvasHistoryTrimmer::class, 'coalesce')
            ->invoke(null, $existing, $incoming);
    }

    public function testIdenticalCopiesCollapseToOne(): void
    {
        $reply = "Hi Max,\n\nOf course you can reschedule.\n\nBest,\n\nSally";

        $this->assertSame($reply, $this->coalesce($reply, $reply));
    }

    public function testContainedCopyIsDropped(): void
    {
        $longer = "Hi Max,\n\nHere are three slots.\n\nBest, Sally";
        $shorter = 'Hi Max,';

        $this->assertSame($longer, $this->coalesce($longer, $shorter));
        $this->assertSame($longer, $this->coalesce($shorter, $longer));
    }

    public function testGenuinelyDifferentTurnsStillConcatenate(): void
    {
        $a = 'Let me check the calendar.';
        $b = 'Friday at 3pm works.';

        $this->assertSame($a . "\n\n" . $b, $this->coalesce($a, $b));
    }

    public function testTheSameTurnLoadedTwiceAMinuteApartStaysOne(): void
    {
        $folded = KanvasHistoryTrimmer::fold([
            new UserMessage('[Lead - Ana · Mon 2026-11-30 15:42] Yes'),
            new UserMessage('[Lead - Ana · Mon 2026-11-30 15:43] Yes'),
        ]);

        $this->assertCount(1, $folded);
        $this->assertSame('[Lead - Ana · Mon 2026-11-30 15:42] Yes', (string) $folded[0]->getContent());
    }

    public function testAnUndatedLiveTurnCollapsesIntoItsDatedRow(): void
    {
        $folded = KanvasHistoryTrimmer::fold([
            new UserMessage('Ana (@ana) · Mon 2026-11-30 15:42: which ones?'),
            new UserMessage('Ana (@ana): which ones?'),
        ]);

        $this->assertCount(1, $folded);
        $this->assertSame('Ana (@ana) · Mon 2026-11-30 15:42: which ones?', (string) $folded[0]->getContent());
    }

    public function testEmptyIncomingKeepsExisting(): void
    {
        $this->assertSame('Hi Max', $this->coalesce('Hi Max', ''));
        $this->assertSame('Hi Max', $this->coalesce('', 'Hi Max'));
    }
}
