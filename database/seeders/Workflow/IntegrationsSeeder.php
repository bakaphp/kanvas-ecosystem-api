<?php

declare(strict_types=1);

namespace Database\Seeders\Workflow;

use Illuminate\Database\Seeder;
use Kanvas\Connectors\CardNet\Handlers\CardNetHandler;
use Kanvas\Connectors\Dhl\Handlers\DhlHandler;
use Kanvas\Connectors\Domex\Handlers\DomexHandler;
use Kanvas\Connectors\Internal\Handlers\InternalHandler;
use Kanvas\Connectors\Stripe\Handlers\StripeHandler;
use Kanvas\Connectors\TeeTime\Handlers\TeeTimeHandler;
use Kanvas\Workflow\Enums\IntegrationsEnum;
use Kanvas\Workflow\Models\Integrations;

class IntegrationsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::INTERNAL->value,
                'apps_id' => 0,
            ],
            [
                'handler' => InternalHandler::class,
            ]
        );

        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::CARDNET->value,
                'apps_id' => 0,
            ],
            [
                'handler' => CardNetHandler::class,
            ]
        );

        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::STRIPE->value,
                'apps_id' => 0,
            ],
            [
                'handler' => StripeHandler::class,
            ]
        );

        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::TEE_TIME->value,
                'apps_id' => 0,
            ],
            [
                'handler' => TeeTimeHandler::class,
            ]
        );

        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::DHL->value,
                'apps_id' => 0,
            ],
            [
                'handler' => DhlHandler::class,
            ]
        );

        Integrations::firstOrCreate(
            [
                'name' => IntegrationsEnum::DOMEX->value,
                'apps_id' => 0,
            ],
            [
                'handler' => DomexHandler::class,
            ]
        );
    }
}
