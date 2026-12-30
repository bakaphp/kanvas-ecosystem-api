<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\AgentRuntime\Harness\Support;

use Illuminate\Support\Sleep;
use Kanvas\Intelligence\AgentRuntime\Harness\Contracts\AgentHarness;
use Kanvas\Intelligence\AgentRuntime\Harness\DataTransferObject\HarnessTick;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;

/**
 * One last question to a run that is ending, while its context is still live.
 */
final readonly class ClosingQuestion
{
    private const int READS = 12;
    private const int READ_SECONDS = 5;

    public function __construct(
        private AgentHarness $harness,
        private AgentTaskSession $session,
    ) {
    }

    /**
     * Reads until the answer's own turn closes, for a minute at most: a fixed wait loses a report that takes a
     * second longer.
     *
     * @param int $turnsBefore turns that close without being the answer
     */
    public function ask(string $question, int $turnsBefore): HarnessTick
    {
        $this->harness->ask($this->session, $question);

        for ($read = 0; $read < self::READS; $read++) {
            Sleep::for(self::READ_SECONDS)->seconds();
            $tick = $this->harness->poll($this->session);

            if ($tick->closedTurns > $turnsBefore) {
                break;
            }
        }

        return $tick;
    }
}
