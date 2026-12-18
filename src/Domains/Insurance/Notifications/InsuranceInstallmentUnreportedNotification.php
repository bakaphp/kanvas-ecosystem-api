<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Notifications;

use Kanvas\Insurance\Services\InsuranceInstallments;
use Kanvas\Notifications\Notification;
use Kanvas\Souk\Orders\Models\Order;

class InsuranceInstallmentUnreportedNotification extends Notification
{
    public function __construct(
        Order $order,
        array $data,
    ) {
        parent::__construct($order, [
            'app' => $order->app,
            'company' => $order->company,
        ]);

        $this->setType(InsuranceInstallments::UNREPORTED_TEMPLATE);
        $this->setTemplateName(InsuranceInstallments::UNREPORTED_TEMPLATE);
        $this->setData($data);
        $this->channels = ['mail'];
    }
}
