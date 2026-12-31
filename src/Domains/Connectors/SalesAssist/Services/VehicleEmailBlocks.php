<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\Services;

use Illuminate\Database\Eloquent\Builder;
use Kanvas\Connectors\ChromeData\Services\VehicleOptionsService;
use Kanvas\Connectors\SalesAssist\DataTransferObject\EmailVehicle;
use Kanvas\Connectors\SalesAssist\DataTransferObject\LeadVehicleOfInterest;
use Kanvas\Connectors\SalesAssist\Enums\ConfigurationEnum;
use Kanvas\Connectors\SalesAssist\Enums\LeadCustomFieldEnum;
use Kanvas\Connectors\SalesAssist\PriceDisclosure\Services\VehiclePriceService;
use Kanvas\Connectors\ShortIo\Services\ShortIoConfigurationService;
use Kanvas\Guild\Leads\Contracts\LeadEmailBlocks;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Inventory\Variants\Models\Variants;
use Override;

/**
 * The vehicle the customer asked about, and others on the same lot they may like. With the vehicle
 * gone from the inventory, what is similar is read off the nearest one of its make and model.
 */
final class VehicleEmailBlocks implements LeadEmailBlocks
{
    private const string REQUESTED_VEHICLE = '[REQUESTED VEHICLE]';
    private const string SIMILAR_VEHICLES = '[SIMILAR VEHICLES]';

    private const int SIMILAR_VEHICLES_SHOWN = 4;

    /**
     * New arrivals wait days for their photos, so many of the closest ones may have none.
     */
    private const int SIMILAR_VEHICLES_READ = 40;

    #[Override]
    public function placeholders(): array
    {
        return [self::REQUESTED_VEHICLE, self::SIMILAR_VEHICLES];
    }

    #[Override]
    public function blocksFor(Lead $lead, string $text): array
    {
        $asked = array_filter(
            $this->placeholders(),
            fn (string $placeholder): bool => str_contains($text, $placeholder)
        );

        if ($asked === []) {
            return [];
        }

        $interest = $lead->get(LeadCustomFieldEnum::VEHICLE_OF_INTEREST->value);
        $interest = is_array($interest) ? $interest : [];
        $variant = $this->requestedVariant($lead, $interest);
        $blocks = [];

        if ($variant !== null && in_array(self::REQUESTED_VEHICLE, $asked, true)) {
            $requested = EmailVehicle::fromVariant($variant, $this->pageOf($variant));
            $blocks[self::REQUESTED_VEHICLE] = [
                'html' => $this->render('requested-vehicle', [
                    'vehicle' => $requested,
                    'options' => VehicleOptionsService::forVariant($variant),
                ]),
                'text' => $requested->summary(),
                'items' => [$requested->item()],
            ];
        }

        $similar = in_array(self::SIMILAR_VEHICLES, $asked, true)
            ? $this->similarVehicles($lead, $variant, $interest)
            : [];

        if ($similar !== []) {
            $blocks[self::SIMILAR_VEHICLES] = [
                'html' => $this->render('similar-vehicles', ['vehicles' => $similar]),
                'text' => "Similar vehicles you may like\n" . implode(
                    "\n",
                    array_map(fn (EmailVehicle $vehicle): string => '- ' . $vehicle->summary(), $similar)
                ),
                'items' => array_map(fn (EmailVehicle $vehicle): array => $vehicle->item(), $similar),
            ];
        }

        return $blocks;
    }

    private function requestedVariant(Lead $lead, array $interest): ?Variants
    {
        $vin = VehicleVinService::fromVehicle($interest);
        $variant = $vin !== null ? new VehiclePriceService($lead)->resolveVariant($vin) : null;

        return $variant?->isPublished() ? $variant : null;
    }

    /**
     * The car's page on the dealer's own site when the company has one set, else on our customer site.
     * A car that is not listed on the dealer's default channel is gone, so it has no page on either.
     */
    private function pageOf(Variants $variant): ?string
    {
        $channel = $variant->publishedDefaultChannel();

        if ($channel === null || $variant->sku === null) {
            return null;
        }

        $dealerPage = $this->dealerPageOf($variant);

        if ($dealerPage !== null) {
            return $dealerPage;
        }

        $site = ShortIoConfigurationService::linkPageBaseUrl($variant->app, $variant->company);

        return $site !== ''
            ? $site . '/vehicle/' . rawurlencode($variant->sku) . '?dealer=' . $channel->uuid
            : null;
    }

