<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Salesforce\Activities;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kanvas\Approvals\Concerns\OpensApprovalWithSupersede;
use Kanvas\Approvals\Repositories\ApprovalPolicyRepository;
use Kanvas\Connectors\Salesforce\Actions\GeneratePeopleApprovalSummaryAction;
use Kanvas\Connectors\Salesforce\Enums\ConfigurationEnum;
use Kanvas\Connectors\Salesforce\Enums\CustomFieldEnum;
use Kanvas\Connectors\Salesforce\Enums\PeopleSalesforceSyncApprovalTypeEnum;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Guild\Leads\Models\LeadAttempt;
use Kanvas\Guild\Leads\Models\LeadVariantInterest;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Workflow\Attributes\WorkflowAction;
use Kanvas\Workflow\Contracts\WorkflowActivityInterface;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\KanvasActivity;
use Override;
use Throwable;

/**
 * Runs on Lead::AFTER_RUNNING_RECEIVER, and on People::AGENT_UPDATED when an agent's tool edits a
 * person (a person's own edit fires UPDATED and stays on the direct push). Opens the Salesforce sync
 * gate for the People —
 * `approve_people_salesforce_create` / `approve_people_salesforce_update` — independent of the plain
 * content review (Guild\Customers\Activities\RequestPeopleContentApprovalActivity). Only THIS approval
 * gates the actual push (via PushApprovedPeopleActivity, once approved — the Rule listens on this type,
 * not on `approve_people`). The type is picked by whether the People already has a Salesforce Contact
 * id: a cheap local read, not a re-verification against Salesforce itself (the real push's own
 * UpsertsByExternalId::upsertByExternalId() also checks the record still exists there — this pre-check
 * is an accepted approximation, not worth a second API round trip just to label a string).
 *
 * If the webhook payload carries a `variant_id` (the property is already a Kanvas Product Variant —
 * ImportSalesforcePropertiesCommand imported its Project__c as the Product and this Location__c as
 * one of that Product's Variants), a LeadVariantInterest row
 * is created/reused so the interest survives in Kanvas itself, not only as a Salesforce side effect.
 * Most leads carry no `variant_id` at all (a generic contact form) — that is the common case, not an
 * edge case, and simply skips this part.
 *
 * By default, a pending request blocks a new one of the same type — a later Lead for the same People
 * simply leaves no trace of its own until the earlier one resolves. Set the Rule's own
 * `params: { auto_reject_stale_pending: true }` (Rule.params flows straight into $params, see
 * DynamicRuleWorkflow::execute()) to instead auto-reject the older pending one via
 * HasApprovals::supersedePendingApproval() and open a fresh one.
 */
#[WorkflowAction(name: 'SalesforceRequestPeopleApprovalActivity')]
class RequestPeopleApprovalActivity extends KanvasActivity implements WorkflowActivityInterface
{
    use OpensApprovalWithSupersede;

    private const int RETRY_WINDOW = 3600;

    public $tries = 3;

    /**
     * @param Lead|People $entity
     */
    #[Override]
    public function execute(Model $entity, AppInterface $app, array $params): array
    {
        $this->overwriteAppService($app);

        return $this->executeIntegration(
            entity: $entity,
            app: $app,
            integration: IntegrationsEnum::SALESFORCE,
            additionalParams: $params,
            integrationOperation: fn ($entity, $app, $integrationCompany, $additionalParams) => $this->requestApproval(
                $entity,
                $app,
                $entity->company,
                $additionalParams,
            ),
            company: $entity->company,
        );
    }

