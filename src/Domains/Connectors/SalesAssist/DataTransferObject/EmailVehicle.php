<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SalesAssist\DataTransferObject;

use Baka\Support\Number;
use Baka\Support\Str;
use Kanvas\Filesystem\Enums\MediaTypeEnum;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Inventory\Variants\Models\Variants;

/**
 * A vehicle of the dealer's inventory as an email shows it. Anything the feed left out is null.
 */
final readonly class EmailVehicle
{
    /**
     * Catalogue pictures of the model, not of the car on the lot.
     */
    private const string STOCK_PHOTO_HOST = 'media.chromedata.com';

    /**
     * @param list<string> $photos
     */
    private function __construct(
        public string $title,
        public array $photos,
        public ?string $mileage,
        public ?string $color,
        public ?string $engine,
        public ?string $transmission,
        public ?string $stockNumber,
        public ?string $comments,
        public ?string $link
    ) {
    }

    public static function fromVariant(Variants $variant, ?string $link = null): self
    {
        $attributes = self::textAttributes($variant);
        $text = fn (string $slug): ?string => $attributes[$slug] ?? null;
        $name = implode(' ', array_filter([$text('year'), $text('make'), $text('model'), $text('series')]));
        $miles = (int) str_replace(',', '', (string) $text('odometer'));

        return new self(
            title: $text('make') !== null && $text('model') !== null ? $name : (string) $variant->name,
            photos: self::photosOf($variant),
            mileage: $miles > 0 ? Number::format($miles) . ' miles' : null,
            color: $text('color'),
            engine: $text('engine'),
            transmission: $text('transmission'),
            stockNumber: $text('stock_number'),
            comments: self::plainText((string) $variant->description),
            link: $link,
        );
    }

    /**
     * @return array<string, string|null>
     */
    public static function textAttributes(Variants $variant): array
    {
        return $variant->attributes()->get()->mapWithKeys(
            // Feeds write the same attribute as `stock_number` and as "Stock Number".
            fn ($attribute): array => [
                str_replace('-', '_', (string) $attribute->slug) => is_scalar($attribute->value)
                    ? Str::trimToNull((string) $attribute->value)
                    : null,
            ]
        )->all();
    }

    /**
     * @return array<string, string>
     */
    public function facts(): array
    {
        return array_filter([
            'Mileage' => $this->mileage,
            'Color' => $this->color,
            'Engine' => $this->engine,
            'Transmission' => $this->transmission,
            'Stock number' => $this->stockNumber,
        ]);
    }

    public function summary(): string
    {
        return implode(', ', array_filter([$this->title, $this->mileage, $this->color]))
            . ($this->link !== null ? ': ' . $this->link : '');
    }

    /**
     * @return array{title: string, photo: string|null, photos: list<string>}
     */
    public function item(): array
    {
        return [
            'title' => $this->title,
            'photo' => $this->photos === [] ? null : self::thumbnail($this->photos[0]),
            'photos' => $this->photos,
        ];
    }

    /**
     * The photo host sizes the picture from its URL; another host's URL is left as it is.
     */
    public static function thumbnail(string $photo): string
    {
        return str_replace('/resize/1024x1024/', '/resize/400x400/', $photo);
    }

    /**
     * A feed may send the dealer's comments as HTML.
     */
    private static function plainText(string $html): ?string
    {
        $lines = (string) preg_replace('#<(br|/p|/li|/div)\b[^>]*>#i', "\n", $html);

        return Str::trimToNull(html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @return list<string>
     */
    private static function photosOf(Variants $variant): array
    {
        return $variant->getFiles()
            ->filter(fn (FilesystemEntities $file): bool => MediaTypeEnum::fromExtension((string) $file->file_type)->isImage()
                && ! str_contains((string) $file->url, self::STOCK_PHOTO_HOST))
            ->map(fn (FilesystemEntities $file): string => preg_replace('#^http://#i', 'https://', (string) $file->url))
            ->values()
            ->all();
    }
}
