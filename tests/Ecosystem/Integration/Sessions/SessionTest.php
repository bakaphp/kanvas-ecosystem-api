<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Sessions;

use Baka\Support\Str;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class SessionTest extends TestCase
{
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'ecosystem'];

    public function testLogout()
    {
        $user = Users::where('id', '>', 0)->first();

        $session = new Sessions();
        $this->assertIsBool($session->end($user, app(Apps::class), Str::uuid()->toString()));
    }

    public function testLogoutFromAllDevices()
    {
        $user = Users::where('id', '>', 0)->first();

        $session = new Sessions();
        $this->assertIsBool($session->end($user, app(Apps::class)));
    }

    public function testUserCanBeSavedAfterStartingASession(): void
    {
        $user = auth()->user()->fresh();
        $user->createToken('session-test');

        $user->firstname = 'Saved after login';
        $user->saveOrFail();

        $this->assertSame('Saved after login', $user->fresh()->firstname);
    }
}