    private function requestApproval(
        Lead|People $entity,
        AppInterface $app,
        CompanyInterface $company,
        array $params,
    ): array {
        if ($entity instanceof People) {
            return $this->openOrSupersede(
                $entity,
                $this->salesforceSyncApprovalType($entity)->value,
                ['people_id' => $entity->getId()],
                $params,
            );
        }

        $lead = $entity;
        $people = $lead->people;

        if ($people === null) {
            return ['requested' => false, 'reason' => 'lead has no people'];
        }

        $attempt = ($params['attempt'] ?? null) instanceof LeadAttempt ? $params['attempt'] : null;
        $interest = $this->resolveVariantInterest(
            $lead,
            $app,
            $company,
            $attempt,
        );
        $type = $this->salesforceSyncApprovalType($people);
        $payload = [
            'lead_id' => $lead->getId(),
            'people_id' => $people->getId(),
            'lead_variant_interest_id' => $interest?->getId(),
        ];

        $logFailure = static function (Throwable $exception) use ($lead, $type): void {
            Log::warning('Salesforce approval summary generation failed', [
                'company_id' => $lead->companies_id,
                'lead_id' => $lead->getId(),
                'people_id' => $lead->people_id,
                'approval_type' => $type->value,
                'exception' => $exception::class,
            ]);
        };

        $enabled = rescue(
            fn () => in_array($company->get(ConfigurationEnum::APPROVALS_LEAD_CONTEXT->value), ['1', 1, true], true),
            $logFailure,
            false,
        );
        if (! $enabled) {
            return $this->openOrSupersede(
                $people,
                $type->value,
                $payload,
                $params,
            );
        }

        $scope = "salesforce:approval:{$lead->apps_id}:{$lead->companies_id}:{$people->getId()}:{$type->value}";
        $execution = $attempt?->getId() ?? 'workflow:' . ($this->storedWorkflow->id ?? 0) . ':' . ($this->index ?? 0);
        $key = "{$scope}:{$lead->getId()}:{$execution}";
        $lock = null;
        try {
            try {
                $lock = Cache::lock($scope, 60);
                $lock->block(20);
                $pending = $people->pendingApproval($type->value);
                if ($pending && ! ($params['auto_reject_stale_pending'] ?? false)) {
                    return ['requested' => false, 'reason' => 'already pending'];
                }

                $state = Cache::get($key);
                // A worker can die after insertion but before caching the new request id.
                $insertedSinceAttempt = $state !== null && $pending !== null
                    && $pending->getId() !== ($state['previous'] ?? null)
                    && ($pending->payload['lead_id'] ?? null) == $lead->getId();
                if (isset($state['opened']) || $insertedSinceAttempt) {
                    return ['requested' => false, 'reason' => 'already requested'];
                }

                $marker = ['previous' => $pending?->getId()];
                if (isset($state['summary'])) {
                    $payload['summary'] = $state['summary'];
                } elseif (
                    $state === null
                    && ApprovalPolicyRepository::findByType($people, $type->value) !== null
                    && Cache::add($key, $marker, self::RETRY_WINDOW)
                ) {
                    $summary = app(GeneratePeopleApprovalSummaryAction::class)->execute(
                        $lead,
                        $type,
                        $interest,
                        $attempt,
                    );
                    if ($summary !== null) {
                        $payload['summary'] = $summary;
                        Cache::put($key, $marker + ['summary' => $summary], self::RETRY_WINDOW);
                    }
                }
            } catch (Throwable $exception) {
                $logFailure($exception);
            }

            $result = $this->openOrSupersede(
                $people,
                $type->value,
                $payload,
                $params,
            );
            if ($result['requested']) {
                rescue(
                    fn () => Cache::put($key, ['opened' => $result['approval_request_id']], self::RETRY_WINDOW),
                    $logFailure,
                    false,
                );
            }

            return $result;
        } finally {
            rescue(fn () => $lock?->release(), $logFailure, false);
        }
    }

    private function salesforceSyncApprovalType(People $people): PeopleSalesforceSyncApprovalTypeEnum
    {
        return $people->get(CustomFieldEnum::SALESFORCE_CONTACT_ID->value)
            ? PeopleSalesforceSyncApprovalTypeEnum::UPDATE
            : PeopleSalesforceSyncApprovalTypeEnum::CREATE;
    }

    private function resolveVariantInterest(
        Lead $lead,
        AppInterface $app,
        CompanyInterface $company,
        ?LeadAttempt $attempt,
    ): ?LeadVariantInterest {
        $variantId = $attempt?->request['variant_id'] ?? null;

        if (! $variantId) {
            return null;
        }

        try {
            $variant = Variants::getByIdFromCompanyApp((int) $variantId, $company, $app);
        } catch (ModelNotFoundException) {
            return null;
        }

        return LeadVariantInterest::firstOrCreate([
            'apps_id' => $lead->apps_id,
            'companies_id' => $lead->companies_id,
            'leads_id' => $lead->getId(),
            'variants_id' => $variant->getId(),
        ], [
            'users_id' => $lead->users_id,
            'is_active' => true,
        ]);
    }
}
