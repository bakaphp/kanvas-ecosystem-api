<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Baka\Support\Money;
use Brick\Math\BigDecimal;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;

class TradeInFields extends FieldSection
{
    /**
     * Copied from the PDF editor only when filled.
     */
    private const array EDITOR_FIELDS = [
        'lead.trade-in.decal_number',
        'lead.trade-in.tag_number',
        'lead.trade-in.title_number',
        'lead.trade-in.title_issue_date',
        'lead.trade-in.title_issue_state',
        'lead.trade-in.title_is_electronic',
        'lead.trade-in.stock_number',
        'lead.trade-in.odometer_status',
        'lead.trade-in.leinholder.name',
        'lead.trade-in.leinholder.address.address',
        'lead.trade-in.leinholder.address.city',
        'lead.trade-in.leinholder.address.state',
        'lead.trade-in.leinholder.address.zip',
        'lead.trade-in.leinholder.per_diem',
        'lead.trade-in.leinholder.account_number',
        'lead.trade-in.leinholder.email',
    ];

    private ?array $tradeIn = null;

    public function fields(): array
    {
        $tradeIn = $this->tradeIn();
        $value = $this->value($tradeIn);
        $payOff = $this->amount($tradeIn['pay_off']);
        $editorValue = $this->source->pdf('lead.trade-in.value');
        $editorPayOff = $this->source->pdf('lead.trade-in.payoff');

        $fields = [
            'lead.trade-in.year' => $this->filledOrNull($tradeIn['year']),
            'lead.trade-in.make' => $this->filledOrNull($tradeIn['make']),
            'lead.trade-in.model' => $this->filledOrNull($tradeIn['model']),
            'lead.trade-in.vin' => $this->filledOrNull($tradeIn['vin']),
            'lead.trade-in.trim' => $this->filledOrNull($tradeIn['trim']),
            'lead.trade-in.odometer' => $this->filledOrNull($tradeIn['mileage']),
            'lead.trade-in.engine_size' => $tradeIn['engine_size'],
            'lead.trade-in.cylinders' => $tradeIn['engine_size'],
            'lead.trade-in.trans' => $tradeIn['trans'],
            'lead.trade-in.color' => $this->filledOrNull($tradeIn['color']),
            'lead.trade-in.interior_color' => $tradeIn['interior_color'],
            'lead.trade-in.body_type' => $this->filledOrNull($tradeIn['body_style'])
                ?? $this->source->pdf('lead.trade-in.body_type'),
            'lead.trade-in.value' => match (true) {
                ! $value->isZero() => Money::plain($value),
                $editorValue !== null => Money::plain($this->amount($editorValue)),
                default => '0.00',
            },
            'lead.trade-in.payoff' => match (true) {
                ! $payOff->isNegative() => Money::plain($payOff),
                $editorPayOff !== null => Money::plain($this->amount($editorPayOff)),
                default => '0.00',
            },
            'lead.trade-in.net_allowance' => ! $value->isNegative() && ! $payOff->isNegative()
                ? Money::plain($value->minus($payOff))
                : '0.00',
            'lead.trade-in.vin_last_8' => $this->vinLastEight($tradeIn['vin']),
            'lead.trade-in.odometer_length' => $this->pdfOrNull('lead-trade-in-odometer-length')
                ?? $this->pdfOrNull('lead.trade-in.odometer_length'),
        ];

        foreach (self::EDITOR_FIELDS as $key) {
            $fields[$key] = $this->pdfOrNull($key);
        }

        return [...$fields, ...$this->addTradeFields()];
    }

    /**
     * The trade-in the CRM pull stored on the lead; when there is none, the one the customer submitted
     * (trade walk first, then add trade). The PDF editor fills what both leave empty.
     */
    public function tradeIn(): array
    {
        if ($this->tradeIn !== null) {
            return $this->tradeIn;
        }

        $stored = $this->source->arrayField(LeadCustomFieldEnum::TRADE_IN->value);
        $form = ! empty($stored) ? $this->storedForm($stored) : $this->submittedForm();
        $miles = (int) str_replace(',', '', (string) ($form['mileage'] ?? ''));
        $editor = fn (string $key, string $field): mixed => ! empty($form[$field])
            ? $form[$field]
            : ($this->source->pdf('lead.trade-in.' . $key) ?? '');

        return $this->tradeIn = [
            'year' => $editor('year', 'year'),
            'make' => $editor('make', 'make'),
            'model' => $editor('model', 'model'),
            'vin' => $editor('vin', 'vin'),
            'trim' => $editor('trim', 'trim'),
            'mileage' => $miles > 0
                ? $this->mileage($miles)
                : (string) ($this->source->pdf('lead.trade-in.odometer') ?? ''),
            'engine_size' => $editor('engine_size', 'displacement'),
            'trans' => $editor('trans', 'trans'),
            'color' => $editor('color', 'ext_color'),
            'interior_color' => $editor('interior_color', 'int_color'),
            'pay_off' => $editor('pay_off', 'pay_off'),
            'value' => $editor('value', 'value'),
            'body_style' => $form['body_style'] ?? '',
        ];
    }

    private function storedForm(array $vehicle): array
    {
        return [
            'vin' => $vehicle['vin'] ?? '',
            'year' => $vehicle['year'] ?? '',
            'make' => $vehicle['make'] ?? '',
            'model' => $vehicle['model'] ?? '',
            'trim' => $vehicle['trim'] ?? '',
            'mileage' => (string) ($vehicle['estimatedMileage'] ?? $vehicle['mileage'] ?? ''),
            'displacement' => $vehicle['engineName'] ?? '',
            'ext_color' => $vehicle['exteriorColor'] ?? '',
            'int_color' => $vehicle['interiorColor'] ?? '',
            'trans' => $vehicle['transmission'] ?? '',
            'pay_off' => $vehicle['payOff'] ?? '',
            'value' => $vehicle['value'] ?? '',
            'body_style' => $vehicle['bodyStyle'] ?? '',
        ];
    }

    private function submittedForm(): array
    {
        $tradeWalk = $this->source->submittedMessage(ActionEnum::TRADE_WALK, ActionStatusEnum::ORDER_ASC);
        $message = ! empty($tradeWalk) ? $tradeWalk : $this->source->submittedMessage(ActionEnum::ADD_TRADE);
        $form = $message['data']['form'] ?? [];

        return is_array($form) ? $form : [];
    }

    /**
     * The trade-in's own value, else the one typed in the prefill, else zero.
     */
    private function value(array $tradeIn): BigDecimal
    {
        $value = $this->amount($tradeIn['value']);

        if ($value->isPositive()) {
            return $value;
        }

        $prefilled = $this->amount($this->source->prefillValue('lead.trade-in.value'));

        return $prefilled->isPositive() ? $prefilled : BigDecimal::zero();
    }

    /**
     * What the customer answered on the add-trade form is the title's last word.
     */
    private function addTradeFields(): array
    {
        $form = $this->source->submittedForm(ActionEnum::ADD_TRADE);

        if (empty($form)) {
            return [];
        }

        return [
            'lead.trade-in.title_number' => $form['title_number'] ?? null,
            'lead.trade-in.title_is_electronic' => strtolower((string) ($form['title_electronic'] ?? '')) === 'yes'
                ? 'Yes'
                : 'No',
            'lead.trade-in.value' => $form['trade_value'] ?? '0.00',
        ];
    }
}
