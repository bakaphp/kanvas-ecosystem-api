<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\SingleActiveLead\Actions;

use Baka\Support\Str;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Guild\Customers\Actions\RecordPeopleNoteAction;
use Kanvas\Guild\Customers\Events\PeopleUpdateEvent;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Services\ConsentGuard;
use Kanvas\Guild\Leads\Actions\Timeline\WriteLeadEventMessageAction;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadTimelineEventEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\SingleActiveLead\AiSettingsStamp;
use Kanvas\Guild\Leads\SingleActiveLead\CurrentLead;
use Kanvas\Guild\Leads\SingleActiveLead\Enums\LeadContextEnum;
use Kanvas\Guild\Leads\SingleActiveLead\Jobs\ReconcilePeopleActiveLeadsJob;
use Kanvas\Guild\Leads\SingleActiveLead\PeopleAiSettings;
use Kanvas\Guild\Leads\SingleActiveLead\Services\CurrentLeadResolver;
use Kanvas\Guild\Leads\SingleActiveLead\Services\LeadStatusSources;
use Kanvas\Guild\Leads\SingleActiveLead\SingleActiveLead;
use Kanvas\Intelligence\FollowUp\Enums\FollowUpValueEnum;
use Kanvas\Intelligence\Services\LeadConfigurationService;
use Throwable;

/**
 * The one check behind "the defaults apply when the current lead changes or closes, and at no other
 * time": the current lead and its situation are compared with the stamp, and only a difference
 * resets the person's settings. Cheap when nothing changed, so it runs on every lead change and
 * before every reply. A person seen for the first time adopts what their lead carries today. A
 * person who asked not to be contacted keeps the Off their stop request pinned through any change.
 */
final class SyncPeopleLeadSettingsAction
{
    public function __construct(
        private readonly People $people,
    ) {
    }

    /**
     * People being synced in this process. A sync that saves a lead (a promotion) fires the lead
     * observer, which asks for a sync of the same person: that one reads without writing, rather
     * than waiting on a lock its own caller holds.
     *
     * @var array<int, true>
     */
    private static array $syncing = [];

    /**
     * @param Closure(CurrentLead): void|null $then runs under the same lock, so no other sync can reset
     *                                            the settings between this one and a choice built on it
     */
    public function execute(?Closure $then = null): ?CurrentLead
    {
        if (! SingleActiveLead::isEnabledFor($this->people)) {
            return null;
        }

        $id = $this->people->getId();

        if (isset(self::$syncing[$id])) {
            return $this->finish(new CurrentLeadResolver()->resolve($this->people), $then);
        }

        $lock = Cache::lock('single-active-lead-sync-' . $id, 30);

        try {
            $lock->block(10);
        } catch (LockTimeoutException $e) {
            // Reads can fall back to the current lead. A manual choice requires the lock.
            if ($then !== null) {
                throw $e;
            }

            return new CurrentLeadResolver()->resolve($this->people);
        }

        self::$syncing[$id] = true;

        try {
            return $this->finish($this->sync(), $then);
        } finally {
            unset(self::$syncing[$id]);
            $lock->release();
        }
    }

    private function finish(CurrentLead $current, ?Closure $then): CurrentLead
    {
        if ($then !== null) {
            $then($current);
        }

        return $current;
    }

    private function sync(): CurrentLead
    {
        $resolver = new CurrentLeadResolver();
        $current = $resolver->resolve($this->people);

        if ($this->promoteHeldLead($current)) {
            $current = $resolver->resolve($this->people);
        }

        $settings = new PeopleAiSettings($this->people);
        $previous = AiSettingsStamp::of($this->people);
        $stamp = $previous;

        $doNotContact = ConsentGuard::isDoNotContact($this->people);

        if ($previous === null) {
            match (true) {
                $doNotContact => null,
                $current->lead === null && ($settings->aiMode() !== null || $settings->isManual()) => null,
                $current->lead !== null && PeopleAiSettings::leadCarriesSettings($current->lead)
                    => $settings->adoptFrom($current->lead),
                default => $settings->applyDefaults(...$this->defaultsFor($current)),
            };
            $stamp = AiSettingsStamp::for($current);
        } elseif (! $previous->isFor($current)) {
            if (! $doNotContact) {
                $this->reset($current, $previous, $settings);
            }
            $stamp = AiSettingsStamp::for($current)->withHeld($previous->heldLeadIds);
        }

        $stamp = $this->announceHeld($current, $stamp, quietly: $previous === null);
        if ($stamp != $previous) {
            $stamp->save($this->people);
        }
        $settings->mirrorOnto($current);

        return $current;
    }

    /**
     * Apps with no CRM hold a second submission as Duplicate; when the current lead closes, the
     * newest one takes over. A lead a CRM manages is never promoted here: the CRM decides.
     */
    private function promoteHeldLead(CurrentLead $current): bool
    {
        $held = $current->held->first();

        if (! $current->context->isClosed() || $held === null || LeadStatusSources::for($held) !== null) {
            return false;
        }

        new PromoteHeldLeadAction($held, $current->lead)->execute();

        return true;
    }

