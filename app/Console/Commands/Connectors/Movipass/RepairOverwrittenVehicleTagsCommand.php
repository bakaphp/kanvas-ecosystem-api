<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\Movipass;

use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\Movipass\Actions\Corrections\FindOverwrittenVehiclesAction;
use Kanvas\Connectors\Movipass\Enums\OverwrittenVehicleVerdictEnum;
use Kanvas\Connectors\Movipass\Support\OverwrittenVehicle;
use Kanvas\Inventory\Attributes\Models\Attributes;
use Kanvas\Inventory\Products\Actions\RemoveAttributeAction;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Products\Models\ProductsAttributes;
use Kanvas\Inventory\Variants\Models\Variants;

class RepairOverwrittenVehicleTagsCommand extends Command
{
    use KanvasJobsTrait;

    private const array TAG_DATA_SLUGS = [
        'tag-balance',
        'tag-balance-fetched-at',
        'tag-account',
        'last-recharge-date',
        'last-recharge-amount',
        'last-order-id',
    ];

    private const array COLUMNS = [
        'product_id',
        'slug',
        'owner_id',
        'writer_id',
        'overwritten_at',
        'current_tag',
        'owner_tag',
        'paid_recharges_other_tag',
        'paid_amount_other_tag',
        'verdict',
    ];

    protected $signature = 'kanvas-movipass:repair-overwritten-vehicle-tags
                            {app_id}
                            {company_id}
                            {--apply : Clear the TAG and balance data of the wrong vehicles (dry run without it)}';

    protected $description = 'List vehicles overwritten by another user and clear their TAG';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);
        $company = Companies::getById((int) $this->argument('company_id'));

        $vehicles = new FindOverwrittenVehiclesAction($app, $company)->execute();
        $wrong = $vehicles->filter(fn (OverwrittenVehicle $vehicle): bool => $vehicle->isWrong());
        $recharged = $wrong->filter(fn (OverwrittenVehicle $vehicle): bool => $vehicle->rechargedOtherTag());
        $notRecharged = $wrong->reject(fn (OverwrittenVehicle $vehicle): bool => $vehicle->rechargedOtherTag());

        $this->section('Wrong TAG, the owner recharged someone else\'s TAG', $recharged);
        $this->section('Wrong TAG, no recharges', $notRecharged);

        foreach ([OverwrittenVehicleVerdictEnum::OK, OverwrittenVehicleVerdictEnum::STAFF] as $verdict) {
            $this->line($verdict->value . ': ' . $this->withVerdict($vehicles, $verdict)->count());
        }

        $this->line(sprintf(
            'Recharges to someone else\'s TAG: %d (%s)',
            $recharged->sum('ownerPaidRechargesWithOtherTag'),
            $recharged->sum('ownerPaidAmountWithOtherTag')
        ));
        $this->line('Report: ' . $this->writeCsv($vehicles));

        if (! $this->option('apply')) {
            $this->info($wrong->count() . ' vehicles would lose the TAG and its balance data. Run again with --apply.');

            return self::SUCCESS;
        }

        $slugs = array_values(array_filter([$vehicles->first()?->tagSlug, ...self::TAG_DATA_SLUGS]));

        foreach ($wrong as $vehicle) {
            $this->clearTag($vehicle, $slugs, $app, $company);
        }

        $this->info($wrong->count() . ' vehicles cleared; their owners enter the TAG again.');

        return self::SUCCESS;
    }

    private function section(string $title, Collection $vehicles): void
    {
        $this->info($title . ': ' . $vehicles->count());
        $rows = $vehicles->map(fn (OverwrittenVehicle $vehicle): array => $this->row($vehicle));
        $this->table(self::COLUMNS, $rows->all());
    }

    private function withVerdict(Collection $vehicles, OverwrittenVehicleVerdictEnum $verdict): Collection
    {
        return $vehicles->filter(fn (OverwrittenVehicle $vehicle): bool => $vehicle->verdict() === $verdict);
    }

    private function clearTag(
        OverwrittenVehicle $vehicle,
        array $slugs,
        Apps $app,
        Companies $company
    ): void {
        $product = Products::getByIdFromCompanyApp($vehicle->productId, $company, $app);

        DB::connection('inventory')->transaction(function () use ($product, $slugs, $vehicle, $app, $company): void {
            $linkedAttributes = Attributes::query()
                ->whereIn('id', ProductsAttributes::where('products_id', $product->getId())->pluck('attributes_id'))
                ->whereIn('slug', $slugs)
                ->get();

            foreach ($linkedAttributes as $attribute) {
                new RemoveAttributeAction($product, $attribute)->execute();
            }

            $this->giveVariantBack($vehicle, $app, $company);
        });
    }

    private function giveVariantBack(OverwrittenVehicle $vehicle, Apps $app, Companies $company): void
    {
        $variant = Variants::getByIdFromCompanyApp($vehicle->variantId, $company, $app);
        $variant->users_id = $vehicle->ownerId;
        $variant->saveQuietly();
    }

    private function row(OverwrittenVehicle $vehicle): array
    {
        return [
            $vehicle->productId,
            $vehicle->slug,
            $vehicle->ownerId,
            $vehicle->writerId,
            $vehicle->overwrittenAt,
            $vehicle->currentTag,
            $vehicle->ownerTag,
            $vehicle->ownerPaidRechargesWithOtherTag,
            $vehicle->ownerPaidAmountWithOtherTag,
            $vehicle->verdict()->value,
        ];
    }

    private function spreadsheetSafe(mixed $cell): mixed
    {
        return is_string($cell) && preg_match('/^[=+\-@]/', $cell) === 1 ? "'" . $cell : $cell;
    }

    private function writeCsv(Collection $vehicles): string
    {
        $path = storage_path('app/movipass-overwritten-vehicles-' . now()->format('Ymd-His') . '.csv');
        $file = fopen($path, 'w');
        fputcsv($file, [...self::COLUMNS, 'recharged_other_tag'], ',', '"', '');

        foreach ($vehicles as $vehicle) {
            $row = [...$this->row($vehicle), $vehicle->rechargedOtherTag() ? 1 : 0];
            $cells = array_map($this->spreadsheetSafe(...), $row);
            fputcsv($file, $cells, ',', '"', '');
        }

        fclose($file);

        return $path;
    }
}
