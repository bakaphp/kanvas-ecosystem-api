<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Closure;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\ProviderResponse;
use Override;

/**
 * Answers each turn with the next line of a script, and keeps what it was asked. The last line
 * repeats, so a test that scripts one answer gets it on every turn.
 */
class ScriptedNeuronProvider extends FakeNeuronProvider
{
    /** @var list<string> */
    public static array $answers = [];

    /** @var list<string> the text of the last message of every turn, in order */
    public static array $asked = [];

    /** Runs as a turn starts, with its position (0 is the first): what another process does meanwhile. */
    public static ?Closure $whileAnswering = null;

    /**
     * @param list<string> $answers
     */
    public static function script(array $answers, ?Closure $whileAnswering = null): void
    {
        self::$answers = $answers;
        self::$asked = [];
        self::$whileAnswering = $whileAnswering;
    }

    #[Override]
    public function chat(Message ...$messages): ProviderResponse
    {
        self::$lastMessages = $messages;
        self::$asked[] = (string) end($messages)->getContent();

        if (self::$whileAnswering !== null) {
            (self::$whileAnswering)(count(self::$asked) - 1);
        }

        $answer = count(self::$answers) > 1 ? array_shift(self::$answers) : (self::$answers[0] ?? $this->response);

        return $this->respond(new AssistantMessage($answer));
    }
}
