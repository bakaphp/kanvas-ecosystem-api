<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Contracts;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\DataTransferObject\InboundPrompt;
use Kanvas\Intelligence\Agents\Services\RunningTurnInboxService;

/**
 * Runs one agent turn over the messages that waited together on a thread. Built by name from a queued
 * job, so an implementation takes no constructor arguments.
 */
interface AnswersThreadInbox
{
    /**
     * @param non-empty-list<array<string, mixed>> $messages what the surface put in the inbox, oldest first
     * @param bool $yieldsToRunningTurn let RunInFlightException out, so the messages go back to waiting
     * @param RunningTurnInboxService $inbox what the same person writes while this turn runs
     *
     * @return array<string, mixed>
     */
    public function answer(
        Apps $app,
        array $messages,
        bool $yieldsToRunningTurn,
        RunningTurnInboxService $inbox
    ): array;

    /**
     * What those messages ask, as the model reads it.
     *
     * @param non-empty-list<array<string, mixed>> $messages
     */
    public function promptFrom(Apps $app, array $messages): InboundPrompt;
}
