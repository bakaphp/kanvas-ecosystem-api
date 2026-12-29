<?php

declare(strict_types=1);

namespace Kanvas\Scribe\SalesOrders\Intake\Enums;

/**
 * A PO line's worst problem, ordered from worst to fine: a line keeps every flag, its status is the first
 * of these that applies.
 */
enum CustomerPoLineStatusEnum: string
{
    case UNREADABLE = 'unreadable';
    case UNKNOWN_ITEM = 'unknown_item';
    case OUT_OF_STOCK = 'out_of_stock';
    case SHORT = 'short';
    case PRICE_MISSING = 'price_missing';
    case PRICE_UNVERIFIED = 'price_unverified';
    case PRICE_MISMATCH = 'price_mismatch';
    case NEEDS_CONFIRMATION = 'needs_confirmation';
    case OK = 'ok';

    public const array STOCK_FLAGS = [self::OUT_OF_STOCK->value, self::SHORT->value];

    /**
     * @param list<string> $flags
     */
    public static function worstOf(array $flags): self
    {
        foreach (self::cases() as $status) {
            if ($status !== self::OK && in_array($status->value, $flags, true)) {
                return $status;
            }
        }

        return self::OK;
    }

    /**
     * A line in this state has no product to put on the order, so it waits until a person resolves it.
     */
    public function isUnresolved(): bool
    {
        return $this === self::UNREADABLE || $this === self::UNKNOWN_ITEM;
    }
}
