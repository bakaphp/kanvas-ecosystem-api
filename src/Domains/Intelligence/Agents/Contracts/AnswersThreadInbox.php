<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Contracts;

use Kanvas\Apps\Models\Apps;

/**
 * Runs one agent turn over the messages that waited together on a thread. Built by name from a queued
 * job, so an implementation takes no constructor arguments.
 */
interface AnswersThreadInbox
{
    /**
     * @param non-empty-list<array<string, mixed>> $messages what the surface put in the inbox, oldest first
     * @param bool $yieldsToRunningTurn let RunInFlightException out, so the messages go back to waiting
     *
     * @return array<string, mixed>
     */
    public function answer(Apps $app, array $messages, bool $yieldsToRunningTurn): array;
}
