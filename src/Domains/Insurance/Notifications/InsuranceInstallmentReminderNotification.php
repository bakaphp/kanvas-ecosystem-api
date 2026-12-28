<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Notifications;

use Kanvas\Insurance\Services\InsuranceInstallments;
use Kanvas\Insurance\Services\InsurancePolicyReminders;
use Kanvas\Notifications\Notification;
use Kanvas\Souk\Orders\Models\Order;

class InsuranceInstallmentReminderNotification extends Notification
{
    public function __construct(
        Order $order,
        array $data,
        public readonly int $daysUntilDue,
    ) {
        parent::__construct($order, [
            'app' => $order->app,
            'company' => $order->company,
        ]);

        $this->setType(InsuranceInstallments::REMINDER_TEMPLATE);
        $this->setTemplateName(InsuranceInstallments::REMINDER_TEMPLATE);
        $this->setPushTitleTemplateName(InsuranceInstallments::REMINDER_PUSH_TITLE_TEMPLATE);
        $this->setPushMessageTemplateName(InsuranceInstallments::REMINDER_PUSH_MESSAGE_TEMPLATE);
        $this->setDatabaseTemplateName(InsuranceInstallments::REMINDER_PUSH_MESSAGE_TEMPLATE);
        $this->setData($data);
        $this->channels = InsurancePolicyReminders::channels($order->app);
    }
}
