<?php

declare(strict_types=1);

namespace App\Console\Commands\Guild;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Kanvas\Guild\Campaigns\Enums\RecipientTypeEnum;

class BackfillCampaignRecipientTypesCommand extends Command
{
    protected $signature = 'kanvas:backfill-campaign-recipient-types
                            {--chunk=5000 : Rows per chunk}
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Fill recipient_type and recipient_id on existing campaign recipients, and the type of people-only campaigns';

    public function handle(): int
    {
        $crm = DB::connection('crm');
        $dryRun = (bool) $this->option('dry-run');

        $renumbered = $this->renumberCollisions($crm, $dryRun);
        $this->info(
            ($dryRun ? 'Colliding recipient rows that would get a new attempt: ' : 'Colliding recipient rows renumbered: ')
            . $renumbered
        );

        if ($dryRun) {
            $this->info('Recipients without a type: ' . $this->pendingRecipients($crm)->count());
            $this->info('People-only campaigns that would flip: ' . $this->peopleOnlyCampaigns($crm)->count());

            return self::SUCCESS;
        }

        $this->backfillRecipients($crm, max(1, (int) $this->option('chunk')));
        $this->info('People campaigns updated: ' . $this->peopleOnlyCampaigns($crm)->update([
            'recipient_type' => RecipientTypeEnum::PEOPLE->value,
        ]));

        return self::SUCCESS;
    }

    private function renumberCollisions(Connection $crm, bool $dryRun): int
    {
        $renumbered = 0;
        foreach ($this->legacyKinds() as [$type, $column, $legacyScope]) {
            $groups = $this->collidingGroups(
                $crm,
                $type,
                $column,
                $legacyScope
            );

            foreach ($groups as $group) {
                $plan = $this->attemptPlan(
                    $crm,
                    $type,
                    $column,
                    $legacyScope,
                    $group
                );
                $renumbered += count($plan);

                if (! $dryRun) {
                    foreach ($plan as $id => $attempt) {
                        $crm->table('lead_campaign_recipients')->where('id', $id)->update(['attempt' => $attempt]);
                    }
                }
            }
        }

        return $renumbered;
    }

    private function legacyKinds(): array
    {
        return [
            [
                RecipientTypeEnum::LEAD,
                'leads_id',
                fn (Builder $query) => $query->whereNotNull('lead_campaign_recipients.leads_id'),
            ],
            [
                RecipientTypeEnum::PEOPLE,
                'peoples_id',
                fn (Builder $query) => $query
                    ->whereNull('lead_campaign_recipients.leads_id')
                    ->whereNotNull('lead_campaign_recipients.peoples_id'),
            ],
        ];
    }

    private function collidingGroups(
        Connection $crm,
        RecipientTypeEnum $type,
        string $column,
        callable $legacyScope
    ): array {
        $legacy = fn (): Builder => $legacyScope(
            $crm->table('lead_campaign_recipients')->whereNull('lead_campaign_recipients.recipient_type')
        );

        $duplicated = $legacy()
            ->select('lead_campaigns_id')
            ->selectRaw("{$column} as recipient_key")
            ->groupBy('lead_campaigns_id', $column)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $againstTyped = $legacy()
            ->join(
                'lead_campaign_recipients as typed',
                fn ($join) => $join
                    ->on('typed.lead_campaigns_id', '=', 'lead_campaign_recipients.lead_campaigns_id')
                    ->on('typed.recipient_id', '=', "lead_campaign_recipients.{$column}")
            )
            ->where('typed.recipient_type', $type->value)
            ->select('lead_campaign_recipients.lead_campaigns_id')
            ->selectRaw("lead_campaign_recipients.{$column} as recipient_key")
            ->distinct()
            ->get();

        return $duplicated->concat($againstTyped)->unique(
            fn (object $group): string => $group->lead_campaigns_id . ':' . $group->recipient_key
        )->values()->all();
    }

    private function attemptPlan(
        Connection $crm,
        RecipientTypeEnum $type,
        string $column,
        callable $legacyScope,
        object $group
    ): array {
        $taken = $crm->table('lead_campaign_recipients')
            ->where('lead_campaigns_id', $group->lead_campaigns_id)
            ->where('recipient_type', $type->value)
            ->where('recipient_id', $group->recipient_key)
            ->pluck('attempt')
            ->map(fn (mixed $attempt): int => (int) $attempt)
            ->all();

        // Scoped to this kind: a lead row that also names the person belongs to the lead pass only.
        $legacyRows = $legacyScope(
            $crm->table('lead_campaign_recipients')
                ->where('lead_campaigns_id', $group->lead_campaigns_id)
                ->whereNull('recipient_type')
                ->where($column, $group->recipient_key)
        )
            ->orderBy('id')
            ->get(['id', 'attempt']);

        $plan = [];
        foreach ($legacyRows as $row) {
            $attempt = 1;
            while (in_array($attempt, $taken, true)) {
                $attempt++;
            }
            $taken[] = $attempt;

            if ($attempt !== (int) $row->attempt) {
                $plan[(int) $row->id] = $attempt;
            }
        }

        return $plan;
    }

    private function backfillRecipients(Connection $crm, int $chunk): void
    {
        $bounds = $this->pendingRecipients($crm)
            ->selectRaw('MIN(id) as first_id, MAX(id) as last_id')
            ->first();

        if ($bounds === null || $bounds->first_id === null) {
            $this->info('No recipients to backfill.');

            return;
        }

        $updated = 0;
        for ($from = (int) $bounds->first_id; $from <= (int) $bounds->last_id; $from += $chunk) {
            foreach ($this->legacyKinds() as [$type, $column, $legacyScope]) {
                $updated += $legacyScope(
                    $crm->table('lead_campaign_recipients')
                        ->whereBetween('id', [$from, $from + $chunk - 1])
                        ->whereNull('recipient_type')
                )->update([
                    'recipient_type' => $type->value,
                    'recipient_id' => DB::raw($column),
                ]);
            }
        }

        $this->info("Recipients updated: {$updated}");
    }

    private function peopleOnlyCampaigns(Connection $crm): Builder
    {
        return $crm->table('lead_campaigns')
            ->where('recipient_type', RecipientTypeEnum::LEAD->value)
            ->whereExists(
                fn ($query) => $query->selectRaw('1')
                    ->from('lead_campaign_recipients')
                    ->whereColumn('lead_campaign_recipients.lead_campaigns_id', 'lead_campaigns.id')
                    ->whereNull('leads_id')
                    ->whereNotNull('peoples_id')
            )
            ->whereNotExists(
                fn ($query) => $query->selectRaw('1')
                    ->from('lead_campaign_recipients')
                    ->whereColumn('lead_campaign_recipients.lead_campaigns_id', 'lead_campaigns.id')
                    ->whereNotNull('leads_id')
            );
    }

    private function pendingRecipients(Connection $crm): Builder
    {
        return $crm->table('lead_campaign_recipients')
            ->whereNull('recipient_type')
            ->where(
                fn ($query) => $query->whereNotNull('leads_id')->orWhereNotNull('peoples_id')
            );
    }
}
