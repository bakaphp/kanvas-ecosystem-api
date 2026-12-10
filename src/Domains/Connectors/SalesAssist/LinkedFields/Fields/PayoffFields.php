<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\DateHelper;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;

/**
 * The lender's details from the payoff form the customer submitted.
 */
class PayoffFields extends FieldSection
{
    private const int GOOD_UNTIL_DEFAULT_DAYS = 10;

    public function fields(): array
    {
        $form = $this->source->submittedForm(ActionEnum::PAYOFF_FORM);
        $bank = is_array($form['bank_information'] ?? null) ? $form['bank_information'] : [];
        $physical = is_array($bank['overnight_physical'] ?? null) ? $bank['overnight_physical'] : [];
        $owner = $this->source->lead->owner;
        $ownerName = $owner !== null ? $owner->firstname . ' ' . $owner->lastname : '';
        $editor = fn (string $key): mixed => $this->source->pdf('lead.payoff.bank.' . $key) ?? '';
        $goodUntil = DateHelper::isValid($bank['good_until'] ?? null)
            ? DateHelper::parseExact($bank['good_until'], 'Y-m-d')
            : now()->addDays(self::GOOD_UNTIL_DEFAULT_DAYS);

        return [
            'lead.payoff.bank.name' => $bank['name'] ?? $editor('name'),
            'lead.payoff.bank.street' => $physical['street'] ?? $editor('street'),
            'lead.payoff.bank.city' => $physical['city'] ?? $editor('city'),
            'lead.payoff.bank.state' => $physical['state_provider'] ?? $editor('state'),
            'lead.payoff.bank.zip' => $physical['postal_code'] ?? $editor('zip'),
            'lead.payoff.bank.phone' => $bank['phone'] ?? $editor('phone'),
            'lead.payoff.bank.account_number' => $form['account_number']['value'] ?? $editor('account_number'),
            'lead.payoff.bank.spoke_to' => $bank['spoke_to'] ?? $ownerName,
            'lead.payoff.bank.amount' => $form['ten_day_payoff']['value'] ?? $editor('amount'),
            'lead.payoff.bank.good_until' => $goodUntil->format('m/d/Y'),
            'lead.payoff.bank.daily_per_diem' => $form['per_diem']['value'] ?? $editor('daily_per_diem'),
        ];
    }
}
