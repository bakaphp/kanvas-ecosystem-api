<?php

declare(strict_types=1);

namespace Kanvas\Scribe\PdfIngest\Models;

use Baka\Casts\Json;
use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Traits\KanvasAppScopesTrait;
use Baka\Traits\KanvasCompanyScopesTrait;
use Baka\Traits\UuidTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Scribe\PdfIngest\Actions\RouteCustomerPoAction;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestDocumentTypeEnum;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestInboxEnum;
use Kanvas\Scribe\PdfIngest\Enums\PdfIngestStatusEnum;
use Kanvas\Scribe\SalesOrders\Models\SalesOrder;

/**
 * One row per inbound accounting PDF — audit trail for the email-driven ingest path.
 *
 * Extends EloquentModel directly (not Scribe BaseModel) because a row is never deleted: no soft-delete, no
 * custom fields, no Filesystem trait. Its outcome is rewritten only when what it was waiting on is settled.
 *
 * @property int $id
 * @property int $apps_id
 * @property int $companies_id
 * @property string $uuid
 * @property int $filesystem_id
 * @property PdfIngestInboxEnum|null $inbox null on rows received before the inbox was recorded
 * @property string|null $content_sha256
 * @property string|null $message_id
 * @property string|null $from_email
 * @property string|null $from_name
 * @property string|null $subject
 * @property array|null $inbound_metadata
 * @property PdfIngestDocumentTypeEnum $document_type
 * @property float $confidence
 * @property array|null $extracted_payload
 * @property string|null $classification_reasoning
 * @property PdfIngestStatusEnum $status
 * @property string|null $linked_entity_type
 * @property int|null $linked_entity_id
 * @property string|null $rejected_reason
 * @property Carbon|null $processed_at
 * @property int|null $users_id
 */
class PdfIngestLog extends EloquentModel
{
    use KanvasAppScopesTrait;
    use KanvasCompanyScopesTrait;
    use UuidTrait;

    protected $connection = 'accounting';
    protected $table = 'pdf_ingest_log';
    protected $guarded = [];

    protected $casts = [
        'document_type' => PdfIngestDocumentTypeEnum::class,
        'status' => PdfIngestStatusEnum::class,
        'inbox' => PdfIngestInboxEnum::class,
        'confidence' => 'float',
        'inbound_metadata' => Json::class,
        'extracted_payload' => Json::class,
        'processed_at' => 'datetime',
    ];

    public function filesystem(): BelongsTo
    {
        return $this->belongsTo(Filesystem::class, 'filesystem_id', 'id');
    }

    /**
     * A customer PO the PO inbox made no sales order from (unknown client, unreadable file, an error): it waits
     * for a person. Only the PO inbox leaves a PO like this; the accounting inbox hands one to the AR agent.
     * SettleWaitingCustomerPoAction takes a row out once its PO is processed.
     */
    public function scopeWaitingCustomerPo(Builder $query): Builder
    {
        return $query
            ->where('document_type', PdfIngestDocumentTypeEnum::CUSTOMER_PO->value)
            ->whereIn('status', [PdfIngestStatusEnum::NEEDS_REVIEW->value, PdfIngestStatusEnum::FAILED->value])
            ->whereNull('linked_entity_id');
    }

    /**
     * @throws ValidationException when no PO with that id is waiting in this company
     */
    public static function getWaitingCustomerPo(AppInterface $app, CompanyInterface $company, int $id): self
    {
        /** @var self|null $log */
        $log = self::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->waitingCustomerPo()
            ->whereKey($id)
            ->first();

        return $log ?? throw new ValidationException("No customer PO waiting for a person has the id {$id}.");
    }

    /**
     * Every document the customer PO inbox received, whatever became of it: the inbox's history.
     */
    public function scopeFromCustomerPoInbox(Builder $query): Builder
    {
        return $query->where('inbox', PdfIngestInboxEnum::CUSTOMER_PO->value);
    }

    /**
     * Loaded for linkedSalesOrder(): `linked_entity_id` is a sales order only when the type says so.
     */
    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'linked_entity_id', 'id');
    }

    public function linkedSalesOrder(): ?SalesOrder
    {
        return $this->linked_entity_type === RouteCustomerPoAction::LINKED_ENTITY_TYPE ? $this->salesOrder : null;
    }
}
