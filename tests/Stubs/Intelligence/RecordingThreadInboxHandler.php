<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Closure;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;
use Override;
use RuntimeException;

/** Records the text of each turn it is asked to run, then runs whatever the test put in $during. */
class RecordingThreadInboxHandler implements AnswersThreadInbox
{
    /** @var list<list<string>> */
    public static array $turns = [];

    public static ?Closure $during = null;

    public static bool $cannotRead = false;

    #[Override]
    public function answer(
        Apps $app,
        array $messages,
        bool $yieldsToRunningTurn,
        RunningTurnInboxService $inbox
    ): array {
        self::$turns[] = array_column($messages, 'text');

        if (self::$during !== null) {
            (self::$during)($yieldsToRunningTurn, $inbox);
        }

        return ['turn' => count(self::$turns)];
    }

    #[Override]
    public function promptFrom(Apps $app, array $messages): InboundPrompt
    {
        if (self::$cannotRead) {
            throw new RuntimeException('The database is away');
        }

        return new InboundPrompt(implode("\n\n", array_column($messages, 'text')));
    }
}
