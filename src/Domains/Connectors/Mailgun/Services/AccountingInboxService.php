<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Mailgun\Services;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Kanvas\Connectors\Mailgun\Enums\ConfigurationEnum;
use Kanvas\Connectors\Mailgun\Enums\ReceiverConfigurationEnum;
use Kanvas\Connectors\Mailgun\Enums\ScribeInboxEnum;
use Kanvas\Connectors\Mailgun\Webhooks\ScribePdfInboundWebhookJob;
use Kanvas\Workflow\Models\ReceiverWebhook;
use Kanvas\Workflow\Models\WorkflowAction;

/**
 * Read side of the company accounting inbox: which receiver it is and the address it receives on.
 *
 * The address, in order:
 *   - `accounting@<company-slug>.<platform inbound domain>` when `services.mailgun.accounting_inbox_domain`
 *     is set — the tenant configures no Mailgun at all;
 *   - `accounting@<company domain>` when the company has its own Mailgun domain;
 *   - `accounting-<company-slug>@<app / platform domain>` otherwise, because that domain is shared by
 *     every company on it.
 * Once stored on the receiver the address never changes: vendors and the Mailgun route already use it.
 */
class AccountingInboxService
{
    public function receiverFor(
        AppInterface $app,
        CompanyInterface $company,
        ScribeInboxEnum $inbox = ScribeInboxEnum::ACCOUNTING
    ): ?ReceiverWebhook {
        /** @var ReceiverWebhook|null $receiver */
        $receiver = ReceiverWebhook::query()
            ->fromApp($app->getId())
            ->fromCompany($company->getId())
            ->notDeleted()
            ->forJob(ScribePdfInboundWebhookJob::class)
            ->orderBy('id')
            ->get()
            ->first(fn (ReceiverWebhook $receiver): bool => self::inboxOf($receiver) === $inbox);

        return $receiver;
    }

    public function storedAddress(
        AppInterface $app,
        CompanyInterface $company,
        ScribeInboxEnum $inbox = ScribeInboxEnum::ACCOUNTING
    ): ?string {
        $receiver = $this->receiverFor($app, $company, $inbox);

        return $receiver !== null ? self::addressOn($receiver) : null;
    }

    /**
     * Which inbox a receiver of ScribePdfInboundWebhookJob is, by its gate; null for any other Mailgun route
     * pointed at the job, which must then do nothing.
     */
    public static function inboxOf(ReceiverWebhook $receiver): ?ScribeInboxEnum
    {
        foreach (ScribeInboxEnum::cases() as $inbox) {
            if (filter_var($receiver->configuration[$inbox->gate()->value] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return $inbox;
            }
        }

        return null;
    }

    /**
     * The gate ScribePdfInboundWebhookJob enforces: without it any Mailgun route pointed at that action
     * would turn every PDF it receives into a bill.
     */
    public static function isAccountingInbox(ReceiverWebhook $receiver): bool
    {
        return self::inboxOf($receiver) === ScribeInboxEnum::ACCOUNTING;
    }

    public static function addressOn(ReceiverWebhook $receiver): ?string
    {
        return Str::trimToNull($receiver->configuration[ReceiverConfigurationEnum::INBOX_ADDRESS->value] ?? null);
    }

    public static function routeOn(ReceiverWebhook $receiver): ?string
    {
        return Str::trimToNull($receiver->configuration[ReceiverConfigurationEnum::ROUTE_ID->value] ?? null);
    }

    public function proposedAddressFor(
        AppInterface $app,
        CompanyInterface $company,
        ScribeInboxEnum $inbox = ScribeInboxEnum::ACCOUNTING
    ): string {
        $localPart = $inbox->localPart();
        $slug = $this->companySlug($company, $localPart);
        $platformDomain = strtolower(trim((string) config('services.mailgun.accounting_inbox_domain')));

        if ($platformDomain !== '') {
            return $localPart . '@' . $slug . '.' . $platformDomain;
        }

        $ownDomain = strtolower(trim((string) $company->get(ConfigurationEnum::DOMAIN->value)));
        if ($ownDomain !== '') {
            return $localPart . '@' . $ownDomain;
        }

        return $localPart . '-' . $slug . '@' . new AgentMailboxService()->domainForTenant($app, $company);
    }

    public function workflowAction(): ?WorkflowAction
    {
        /** @var WorkflowAction|null $action */
        $action = WorkflowAction::query()->where('model_name', ScribePdfInboundWebhookJob::class)->first();

        return $action;
    }

    /**
     * A company name can be shared, an address cannot: the id rides along whenever another company's
     * inbox already claimed the plain slug.
     */
    private function companySlug(CompanyInterface $company, string $localPart): string
    {
        $slug = trim((string) Str::slug((string) $company->name));
        if ($slug === '') {
            return 'company-' . $company->getId();
        }

        $prefixes = [$localPart . '@' . $slug . '.', $localPart . '-' . $slug . '@'];
        $taken = ReceiverWebhook::query()
            ->where('companies_id', '!=', $company->getId())
            ->notDeleted()
            ->where('configuration', 'like', '%' . ReceiverConfigurationEnum::INBOX_ADDRESS->value . '%')
            ->get(['configuration'])
            ->contains(function (ReceiverWebhook $receiver) use ($prefixes): bool {
                $address = (string) self::addressOn($receiver);

                return array_any($prefixes, fn (string $prefix): bool => str_starts_with($address, $prefix));
            });

        return $taken ? $slug . '-' . $company->getId() : $slug;
    }
}
