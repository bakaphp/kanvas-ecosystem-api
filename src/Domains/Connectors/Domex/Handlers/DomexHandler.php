<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Domex\Handlers;

use Baka\Contracts\BaseIntegration;
use Baka\Contracts\DefaultRule;
use Kanvas\Connectors\Domex\Activities\CreateDomexShipmentActivity;
use Kanvas\Connectors\Domex\Activities\FlagCancelledDomexShipmentActivity;
use Kanvas\Connectors\Domex\Client;
use Kanvas\Connectors\Domex\DataTransferObject\Domex;
use Kanvas\Connectors\Domex\Enums\ConfigurationEnum;
use Kanvas\Souk\Orders\Actions\EnsureDeliveryOrderNoticeRuleAction;
use Kanvas\Souk\Orders\Actions\SetupDeliveryOrderTypeAction;
use Kanvas\Souk\Orders\Enums\DeliveryOrderStatusEnum;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Workflow\Enums\WorkflowEnum;
use Kanvas\Workflow\Rules\DataTransferObject\RuleConditionData;
use Kanvas\Workflow\Rules\Enums\RuleConditionOperatorEnum;
use Override;
use Throwable;

class DomexHandler extends BaseIntegration
{
    public const string BOOKING_RULE_NAME = 'Domex create shipment on ready-for-dispatch';
    public const string CANCELLED_REVIEW_RULE_NAME = 'Domex flag cancelled booking for review';

    #[Override]
    public function setup(): bool
    {
        $domex = Domex::viaRequest($this->data);

        $this->company->set(ConfigurationEnum::BASE_URL->value, $domex->baseUrl);
        $this->company->set(ConfigurationEnum::TOKEN_URL->value, $domex->tokenUrl);
        $this->company->set(ConfigurationEnum::CLIENT_ID->value, $domex->clientId);
        $this->company->setEncrypted(ConfigurationEnum::CLIENT_SECRET->value, $domex->clientSecret);
        $this->company->set(ConfigurationEnum::USERNAME->value, $domex->username);
        $this->company->setEncrypted(ConfigurationEnum::PASSWORD->value, $domex->password);

        $domex->scope === null
            ? $this->company->del(ConfigurationEnum::SCOPE->value)
            : $this->company->set(ConfigurationEnum::SCOPE->value, $domex->scope);
        $domex->services === []
            ? $this->company->del(ConfigurationEnum::SERVICES->value)
            : $this->company->set(ConfigurationEnum::SERVICES->value, $domex->services);

        try {
            new Client($this->company)->accessToken();
        } catch (Throwable) {
            return false;
        }

        new SetupDeliveryOrderTypeAction($this->app)->execute();
        new EnsureDeliveryOrderNoticeRuleAction($this->app, $this->company)->execute();

        return true;
    }

    #[Override]
    public function defaultRules(): array
    {
        return [
            new DefaultRule(
                trigger: WorkflowEnum::STATUS_TRANSITION,
                model: Order::class,
                activity: CreateDomexShipmentActivity::class,
                name: self::BOOKING_RULE_NAME,
                conditions: [
                    new RuleConditionData(
                        attribute_name: 'to_status',
                        operator: RuleConditionOperatorEnum::EQUAL,
                        value: DeliveryOrderStatusEnum::READY_FOR_DISPATCH->value,
                    ),
                ],
            ),
            new DefaultRule(
                trigger: WorkflowEnum::STATUS_TRANSITION,
                model: Order::class,
                activity: FlagCancelledDomexShipmentActivity::class,
                name: self::CANCELLED_REVIEW_RULE_NAME,
                conditions: [
                    new RuleConditionData(
                        attribute_name: 'to_status',
                        operator: RuleConditionOperatorEnum::EQUAL,
                        value: DeliveryOrderStatusEnum::CANCELLED->value,
                    ),
                ],
            ),
        ];
    }

    #[Override]
    protected function companySettingKeys(): array
    {
        return array_map(fn (ConfigurationEnum $key): string => $key->value, ConfigurationEnum::cases());
    }
}
