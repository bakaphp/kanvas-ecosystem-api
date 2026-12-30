<?php

declare(strict_types=1);

namespace Kanvas\Guild\Leads\Actions;

use Illuminate\Support\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Enums\StateEnums;
use Kanvas\Guild\Leads\Enums\ConfigurationEnum;
use Kanvas\Guild\Leads\Enums\LeadGroupStatusEnum;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\SystemModules\Models\SystemModules;

/**
 * Fills the connected fields of leads that existed before them, from what those leads already say.
 *
 * `connected_engage` comes from `guild_is_engagement`, which the same inbound paths have always set
 * when the customer wrote in. `connected_crm` has no such twin: the deprecated contacted field is the
 * CRM's answer on most leads but also marks a person writing from Engage, so it is copied only when
 * asked for, and only into leads the CRM has not answered for yet. The next pull corrects it.
 */
final class BackfillLeadConnectedStatusAction
{
    private const int CHUNK = 500;

    public function __construct(
        private readonly Apps $app,
        private readonly ?Companies $company = null,
        private readonly bool $crmFromDeprecatedField = false,
        private readonly bool $dryRun = false,
    ) {
    }

    /**
     * @return array{engage: int, crm: int}
     */
    public function execute(): array
    {
        $engage = $this->backfill(
            ConfigurationEnum::IS_ENGAGEMENT,
            fn (mixed $value): bool => (bool) $value,
            fn (Lead $lead): bool => ! $lead->isConnectedOnEngage(),
            fn (Lead $lead) => $lead->markConnectedOnEngage(),
        );

        $crm = ! $this->crmFromDeprecatedField ? 0 : $this->backfill(
            ConfigurationEnum::CONTACTED,
            fn (mixed $value): bool => $value === LeadGroupStatusEnum::CONTACTED->value,
            fn (Lead $lead): bool => $lead->get(ConfigurationEnum::CONNECTED_CRM->value) === null,
            fn (Lead $lead) => $lead->setConnectedOnCrm(true),
        );

        return ['engage' => $engage, 'crm' => $crm];
    }

    /**
     * Walks the stored values of one field rather than every lead: most leads never had it.
     *
     * @param callable(mixed): bool $says whether a stored value means yes
     * @param callable(Lead): bool $pending
     * @param callable(Lead): void $write
     */
    private function backfill(
        ConfigurationEnum $source,
        callable $says,
        callable $pending,
        callable $write
    ): int {
        $written = 0;

        AppsCustomFields::query()
            ->whereIn('model_name', [Lead::class, SystemModules::getLegacyNamespace(Lead::class)])
            ->where('name', $source->value)
            ->where('is_deleted', StateEnums::NO->getValue())
            ->when($this->company !== null, fn ($query) => $query->where('companies_id', $this->company->getId()))
            ->chunkById(self::CHUNK, function (Collection $fields) use ($says, $pending, $write, &$written): void {
                $leadIds = $fields
                    ->filter(fn (AppsCustomFields $field): bool => $says($field->value))
                    ->pluck('entity_id')
                    ->all();

                Lead::query()
                    ->fromApp($this->app)
                    ->whereIn('id', $leadIds)
                    ->get()
                    ->each(function (Lead $lead) use ($pending, $write, &$written): void {
                        // Asked lead by lead, right before writing: a pull may answer meanwhile.
                        if (! $pending($lead)) {
                            return;
                        }

                        if (! $this->dryRun) {
                            // A repair of history is not an edit: no rule should fire per old lead.
                            $lead->withoutWorkflows(fn () => $write($lead));
                        }

                        $written++;
                    });
            });

        return $written;
    }
}
