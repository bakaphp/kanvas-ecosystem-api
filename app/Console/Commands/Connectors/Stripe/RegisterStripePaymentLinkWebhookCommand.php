<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Stripe;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Stripe\Actions\RegisterStripeWebhookAction;
use Kanvas\Connectors\Stripe\Enums\ConfigurationEnum;
use Kanvas\Connectors\Stripe\Enums\StripeWebhookEnum;
use Kanvas\Connectors\Stripe\Support\StripeAccount;

class RegisterStripePaymentLinkWebhookCommand extends Command
{
    use KanvasJobsTrait;

    protected $signature = 'kanvas:stripe-register-payment-link-webhook
        {app_id : Kanvas app id}
        {company_id? : A company with its own Stripe key gets its own endpoint; on the app key it only anchors the shared receiver (required when the app has no main company)}
        {--cashier : Register the app Cashier subscription webhook on the app key instead}';

    protected $description = 'Register the Stripe payment-link webhook (deposits submitted on payment, Stripe receipts filed on invoice.paid), or with --cashier the app subscription webhook. Re-run to add new events to an existing endpoint.';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $companyId = $this->argument('company_id');
        $company = $companyId !== null ? Companies::getById((int) $companyId) : null;

        $webhook = $this->option('cashier') ? StripeWebhookEnum::CASHIER : StripeWebhookEnum::PAYMENT_LINK;
        $receiver = new RegisterStripeWebhookAction($webhook, $app, $company)->execute();
        $endpointId = $receiver->configuration[ConfigurationEnum::STRIPE_WEBHOOK_ENDPOINT_ID->value] ?? null;

        $this->info('Receiver URL: ' . $receiver->getUrl());
        $this->info('Stripe endpoint: ' . ($endpointId ?? 'made by hand, adopted as is'));
        $this->info($webhook->onAppAccount() || StripeAccount::servesWholeApp($receiver)
            ? 'Shared app-level Stripe account: serves every company on the app key.'
            : 'Company Stripe account.');

        return self::SUCCESS;
    }
}
