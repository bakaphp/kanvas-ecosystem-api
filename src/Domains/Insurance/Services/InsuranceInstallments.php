<?php

declare(strict_types=1);

namespace Kanvas\Insurance\Services;

use Kanvas\Insurance\Models\InsuranceInstallment;

class InsuranceInstallments
{
    public const string REMINDER_TEMPLATE = 'insurance-installment-reminder';

    public const string REMINDER_PUSH_TITLE_TEMPLATE = 'insurance-installment-reminder-push-title';

    public const string REMINDER_PUSH_MESSAGE_TEMPLATE = 'insurance-installment-reminder-push-message';

    public const string UNREPORTED_TEMPLATE = 'insurance-installment-unreported';

    public const array REMINDER_OFFSETS = [5, 0, -3];

    public static function marker(InsuranceInstallment $installment, int $daysUntilDue): string
    {
        return InsurancePolicyReminders::marker($installment->due_date->toDateString(), $daysUntilDue);
    }
}
