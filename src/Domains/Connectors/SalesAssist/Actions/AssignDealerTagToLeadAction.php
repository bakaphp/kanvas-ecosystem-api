<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Actions;

use Baka\Support\Str;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Guild\Leads\Actions\RecordLeadNoteAction;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * One company account can hold several rooftops, and a tag is the only way to tell which
 * rooftop a lead belongs to. The company config `lead-dealer-tags` lists them:
 *
 *   [{"tag": "Store North", "stock_prefixes": ["N"]}, ...]
 *
 * Each salesperson carries their rooftop's tag in the user setting `lead-dealer-tag` (a string, or a
 * list for someone who covers several). The lead owner's tag wins over the vehicle of interest's
 * stock number. An owner who is in no team falls back to the vehicle, so a lead handled by
 * someone outside the rooftops still lands somewhere.
 *
 * The activity runs on every lead update, so the trigger that assigned the tag is recorded on the
 * lead: an owner-assigned tag is final and later runs skip, while a vehicle-assigned tag can still
 * be replaced by an owner match (the owner supersedes the vehicle) or by a new vehicle's stock
 * number. Only one rooftop tag is kept.
 *
 * A person can overrule both through assignManually(): they know which store is working the
 * customer when the rules cannot. That choice is final as well, until a person changes it again.
 *
 * The owner and stock number each run saw are recorded too, because the activity runs queued after
 * the save: the model's own change tracking is gone by then, and many paths (agent tools, CRM
 * pulls) reassign owners or rewrite the vehicle without firing the update workflow at all. A tagged
 * lead whose owner and stock number both match the recorded ones skips before any lookup.
 */
class AssignDealerTagToLeadAction
{
    public const string TRIGGER_OWNER = 'lead_owner';
    public const string TRIGGER_VEHICLE = 'vehicle_of_interest';
    public const string TRIGGER_MANUAL = 'manual';

    public function __construct(
        private readonly Lead $lead,
    ) {
    }

    /**
     * @return array{tag: ?string, trigger: ?string, skipped: bool}
     */
    public function execute(): array
    {
        // Two queued runs for one lead (the create and the update right behind it) would both see
        // an untagged lead and both announce the rooftop.
        return Cache::lock('lead-dealer-tag:' . $this->lead->getId(), 30)->block(10, fn (): array => $this->assign());
    }

    /**
     * @return array{tag: ?string, trigger: ?string, skipped: bool}
     */
    private function assign(): array
    {
        $previousTrigger = $this->lead->get(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value);

        if (in_array($previousTrigger, [self::TRIGGER_OWNER, self::TRIGGER_MANUAL], true)) {
            return ['tag' => null, 'trigger' => $previousTrigger, 'skipped' => true];
        }

        $ownerId = (int) $this->lead->leads_owner_id;
        $stockNumber = $this->stockNumber();
        $ownerChanged = $ownerId !== (int) $this->lead->get(LeadCustomFieldEnum::DEALER_TAG_OWNER_ID->value);
        $stockChanged = $stockNumber !== (string) $this->lead->get(LeadCustomFieldEnum::DEALER_TAG_STOCK_NUMBER->value);

        if ($previousTrigger !== null && ! $ownerChanged && ! $stockChanged) {
            return ['tag' => null, 'trigger' => $previousTrigger, 'skipped' => true];
        }

        $rules = self::rulesFor($this->lead->company);
        $stockMayDecide = $previousTrigger === null || $stockChanged;

        [$tag, $trigger] = $this->matchByOwner($rules)
            ?? ($stockMayDecide ? $this->matchByStockNumber($rules, $stockNumber) : null)
            ?? [null, null];

        if ($tag === null) {
            if ($previousTrigger !== null) {
                $this->rememberSeen($ownerId, $stockNumber);
            }

            return ['tag' => null, 'trigger' => $previousTrigger, 'skipped' => $previousTrigger !== null];
        }

        $this->apply(
            $rules,
            $tag,
            $trigger,
            $previousTrigger,
            $ownerId,
            $stockNumber
        );

        return ['tag' => $tag, 'trigger' => $trigger, 'skipped' => false];
    }

    /**
     * @return array{tag: string, previous: ?string}|null  null when the company has no such rooftop
     */
    public function assignManually(string $requested): ?array
    {
        return Cache::lock('lead-dealer-tag:' . $this->lead->getId(), 30)->block(10, function () use ($requested): ?array {
            $rules = self::rulesFor($this->lead->company);
            $tag = array_find(
                array_column($rules, 'tag'),
                fn (string $configured): bool => Str::lowerTrim($configured) === Str::lowerTrim($requested)
            );

            if ($tag === null) {
                return null;
            }

            $previous = self::lotOf($this->lead);

            // Naming the lot the lead already has changes nothing, the rules included: pinning it
            // here would stop them for good with no note to say why.
            if ($previous === $tag) {
                return ['tag' => $tag, 'previous' => $previous];
            }

            $this->apply(
                $rules,
                $tag,
                self::TRIGGER_MANUAL,
                $this->lead->get(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value),
                (int) $this->lead->leads_owner_id,
                $this->stockNumber()
            );

            return ['tag' => $tag, 'previous' => $previous];
        });
    }

