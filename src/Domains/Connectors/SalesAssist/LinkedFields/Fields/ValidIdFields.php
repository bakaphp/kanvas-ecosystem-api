<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields\Fields;

use Kanvas\ActionEngine\Actions\Enums\ActionEnum;

/**
 * The customer's ID and home address from their credit application.
 */
class ValidIdFields extends FieldSection
{
    private const string VALID_ID = 'lead.get-docs-valid-id.';

    public function fields(): array
    {
        $form = $this->source->submittedForm(ActionEnum::CREDIT_APP);
        $personal = is_array($form['personal'] ?? null) ? $form['personal'] : [];
        $housing = is_array($form['housing'] ?? null) ? $form['housing'] : [];
        $editor = fn (string $key): mixed => $this->source->pdf(self::VALID_ID . $key) ?? '';

        return [
            self::VALID_ID . 'drivers_license' => $form['drivers_license'] ?? $editor('drivers_license'),
            self::VALID_ID . 'dob' => $this->formatDate($personal['dob'] ?? null, 'Y-m-d')
                ?? $this->formatDate($this->source->pdf(self::VALID_ID . 'dob'), 'Y-m-d'),
            self::VALID_ID . 'photo' => $personal['photo'] ?? $editor('photo'),
            // The legacy endpoint printed the first name alone, or the last name when there was no first.
            self::VALID_ID . 'name' => $personal['first_name'] ?? (string) ($personal['last_name'] ?? ''),
            self::VALID_ID . 'sex' => $personal['sex'] ?? $editor('sex'),
            self::VALID_ID . 'address.address' => $housing['address'] ?? $editor('address.address'),
            self::VALID_ID . 'address.address_2' => $housing['address_line2'] ?? $editor('address.address_2'),
            self::VALID_ID . 'address.city' => $housing['city']['name'] ?? $editor('address.city'),
            self::VALID_ID . 'address.state' => $housing['state']['code'] ?? $editor('address.code'),
            self::VALID_ID . 'address.zip' => $housing['zip_code'] ?? $editor('address.zip_code'),
        ];
    }
}
