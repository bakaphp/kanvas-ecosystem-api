<?php

declare(strict_types=1);

namespace Tests\Traits;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Kanvas\Apps\Models\Apps;

/**
 * An app or company setting is written to Redis and the ecosystem database, which no transaction rolls
 * back: it is put back by hand, and every test that switches one belongs in the serial group.
 */
trait SwitchesAppSetting
{
    protected function withAppSetting(string $key, bool $enabled, Closure $work): void
    {
        $this->withSetting(
            app(Apps::class),
            $key,
            $enabled ? 1 : null,
            $work
        );
    }

    /**
     * @param Model $holder a model with settings (`HashTableTrait`); a null `$value` removes the setting
     */
    protected function withSetting(
        Model $holder,
        string $key,
        mixed $value,
        Closure $work
    ): void {
        $before = $holder->get($key);
        $value === null ? $holder->del($key) : $holder->set($key, $value);

        try {
            $work();
        } finally {
            $before === null ? $holder->del($key) : $holder->set($key, $before);
        }
    }
}
