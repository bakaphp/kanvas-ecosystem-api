<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Ledger\Actions;

use Baka\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Intelligence\Agents\Actions\Classification\ClassifyContentAction;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Classification\ClassifierAgent;
use Kanvas\NervousSystem\Ledger\Contracts\ProvidesLedgerWakeContext;
use Kanvas\NervousSystem\Ledger\Models\Event;

/**
 * Has a classifier agent decide on the record a ledger event is about. It only returns the answer:
 * nothing is sent, changed or notified here.
 */
class EvaluateLedgerEventAction
{
    public function __construct(
        protected readonly Agent $agent,
        protected readonly Event $event,
        protected readonly ?string $instruction = null,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when this agent or this record cannot be evaluated: an
     *                                   agent of another type, an event about no record, or a record
     *                                   that has nothing to say for itself
     */
    public function execute(): ?array
    {
        if (! is_a((string) $this->agent->type?->handler, ClassifierAgent::class, true)) {
            return null;
        }

        $record = $this->record();

        if ($record === null) {
            return null;
        }

        $context = $record->ledgerWakeContext($this->event);
        $instruction = Str::trimToNull($this->instruction);

        if ($instruction !== null) {
            $context = ['instruction' => $instruction, ...$context];
        }

        $user = $this->agent->user ?? $this->agent->company->getAiAgentUserOrFail();

        return new ClassifyContentAction($this->agent, $user)
            ->execute((string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function record(): ?ProvidesLedgerWakeContext
    {
        $class = (string) $this->event->source_entity_type;

        if ($this->event->source_entity_id === null
            || ! is_a($class, Model::class, true)
            || ! is_a($class, ProvidesLedgerWakeContext::class, true)) {
            return null;
        }

        /** @var (Model&ProvidesLedgerWakeContext)|null $record */
        $record = $class::query()
            ->where('apps_id', $this->event->apps_id)
            ->where('companies_id', $this->event->companies_id)
            ->find($this->event->source_entity_id);

        // A deleted record's conversation is nobody's to read again.
        return $record !== null && ! ($record->is_deleted ?? false) ? $record : null;
    }
}
