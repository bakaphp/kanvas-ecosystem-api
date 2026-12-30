<?php

return [
    /*
     * ---------------------------------------------------------------
     * Formatting
     * ---------------------------------------------------------------
     */
    'format_numbers' => env('LARAVEL_CART_FORMAT_VALUES', false),

    'decimals' => env('LARAVEL_CART_DECIMALS', 0),

    'round_mode' => env('LARAVEL_CART_ROUND_MODE', 'down'),

    'dec_point' => env('SHOPPING_DEC_POINT', '.'),

    'thousands_sep' => env('SHOPPING_THOUSANDS_SEP', ','),
    /*
     * ---------------------------------------------------------------
     * Storage
     * ---------------------------------------------------------------
     * Carts live in Redis through Kanvas\Souk\Cart\Drivers\RedisCartDriver. This also mirrors
     * them to the carts table, which the abandoned-cart notifications read.
     */
    'sync_to_database' => true,
];