    /**
     * Null when the template is not usable or the car lacks one of its values: half a URL is a broken link.
     */
    private function dealerPageOf(Variants $variant): ?string
    {
        $template = trim((string) $variant->company->get(ConfigurationEnum::VEHICLE_PAGE_URL->value));

        // With no placeholder every car would open the same page.
        if (! str_starts_with($template, 'https://') || ! str_contains($template, '{')) {
            return null;
        }

        $values = ['vin' => $variant->sku] + EmailVehicle::textAttributes($variant);
        $url = preg_replace_callback(
            '/\{([^{}]*)\}/',
            fn (array $placeholder): string => isset($values[$placeholder[1]])
                ? rawurlencode($values[$placeholder[1]])
                : $placeholder[0],
            $template
        );

        return str_contains((string) $url, '{') ? null : $url;
    }

    /**
     * The nearest in year of the same make and model, one with a price before one without. A CRM may
     * put the drivetrain in the model ("Tacoma 4WD"), which the inventory keeps apart.
     */
    private function nearestOfTheSameModel(Lead $lead, array $interest): ?Variants
    {
        $wanted = LeadVehicleOfInterest::fromCrm($interest);
        $model = preg_replace('/\s+(4WD|AWD|2WD|FWD|RWD|4X4|4X2)$/i', '', (string) $wanted->model);

        if ($wanted->make === null || $model === '') {
            return null;
        }

        return Variants::searchByMultipleAttributes(
            app: $lead->app,
            attributes: [['name' => 'make', 'value' => $wanted->make], ['name' => 'model', 'value' => $model]],
            company: $lead->company
        )
            ->where('products_variants.is_published', true)
            ->with(['attributes', 'channels'])
            ->orderByDesc('products_variants.id')
            ->get()
            ->filter(fn (Variants $variant): bool => $this->loadedValue($variant, 'body') !== null)
            ->sortBy(fn (Variants $variant): array => [
                $variant->defaultChannelPrice() > 0 ? 0 : 1,
                $wanted->year > 0 ? abs($wanted->year - (int) $this->loadedValue($variant, 'year')) : 0,
            ])
            ->first();
    }

    private function loadedValue(Variants $variant, string $slug): mixed
    {
        return $variant->getRelation('attributes')->firstWhere('slug', $slug)?->value;
    }

    /**
     * The same body, closest in price first; the newest arrivals when there is no price to compare.
     *
     * @return list<EmailVehicle>
     */
    private function similarVehicles(Lead $lead, ?Variants $requested, array $interest): array
    {
        $reference = $requested ?? $this->nearestOfTheSameModel($lead, $interest);
        $body = $reference?->getAttributeBySlug('body')?->value;

        if (! is_string($body) || trim($body) === '') {
            return [];
        }

        $price = $reference->defaultChannelPrice() ?? 0.0;
        $candidates = Variants::searchByMultipleAttributes(
            app: $lead->app,
            attributes: [['name' => 'body', 'value' => $body]],
            company: $lead->company
        )
            // The requested one has its own card; the one standing in for it is a suggestion like any other.
            ->when(
                $requested !== null,
                fn (Builder $query): Builder => $query->where('products_variants.id', '!=', $requested->getId())
            )
            ->where('products_variants.is_published', true)
            ->join('products_variants_channels as listing', 'listing.products_variants_id', '=', 'products_variants.id')
            ->join('channels as lot', 'lot.id', '=', 'listing.channels_id')
            ->where('lot.is_default', true)
            ->where('listing.is_deleted', 0)
            ->where('listing.is_published', true)
            ->where('listing.price', '>', 0)
            ->selectRaw('ABS(listing.price - ?) as price_gap', [$price])
            ->when($price > 0, fn (Builder $query): Builder => $query->orderBy('price_gap'))
            ->orderByDesc('products_variants.id')
            ->with('channels')
            ->limit(self::SIMILAR_VEHICLES_READ)
            ->get();

        // Listed from two warehouses, a vehicle comes once per listing.
        return $candidates->unique('id')
            ->lazy()
            ->map(fn (Variants $variant): EmailVehicle => EmailVehicle::fromVariant($variant, $this->pageOf($variant)))
            ->filter(fn (EmailVehicle $vehicle): bool => $vehicle->photos !== [])
            ->take(self::SIMILAR_VEHICLES_SHOWN)
            ->values()
            ->all();
    }

    private function render(string $view, array $data): string
    {
        return trim((string) preg_replace(
            '/\s*\n\s*/',
            ' ',
            view('emails.connectors.sales-assist.' . $view, $data)->render()
        ));
    }
}
