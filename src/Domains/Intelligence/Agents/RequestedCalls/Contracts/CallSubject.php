<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\RequestedCalls\Contracts;

use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Enums\ConfigurationEnum;

/**
 * What a requested call is about, when it is about a record (an invoice, later an appointment or a
 * quote). A call needs none: the requester's reason is enough. A subject adds its own checks, facts
 * for the calling agent's brief, the agent that usually makes these calls, and the people it can be
 * placed to when the requester names nobody.
 */
interface CallSubject
{
    /**
     * `{type, id}`, stored with the request so the outcome can find the record again.
     *
     * @return array{type: string, id: int}
     */
    public function reference(): array;

    /**
     * Why this record can't be called about now (already paid, ...), in words the agent can say;
     * null when it can.
     */
    public function refusal(): ?string;

    /**
     * Facts for the brief, also sent as `{{placeholders}}` (invoice_number, balance_due, ...).
     *
     * @return array<string, string>
     */
    public function facts(): array;

    /**
     * The company setting that names the agent for these calls, or null for the company default.
     */
    public function defaultAgentSetting(): ?ConfigurationEnum;

    /**
     * The people this record can be called about with, for a request that names nobody.
     *
     * @return list<People>
     */
    public function people(): array;

    /**
     * Keep the call's outcome on the record (an invoice note), once per call.
     */
    public function recordOutcome(string $note): void;
}
