<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Engagements\Repositories\EngagementRepository;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\Services\VehicleVinService;
use Kanvas\CustomFields\Models\AppsCustomFields;
use Kanvas\Guild\Leads\Models\Lead;

/**
 * What every section of the linked fields reads from one lead, each looked up once.
 */
class LinkedFieldsSource
{
    /**
     * The sign-docs form values saved from the Kanvas side.
     */
    public const string SIGN_DOCS_FIELD = 'prefill-sign-docs';

    /**
     * A saved vehicle section describes the car whose VIN it holds. Once the CRM holds a different car,
     * what staff typed for the old one is dropped and the CRM's car fills the section; the same car
     * keeps the typed values.
     */
    private const array VEHICLE_SECTIONS = [
        'lead.vehicle-info.' => LeadCustomFieldEnum::VEHICLE_OF_INTEREST,
        'lead.trade-in.' => LeadCustomFieldEnum::TRADE_IN,
    ];

    private ?array $pdfForm = null;
    private ?array $prefill = null;
    private ?array $signDocs = null;
    private array $messages = [];

    /** @var array<string, string|null> */
    private array $crmVins = [];

    /** @var array<string, AppsCustomFields|null> */
    private array $latestFields = [];

    public function __construct(
        public readonly Lead $lead,
    ) {
    }

    /**
     * The values staff saved in the PDF editor (`actions_pdf_custom_form`): the fallback for any field
     * the lead's own data leaves empty.
     */
    public function pdf(string $key): mixed
    {
        return $this->pdfForm()[$key] ?? null;
    }

    private function pdfForm(): array
    {
        return $this->pdfForm ??= $this->latestValues(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value);
    }

    /**
     * A custom field can exist twice, once under the lead's old model name and once under the current
     * one, and a single-field read does not say which it returns. The newest copy is the truth.
     */
    private function latestField(string $name): ?AppsCustomFields
    {
        if (! array_key_exists($name, $this->latestFields)) {
            $this->latestFields[$name] = $this->lead->customFields()
                ->where('name', $name)
                ->orderByRaw('COALESCE(updated_at, created_at) DESC')
                ->orderByDesc('id')
                ->first();
        }

        return $this->latestFields[$name];
    }

    private function latestValues(string $name): array
    {
        $value = $this->latestField($name)?->value;

        return is_array($value) ? $this->withoutReplacedVehicles($value) : [];
    }

    private function withoutReplacedVehicles(array $values): array
    {
        foreach (self::VEHICLE_SECTIONS as $prefix => $field) {
            $savedVin = VehicleVinService::fromVehicle(['vin' => $values[$prefix . 'vin'] ?? null]);
            $crmVin = $this->crmVin($field);

            if ($savedVin === null || $crmVin === null || $savedVin === $crmVin) {
                continue;
            }

            $values = array_filter(
                $values,
                fn (int|string $key): bool => ! str_starts_with((string) $key, $prefix),
                ARRAY_FILTER_USE_KEY
            );
        }

        return $values;
    }

    private function crmVin(LeadCustomFieldEnum $field): ?string
    {
        if (! array_key_exists($field->value, $this->crmVins)) {
            $this->crmVins[$field->value] = VehicleVinService::fromVehicle($this->arrayField($field->value));
        }

        return $this->crmVins[$field->value];
    }

    /**
     * The form values laid over the built fields at the end. The PDF editor and the Kanvas sign-docs
     * form each save their own copy; when the Kanvas one is newer it wins key by key, otherwise the
     * editor's copy is used whole.
     */
    public function prefill(): array
    {
        if ($this->prefill !== null) {
            return $this->prefill;
        }

        $editorRow = $this->latestField(ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value);
        $signDocsRow = $this->latestField(self::SIGN_DOCS_FIELD);
        $editor = is_array($editorRow?->value) ? $this->pdfForm() : null;

        if ($editorRow !== null && $signDocsRow !== null && $signDocsRow->updated_at > $editorRow->updated_at) {
            return $this->prefill = [...($editor ?? []), ...$this->signDocs()];
        }

        return $this->prefill = $editor ?? $this->signDocs();
    }

    public function signDocs(): array
    {
        return $this->signDocs ??= $this->latestValues(self::SIGN_DOCS_FIELD);
    }

    public function prefillValue(string $key): mixed
    {
        return $this->prefill()[$key] ?? null;
    }

    public function conveyanceFee(): string
    {
        return (string) (
            $this->signDocs()['rooftop-conveyance-fee']
                ?? $this->lead->company->get('CONVEYANCE_FEE')
                ?? '0'
        );
    }

    /**
     * The lead's latest submitted message for an action, as the customer sent it. Empty when the company
     * does not use the action or nothing was submitted.
     */
    public function submittedMessage(ActionEnum $action, ActionStatusEnum $order = ActionStatusEnum::ORDER_DESC): array
    {
        return $this->messages[$action->value . $order->value] ??= $this->findSubmittedMessage($action, $order);
    }

    public function submittedForm(ActionEnum $action, ActionStatusEnum $order = ActionStatusEnum::ORDER_DESC): array
    {
        $form = $this->submittedMessage($action, $order)['data']['form'] ?? [];

        return is_array($form) ? $form : [];
    }

    public function arrayField(string $name): array
    {
        $value = $this->lead->get($name);

        return is_array($value) ? $value : [];
    }

    private function findSubmittedMessage(ActionEnum $action, ActionStatusEnum $order): array
    {
        try {
            $engagement = EngagementRepository::findEngagementForLead(
                $this->lead,
                $action->value,
                ActionStatusEnum::SUBMITTED->value,
                $order->value
            );
        } catch (ModelNotFoundException) {
            return [];
        }

        return $engagement?->message?->getMessage() ?? [];
    }
}
