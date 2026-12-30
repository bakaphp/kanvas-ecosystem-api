<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Movipass\Actions\Corrections;

use Baka\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Support\OverwrittenVehicle;
use Kanvas\Connectors\PasoRapido\Enums\ConfigurationEnum;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Users\Models\Users;

class FindOverwrittenVehiclesAction
{
    public const string DEFAULT_TAG_ATTRIBUTE_SLUG = 'tag-number';
    public const int OVERWRITE_GRACE_MINUTES = 5;

    public function __construct(
        protected Apps $app,
        protected Companies $company,
    ) {
    }

    public function execute(): Collection
    {
        $tagSlug = Str::trimToNull($this->app->get(ConfigurationEnum::VERIFY_TAG_ATTRIBUTE_SLUG->value))
            ?? self::DEFAULT_TAG_ATTRIBUTE_SLUG;

        return $this->candidates()->map(fn (object $row): OverwrittenVehicle => $this->inspect($row, $tagSlug));
    }

    private function candidates(): Collection
    {
        return DB::connection('inventory')
            ->table('products as p')
            ->join('products_types as pt', 'pt.id', '=', 'p.products_types_id')
            ->join('products_variants as v', 'v.products_id', '=', 'p.id')
            ->where('pt.slug', 'vehicle')
            ->where('p.apps_id', $this->app->getId())
            ->where('p.companies_id', $this->company->getId())
            ->where('p.is_deleted', 0)
            ->where('v.is_deleted', 0)
            ->whereColumn('v.users_id', '<>', 'p.users_id')
            ->whereRaw('v.updated_at > DATE_ADD(v.created_at, INTERVAL ? MINUTE)', [self::OVERWRITE_GRACE_MINUTES])
            ->orderBy('p.id')
            ->get([
                'p.id as product_id',
                'p.slug',
                'p.users_id as owner_id',
                'v.id as variant_id',
                'v.users_id as writer_id',
                'v.updated_at as overwritten_at',
            ]);
    }

    private function inspect(object $row, string $tagSlug): OverwrittenVehicle
    {
        $tagRow = DB::connection('inventory')
            ->table('products_attributes as pa')
            ->join('attributes as a', 'a.id', '=', 'pa.attributes_id')
            ->where('pa.products_id', $row->product_id)
            ->where('pa.is_deleted', 0)
            ->where('a.slug', $tagSlug)
            ->first(['pa.attributes_id', 'pa.value']);

        $currentTag = $tagRow === null ? null : $this->decodeValue($tagRow->value);
        $overwrittenAt = $this->overwrittenAt($row);

        $ownerOrders = DB::connection('commerce')
            ->table('orders as o')
            ->join('order_items as oi', 'oi.order_id', '=', 'o.id')
            ->where('oi.variant_id', $row->variant_id)
            ->where('o.users_id', $row->owner_id)
            ->where('o.is_deleted', 0)
            ->orderBy('o.created_at')
            ->get(['o.created_at', 'o.total_gross_amount', 'o.payment_status', 'o.metadata'])
            ->map(fn (object $order): object => (object) [
                'before' => $order->created_at < $overwrittenAt,
                'paid' => $order->payment_status === PaymentStatusEnum::PAID->value,
                'amount' => (float) $order->total_gross_amount,
                'tag' => $this->orderTag($order->metadata),
            ]);

        $ownerTag = $ownerOrders->where('before', true)->whereNotNull('tag')->last()?->tag;

        $suspicious = $ownerOrders->filter(
            fn (object $order): bool => ! $order->before
                && $order->paid
                && $order->tag !== null
                && ($ownerTag !== null ? $order->tag !== $ownerTag : $order->tag === $currentTag)
        );

        return new OverwrittenVehicle(
            productId: (int) $row->product_id,
            variantId: (int) $row->variant_id,
            slug: (string) $row->slug,
            ownerId: (int) $row->owner_id,
            writerId: (int) $row->writer_id,
            overwrittenAt: $overwrittenAt,
            tagSlug: $tagSlug,
            tagAttributeId: $tagRow === null ? null : (int) $tagRow->attributes_id,
            currentTag: $currentTag,
            ownerTag: $ownerTag,
            ownerPaidRechargesWithOtherTag: $suspicious->count(),
            ownerPaidAmountWithOtherTag: (float) $suspicious->sum('amount'),
            writerIsStaff: (bool) Users::find($row->writer_id)?->isAdmin(),
        );
    }

    private function overwrittenAt(object $row): string
    {
        $firstWriterUpdate = DB::table('activity_log')
            ->where('subject_type', Variants::class)
            ->where('subject_id', $row->variant_id)
            ->where('causer_id', $row->writer_id)
            ->where('description', 'like', '%updated')
            ->min('created_at');

        return (string) ($firstWriterUpdate ?? $row->overwritten_at);
    }

    private function orderTag(?string $metadata): ?string
    {
        $data = json_decode((string) $metadata, true);

        return is_array($data) ? Str::trimToNull((string) ($data['data']['paso_rapido_tag'] ?? '')) : null;
    }

    private function decodeValue(?string $value): ?string
    {
        $decoded = json_decode((string) $value, true);

        if (is_array($decoded)) {
            $translated = $decoded['en'] ?? reset($decoded);

            return is_scalar($translated) ? Str::trimToNull((string) $translated) : null;
        }

        return is_string($decoded) ? Str::trimToNull($decoded) : Str::trimToNull((string) $value);
    }
}
