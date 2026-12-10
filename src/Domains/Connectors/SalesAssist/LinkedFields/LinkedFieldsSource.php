<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\LinkedFields;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Kanvas\ActionEngine\Actions\Enums\ActionEnum;
use Kanvas\ActionEngine\Engagements\Repositories\EngagementRepository;
use Kanvas\ActionEngine\Enums\ActionStatusEnum;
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

    private ?array $pdfForm = null;
    private ?array $prefill = null;
    private ?array $signDocs = null;
    private array $messages = [];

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
        $this->pdfForm ??= self::editorFields($this->lead);

        return $this->pdfForm[$key] ?? null;
    }

    /**
     * What staff last saved in the PDF editor, whichever side saved it.
     */
    private static function editorFields(Lead $lead): array
    {
        $value = self::latestField($lead, ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value)?->value;

        return is_array($value) ? $value : [];
    }

    /**
     * A custom field can exist twice, once under the lead's old model name and once under the current
     * one, and a single-field read does not say which it returns. The newest copy is the truth.
     */
    private static function latestField(Lead $lead, string $name): ?AppsCustomFields
    {
        return $lead->customFields()
            ->where('name', $name)
            ->orderByRaw('COALESCE(updated_at, created_at) DESC')
            ->orderByDesc('id')
            ->first();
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

        $editorRow = self::latestField($this->lead, ActionEnum::ELECTRONIC_DOCUMENTS_CUSTOM_FIELD->value);
        $signDocsRow = self::latestField($this->lead, self::SIGN_DOCS_FIELD);
        $editor = $editorRow?->value;
        $signDocs = is_array($signDocsRow?->value) ? $signDocsRow->value : [];
        $this->signDocs = $signDocs;

        if ($editorRow !== null && $signDocsRow !== null && $signDocsRow->updated_at > $editorRow->updated_at) {
            return $this->prefill = [...(array) $editor, ...$signDocs];
        }

        return $this->prefill = is_array($editor) ? $editor : $signDocs;
    }

    public function signDocs(): array
    {
        if ($this->signDocs === null) {
            $value = self::latestField($this->lead, self::SIGN_DOCS_FIELD)?->value;
            $this->signDocs = is_array($value) ? $value : [];
        }

        return $this->signDocs;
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