    private function reset(CurrentLead $current, AiSettingsStamp $previous, PeopleAiSettings $settings): void
    {
        $before = $settings->snapshot();
        [$aiMode, $followUp] = $this->defaultsFor($current);
        $settings->applyDefaults($aiMode, $followUp);

        $after = [
            'ai_mode' => $settings->aiMode(),
            'follow_up' => $settings->followUp(),
            'context' => $current->context->value,
        ];

        $this->recordReset(
            $current,
            $previous,
            $before,
            $after
        );
        PeopleUpdateEvent::dispatch($this->people);
    }

    /**
     * @return array{0: string|null, 1: FollowUpValueEnum|null}
     */
    private function defaultsFor(CurrentLead $current): array
    {
        $lead = $current->lead;

        if ($lead === null) {
            $key = ConfigurationEnum::NO_LEAD_AI_MODE->value;
            $mode = $this->people->company?->get($key) ?? $this->people->app?->get($key);

            return [$mode === null ? null : (string) $mode, null];
        }

        $configService = new LeadConfigurationService();
        $followUpKey = match ($current->context) {
            LeadContextEnum::CLOSED_SOLD => $configService->getFollowUpClosedSoldDefaultKey($lead),
            LeadContextEnum::CLOSED_NOT_SOLD => $configService->getFollowUpClosedNotSoldDefaultKey($lead),
            default => $configService->getFollowUpActiveDefaultKey($lead),
        };

        return [
            $configService->closedAiModeDefault($lead)
                ?? $configService->defaultAiMode($lead, $configService->isWithinWorkingHours($lead->company)),
            $configService->defaultFollowUp($lead, $followUpKey),
        ];
    }

    /**
     * Best effort: the settings are already reset, and the event and note only tell the story. A
     * reset back to no lead is filed on the lead the person just left.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function recordReset(
        CurrentLead $current,
        AiSettingsStamp $previous,
        array $before,
        array $after
    ): void {
        $type = $current->lead?->type?->name;
        $what = $current->context->label() . ($type ? ' (' . $type . ')' : '');
        $note = sprintf(
            "AI settings reset to the dealer's defaults for %s: mode %s, follow-up %s. "
            . 'Before: mode %s%s, follow-up %s.',
            $what,
            $after['ai_mode'] ?? 'default',
            $this->onOff($after['follow_up']),
            $before['ai_mode'] ?? 'default',
            $before['was_manual'] ? ' (set by a rep)' : '',
            $this->onOff($before['follow_up']),
        );

        try {
            $lead = $current->lead ?? $previous->lead($this->people);

            if ($lead !== null) {
                new WriteLeadEventMessageAction(
                    lead: $lead,
                    event: LeadTimelineEventEnum::SETTINGS_RESET,
                    payload: [
                        'before' => $before,
                        'after' => $after,
                    ],
                    onlyFor: $this->people,
                )->execute();
            }

            new RecordPeopleNoteAction($this->people)->recordAiControl($note);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Each held lead is announced once. One a CRM manages sends the CRM a question: which lead stays
     * open. A person seen for the first time (the switch was just turned on) gets the question but no
     * events or notes: nothing happened to them, the switch did.
     */
    private function announceHeld(CurrentLead $current, AiSettingsStamp $stamp, bool $quietly): AiSettingsStamp
    {
        $heldIds = $current->held->map(fn (Lead $lead): int => $lead->getId())->values()->all();
        $newlyHeld = $current->held->reject(
            fn (Lead $lead): bool => in_array($lead->getId(), $stamp->heldLeadIds, true)
        );

        if ($newlyHeld->isEmpty() || $current->lead === null) {
            return $stamp->withHeld($heldIds);
        }

        $asksCrm = false;

        foreach ($newlyHeld as $held) {
            $managedByCrm = LeadStatusSources::for($held) !== null;
            $asksCrm = $asksCrm || $managedByCrm;

            if ($quietly) {
                continue;
            }

            try {
                new WriteLeadEventMessageAction($held, LeadTimelineEventEnum::HELD)->execute();
                new RecordPeopleNoteAction($this->people)->recordAiControl(sprintf(
                    '%s already has an active lead (%s%s). %s waits until %s.',
                    Str::trimToNull($this->people->firstname) ?? 'The customer',
                    $current->lead->title,
                    $current->lead->type?->name ? ', ' . $current->lead->type->name : '',
                    $held->title,
                    $managedByCrm ? 'the CRM settles which one stays active' : 'the current lead closes',
                ));
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($asksCrm && $this->people->app !== null) {
            ReconcilePeopleActiveLeadsJob::dispatch($this->people->app, $this->people);
        }

        return $stamp->withHeld($heldIds);
    }

    private function onOff(?bool $value): string
    {
        return match ($value) {
            true => 'on',
            false => 'off',
            null => 'default',
        };
    }
}