    /**
     * The owner and stock number are the ones the tag was decided on, not read again: a vehicle
     * rewritten meanwhile must still look new to the next run.
     *
     * @param  array<int, array{tag: string, stock_prefixes: string[]}>  $rules
     */
    private function apply(
        array $rules,
        string $tag,
        string $trigger,
        ?string $previousTrigger,
        int $ownerId,
        string $stockNumber
    ): void {
        $heldTags = $this->lead->tags()->whereIn('name', array_column($rules, 'tag'))->pluck('name')->all();
        $otherTags = array_values(array_diff(array_column($rules, 'tag'), [$tag]));
        if ($otherTags !== []) {
            $this->lead->removeTags($otherTags);
        }

        $this->lead->addTag($tag);
        // Before the trigger and the seen values: those are what make later runs skip, so a run cut
        // short here is picked up again by the next one instead of losing the note.
        $this->recordLotNote($tag, $heldTags, $previousTrigger);
        $this->lead->set(LeadCustomFieldEnum::DEALER_TAG_TRIGGER->value, $trigger);
        $this->rememberSeen($ownerId, $stockNumber);
    }

    /**
     * The rooftop tags this company configures — the ones only this action may set.
     *
     * @return list<string>
     */
    public static function dealerTags(Companies $company): array
    {
        return array_column(self::rulesFor($company), 'tag');
    }

    /**
     * The rooftop a lead belongs to, read off its tags. Null for a company with a single rooftop
     * and for a lead no rule has matched yet.
     */
    public static function lotOf(Lead $lead): ?string
    {
        $dealerTags = self::dealerTags($lead->company);

        if ($dealerTags === []) {
            return null;
        }

        $held = $lead->tags()->whereIn('name', $dealerTags)->pluck('name')->all();

        // A lead left with two rooftop tags (edited by hand before they were protected) reads the
        // same on every turn: the first one in the company's own list.
        return array_find($dealerTags, fn (string $tag): bool => in_array($tag, $held, true));
    }

    /**
     * @return array<int, array{tag: string, stock_prefixes: string[]}>
     */
    private static function rulesFor(Companies $company): array
    {
        $configured = Str::jsonToArray($company->get(ConfigurationEnum::LEAD_DEALER_TAGS->value));

        if (! is_array($configured)) {
            return [];
        }

        $rules = [];
        foreach ($configured as $rule) {
            $tag = is_array($rule) ? Str::trimToNull((string) ($rule['tag'] ?? '')) : null;
            if ($tag === null) {
                continue;
            }

            $rules[] = [
                'tag' => $tag,
                'stock_prefixes' => array_values(array_filter(
                    array_map(
                        fn ($prefix) => strtoupper(trim((string) $prefix)),
                        (array) ($rule['stock_prefixes'] ?? [])
                    ),
                    fn (string $prefix) => $prefix !== ''
                )),
            ];
        }

        return $rules;
    }

    private function matchByOwner(array $rules): ?array
    {
        $owner = $this->lead->owner;
        if (! $owner) {
            return null;
        }

        $ownerTags = (array) Str::jsonToArray($owner->get(ConfigurationEnum::USER_DEALER_TAG->value) ?? []);
        $ownerTags = array_map(fn ($tag) => Str::lowerTrim((string) $tag), $ownerTags);

        foreach ($rules as $rule) {
            if (in_array(Str::lowerTrim($rule['tag']), $ownerTags, true)) {
                return [$rule['tag'], self::TRIGGER_OWNER];
            }
        }

        return null;
    }

    private function matchByStockNumber(array $rules, string $stockNumber): ?array
    {
        if ($stockNumber === '') {
            return null;
        }

        foreach ($rules as $rule) {
            foreach ($rule['stock_prefixes'] as $prefix) {
                if (str_starts_with($stockNumber, $prefix)) {
                    return [$rule['tag'], self::TRIGGER_VEHICLE];
                }
            }
        }

        return null;
    }

    private function stockNumber(): string
    {
        $vehicle = (array) ($this->lead->get(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value) ?? []);

        return strtoupper(trim(
            (string) ($vehicle['stockNumber'] ?? $vehicle['stock_number'] ?? $vehicle['stock'] ?? '')
        ));
    }

    /**
     * A new stock number often lands in the rooftop the lead already has, and the tag is written
     * again all the same. Only a first assignment or a move to another rooftop is worth a note, so
     * the rooftop last announced is kept on the lead. A lead tagged before the note existed has
     * none: its current rooftop is taken as announced.
     *
     * @param  list<string>  $heldTags  rooftop tags the lead carried before this run
     */
    private function recordLotNote(string $tag, array $heldTags, ?string $previousTrigger): void
    {
        $noted = Str::trimToNull((string) $this->lead->get(LeadCustomFieldEnum::DEALER_TAG_NOTED->value));
        $isSame = fn (string $other): bool => Str::lowerTrim($other) === Str::lowerTrim($tag);

        if ($noted !== null && $isSame($noted)) {
            return;
        }

        $otherHeld = array_values(array_filter($heldTags, fn (string $held): bool => ! $isSame($held)));
        $taggedBeforeNotes = $noted === null && $previousTrigger !== null && $heldTags !== [] && $otherHeld === [];

        if (! $taggedBeforeNotes) {
            $previous = $noted ?? ($otherHeld[0] ?? null);
            $note = new RecordLeadNoteAction($this->lead)->recordAiControl(
                $previous === null ? 'Lot Assigned: ' . $tag : 'Lot Changed: ' . $previous . ' → ' . $tag
            );

            if ($note === null) {
                return;
            }
        }

        $this->lead->set(LeadCustomFieldEnum::DEALER_TAG_NOTED->value, $tag);
    }

    private function rememberSeen(int $ownerId, string $stockNumber): void
    {
        $this->lead->set(LeadCustomFieldEnum::DEALER_TAG_OWNER_ID->value, $ownerId);
        $this->lead->set(LeadCustomFieldEnum::DEALER_TAG_STOCK_NUMBER->value, $stockNumber);
    }
}
