<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Closure;
use NeuronAI\Providers\AIProviderInterface;
use Override;
use Tests\Stubs\Intelligence\Tools\CallbackTool;

/**
 * Calls one tool and then answers. $whileWorking runs inside the tool: the moment a person writes again or
 * presses Stop. Static, because the turn under test builds its own handler.
 */
class WorkingNeuronAgentStub extends TranscriptNeuronAgentStub
{
    public static ?Closure $whileWorking = null;

    public static int $toolRuns = 0;

    public static ?ScriptedToolCallNeuronProvider $scripted = null;

    public static function reset(?Closure $whileWorking = null): void
    {
        self::$whileWorking = $whileWorking;
        self::$toolRuns = 0;
        self::$scripted = null;
    }

    #[Override]
    protected function provider(): AIProviderInterface
    {
        return self::$scripted ??= new ScriptedToolCallNeuronProvider('do_work');
    }

    #[Override]
    protected function tools(): array
    {
        return [
            new CallbackTool('do_work', 'Do the work.', function (): string {
                self::$toolRuns++;

                if (self::$whileWorking !== null) {
                    (self::$whileWorking)();
                }

                return 'work done';
            }),
        ];
    }
}
