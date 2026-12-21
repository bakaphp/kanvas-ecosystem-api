<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;

trait CreatesEventLookups
{
    /**
     * `events` has FKs onto six lookup tables. A seeded DB already has rows; a fresh CI database
     * does not, and `value('id')` on an empty table returns null which casts to 0 and trips the
     * constraint. Create the row when it is missing rather than assuming a seed.
     *
     * @param array<string, mixed> $extra
     */
    protected function eventLookupId(string $table, Companies $company, array $extra = []): int
    {
        $existing = (int) DB::connection('event')->table($table)->value('id');

        if ($existing > 0) {
            return $existing;
        }

        return (int) DB::connection('event')->table($table)->insertGetId([
            'companies_id' => $company->getId(),
            'apps_id' => app(Apps::class)->getId(),
            'users_id' => auth()->user()->getId(),
            'name' => 'Test ' . $table,
            ...$extra,
        ]);
    }
}
