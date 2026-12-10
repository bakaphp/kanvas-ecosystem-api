<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Kanvas\ActionEngine\Actions\Enums\ActionEnum;

/**
 * The insurance card from the customer's credit application, then the agent, carrier and plate
 * details only the PDF editor holds.
 */
class InsuranceFields extends FieldSection
{
    private const array EDITOR_FIELDS = [
        'insurance.agent.address',
        'insurance.agent.city',
        'insurance.agent.name',
        'insurance.agent.phone',
        'insurance.agent.state',
        'insurance.agent.zip_code',
        'insurance.carrier.coverage',
        'insurance.carrier.naic_code',
        'insurance.carrier.name',
        'insurance.carrier.policy_number',
        'license-plate.personalized_tag',
        'license-plate.purchase_new',
        'license-plate.specialty_tag',
        'license-plate.specialty_tag_value',
        'license-plate.transfer_tag',
        'license-plate.transfer_tag_value',
        'license-plate.transfer_tag_posession',
    ];

    private const string CARD = 'lead.get-docs-insurance-card.';

    public function fields(): array
    {
        $form = $this->source->submittedForm(ActionEnum::CREDIT_APP);
        $insurance = is_array($form['insurance'] ?? null) ? $form['insurance'] : [];
        $address = is_array($insurance['address'] ?? null) ? $insurance['address'] : [];
        $card = fn (string $key, mixed $value): mixed => $value ?? $this->source->pdf(self::CARD . $key) ?? '';

        $fields = [
            self::CARD . 'insurance_company' => $card('insurance_company', $insurance['insurance_company'] ?? null),
            self::CARD . 'policy_number' => $card('policy_number', $insurance['policy_number'] ?? null),
            self::CARD . 'effective_dates.from' => $this->effectiveDate($insurance, 'from'),
            self::CARD . 'effective_dates.to' => $this->effectiveDate($insurance, 'to'),
            self::CARD . 'collision_deductible' => $card(
                'collision_deductible',
                $insurance['collision_deductible'] ?? null
            ),
            self::CARD . 'agent_name' => $card('agent_name', $insurance['agent_name'] ?? null),
            self::CARD . 'telephone' => $card('telephone', $insurance['telephone'] ?? null),
            self::CARD . 'address.address' => $card('address.address', $address['address'] ?? null),
            self::CARD . 'address.address_2' => $card('address.address_2', $address['address_2'] ?? null),
            self::CARD . 'address.city' => $card('address.city', $address['city'] ?? null),
            self::CARD . 'address.state' => $card('address.state', $address['state'] ?? null),
            self::CARD . 'address.zip' => $card('address.zip', $address['zip'] ?? null),
            'insurance.carrier.start_date' => $this->editorDate('insurance.carrier.start_date'),
            'insurance.carrier.end_date' => $this->editorDate('insurance.carrier.end_date'),
        ];

        foreach (self::EDITOR_FIELDS as $key) {
            $fields[$key] = $this->pdfOrNull($key);
        }

        return $fields;
    }

    private function effectiveDate(array $insurance, string $bound): ?string
    {
        return $this->formatDate($insurance['effective_dates'][$bound] ?? null, 'm/d/Y')
            ?? $this->editorDate(self::CARD . 'effective_dates.' . $bound);
    }

    private function editorDate(string $key): ?string
    {
        return $this->formatDate($this->source->pdf($key), 'm/d/Y');
    }
}
