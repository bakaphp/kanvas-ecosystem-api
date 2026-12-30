<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Handoffs\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Kanvas\Guild\Leads\Handoffs\DataTransferObject\Handoff as HandoffData;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffStageKindEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUrgencyEnum;
use Kanvas\Guild\Leads\Handoffs\Enums\HandoffUserRoleEnum;
use Kanvas\Guild\Leads\Handoffs\Models\Handoff;
use Kanvas\Guild\Leads\Handoffs\Models\HandoffPipeline;
use Kanvas\Guild\Leads\Handoffs\Models\HandoffUser;
use Kanvas\Guild\Leads\Handoffs\Services\HandoffDeadlineService;
use Kanvas\Social\Follows\Repositories\UsersFollowsRepository;
use Kanvas\Users\Models\Users;
use LogicException;

/**
 * Opens the handoff a lead needs, or, when the lead already has one open, reminds the people on it:
 * a lead never has two handoffs waiting at once.
 */
class OpenHandoffAction
{
    public const string REMINDED_EVENT = 'lead.handoff.reminded';

    /** What `need` holds. An agent writes it freely, and one too long must not cost the handoff. */
    public const int NEED_CHARS = 64;

    public function __construct(
        protected readonly HandoffData $data,
    ) {
    }

    public function execute(): Handoff
    {
        $lead = $this->data->lead;
        $open = Handoff::openFor($lead);

        if ($open !== null) {
            return $this->remind($open);
        }

        $pipeline = HandoffPipeline::default();
        [$urgency, $dueAt] = $this->deadline();

        try {
            // Together: an open handoff with nobody on it is one nobody can answer.
            return $lead->getConnection()->transaction(function () use (
                $lead,
                $pipeline,
                $urgency,
                $dueAt
            ): Handoff {
                $handoff = Handoff::query()->create([
                    'apps_id' => $lead->apps_id,
                    'companies_id' => $lead->companies_id,
                    'users_id' => $this->data->owner->getId(),
                    'leads_id' => $lead->getKey(),
                    'message_id' => $this->data->message?->getId(),
                    'handoff_pipeline_id' => $pipeline->getKey(),
                    'handoff_pipeline_stage_id' => $pipeline->stageOf(HandoffStageKindEnum::GENERATED)->getKey(),
                    'handoff_type' => $this->data->handoffType,
                    'need' => $this->data->need === null ? null : mb_substr($this->data->need, 0, self::NEED_CHARS),
                    'urgency' => $urgency->value,
                    'due_at' => $dueAt,
                    'initial_urgency' => $urgency->value,
                    'initial_due_at' => $dueAt,
                    'summary' => $this->data->summary,
                    'generated_by_agent_id' => $this->data->generatedBy?->getId(),
                    'open_key' => Handoff::openKey($lead),
                ]);

                $this->involve($handoff);

                return $handoff;
            });
        } catch (UniqueConstraintViolationException) {
            // Another worker opened it between the read and the insert.
            return $this->remind(Handoff::openFor($lead) ?? throw new LogicException(
                'The open handoff of lead ' . $lead->getKey() . ' could not be read back.'
            ));
        }
    }

    private function remind(Handoff $handoff): Handoff
    {
        $now = now();

        [$urgency, $dueAt] = $this->deadline();

        // Read again under a lock: two requests at once must not lose a reminder, nor one of them
        // put back a deadline the other had just brought closer.
        $stillOpen = $handoff->getConnection()->transaction(function () use ($handoff, $urgency, $dueAt, $now): bool {
            if (! $handoff->refreshForUpdate()->isOpen()) {
                return false;
            }

            // A new request can only bring the deadline closer: it never buys the seller more time.
            if ($handoff->due_at === null || $dueAt->lessThan($handoff->due_at)) {
                $handoff->urgency = $urgency;
                $handoff->due_at = $dueAt;
            }

            $handoff->reminders_count++;
            $handoff->last_reminded_at = $now;
            $handoff->saveOrFail();

            return true;
        });

        // Someone closed it after it was read: this request is a new handoff, not a reminder.
        if (! $stillOpen) {
            return $this->execute();
        }

        $this->involve($handoff);

        HandoffUser::query()
            ->where('handoff_id', $handoff->getKey())
            ->whereIn('users_id', $this->notifiedIds())
            ->update(['last_reminded_at' => $now]);

        $this->data->lead->emitLedgerEvent(self::REMINDED_EVENT, payload: [
            'handoff_id' => $handoff->getKey(),
            'reminders_count' => $handoff->reminders_count,
            'reminded_user_ids' => $this->notifiedIds(),
        ]);

        return $handoff;
    }

    /**
     * @return array{0: HandoffUrgencyEnum, 1: CarbonImmutable}
     */
    private function deadline(): array
    {
        return HandoffDeadlineService::for($this->data->lead, $this->data->urgency, $this->data->scheduledFor);
    }

    /**
     * The owner, the managers that were notified and whoever follows the lead. Someone already on the
     * handoff keeps their row, and the answer they gave.
     */
    private function involve(Handoff $handoff): void
    {
        $notifiedIds = $this->notifiedIds();
        $people = collect([[$this->data->owner, HandoffUserRoleEnum::OWNER]])
            ->concat($this->data->managers->map(fn (Users $user): array => [$user, HandoffUserRoleEnum::MANAGER]))
            ->concat($this->followers()->map(fn (Users $user): array => [$user, HandoffUserRoleEnum::FOLLOWER]))
            ->unique(fn (array $entry): int => (int) $entry[0]->getId());

        foreach ($people as [$user, $role]) {
            $row = HandoffUser::query()->firstOrCreate(
                ['handoff_id' => $handoff->getKey(), 'users_id' => $user->getId()],
                ['role' => $role->value]
            );

            // Someone who followed the lead and is now one of its managers must get the overdue alert.
            if ($role === HandoffUserRoleEnum::MANAGER && $row->role === HandoffUserRoleEnum::FOLLOWER) {
                $row->role = $role;
            }

            if ($row->notified_at === null && in_array((int) $user->getId(), $notifiedIds, true)) {
                $row->notified_at = now();
            }

            if ($row->isDirty()) {
                $row->saveOrFail();
            }
        }
    }

    /**
     * @return Collection<int, Users>
     */
    private function followers(): Collection
    {
        return UsersFollowsRepository::getEntityFollowersBuilder($this->data->lead, $this->data->lead->app)
            ->select('users.*')
            ->get()
            ->toBase();
    }

    /**
     * @return list<int>
     */
    private function notifiedIds(): array
    {
        return $this->data->notified->map(fn (Users $user): int => (int) $user->getId())->values()->all();
    }
}
