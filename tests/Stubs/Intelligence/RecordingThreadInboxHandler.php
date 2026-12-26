<?php

declare(strict_types=1);

namespace Tests\Stubs\Intelligence;

use Closure;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\AnswersThreadInbox;
use Override;

/** Records the text of each turn it is asked to run, then runs whatever the test put in $during. */
class RecordingThreadInboxHandler implements AnswersThreadInbox
{
    /** @var list<list<string>> */
    public static array $turns = [];

    public static ?Closure $during = null;

    #[Override]
    public function answer(Apps $app, array $messages, bool $yieldsToRunningTurn): array
    {
        self::$turns[] = array_column($messages, 'text');

        if (self::$during !== null) {
            (self::$during)($yieldsToRunningTurn);
        }

        return ['turn' => count(self::$turns)];
    }
}
