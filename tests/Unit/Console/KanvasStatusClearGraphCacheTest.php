<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Illuminate\Support\Facades\Redis;
use Override;
use Tests\TestCase;

class KanvasStatusClearGraphCacheTest extends TestCase
{
    // Not the real graph-cache database: flushing that would wipe entries parallel tests just wrote.
    private const int SCRATCH_DATABASE = 15;

    private const string KEY = 'kanvas-status-clear-graph-cache-test';

    #[Override]
    protected function tearDown(): void
    {
        Redis::connection('graph-cache')->del(self::KEY);
        Redis::connection('default')->del(self::KEY);

        parent::tearDown();
    }

    public function testTheOptionEmptiesOnlyTheGraphCacheDatabase(): void
    {
        $this->useGraphCacheDatabase(self::SCRATCH_DATABASE);
        Redis::connection('graph-cache')->hSet(self::KEY, 'files:first:25', 'payload');
        Redis::connection('default')->hSet(self::KEY, 'field', 'value');

        $this->artisan('kanvas:status', ['--clear-graph-cache' => true])
            ->expectsOutputToContain('GraphQL cache cleared')
            ->assertSuccessful();

        $this->assertSame(0, (int) Redis::connection('graph-cache')->exists(self::KEY));
        $this->assertSame(1, (int) Redis::connection('default')->exists(self::KEY));
    }

    public function testNothingIsClearedWithoutTheOption(): void
    {
        $this->useGraphCacheDatabase(self::SCRATCH_DATABASE);
        Redis::connection('graph-cache')->hSet(self::KEY, 'files:first:25', 'payload');

        $this->artisan('kanvas:status')->assertSuccessful();

        $this->assertSame(1, (int) Redis::connection('graph-cache')->exists(self::KEY));
    }

    public function testItRefusesADatabaseAnotherConnectionUses(): void
    {
        $this->useGraphCacheDatabase(self::SCRATCH_DATABASE);
        config([
            'database.redis.cart.url' => null,
            'database.redis.cart.database' => self::SCRATCH_DATABASE,
        ]);
        Redis::connection('graph-cache')->hSet(self::KEY, 'files:first:25', 'payload');

        $this->artisan('kanvas:status', ['--clear-graph-cache' => true])
            ->expectsOutputToContain('Refused')
            ->assertFailed();

        $this->assertSame(1, (int) Redis::connection('graph-cache')->exists(self::KEY));
    }

    public function testItRefusesWhenTheRedisUrlPutsBothConnectionsOnOneDatabase(): void
    {
        $this->useGraphCacheDatabase(self::SCRATCH_DATABASE);
        config(['database.redis.cart' => 'tcp://redis:6379?database=' . self::SCRATCH_DATABASE]);
        Redis::connection('graph-cache')->hSet(self::KEY, 'files:first:25', 'payload');

        $this->artisan('kanvas:status', ['--clear-graph-cache' => true])
            ->expectsOutputToContain('Refused')
            ->assertFailed();

        $this->assertSame(1, (int) Redis::connection('graph-cache')->exists(self::KEY));
    }

    private function useGraphCacheDatabase(int $database): void
    {
        // CI sets REDIS_URL with a database, which would override the one configured here.
        config([
            'database.redis.graph-cache.url' => null,
            'database.redis.graph-cache.database' => $database,
        ]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
}
