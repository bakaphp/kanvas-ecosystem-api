<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Apps;

use App\Http\Middleware\KanvasAppKeyMiddleware;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Testing\PendingCommand;
use Kanvas\Apps\Actions\CreateAppKeyAction;
use Kanvas\Apps\DataTransferObject\AppKeyInput;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\AppKeySource;
use Kanvas\Apps\Models\Apps;
use Kanvas\Auth\AppAccessToken;
use Kanvas\Enums\AppEnums;
use Kanvas\Sessions\Models\Sessions;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class AppKeyAllowedIpsTest extends TestCase
{
    private const string ALLOWED = '203.0.113.7';
    private const string OTHER = '198.51.100.20';

    private Apps $currentApp;
    private Users $member;
    private AppKey $appKey;

    protected function setUp(): void
    {
        parent::setUp();

        // One balancer in front, so the last address in X-Forwarded-For is the one we trust.
        config(['kanvas.trusted_proxy_hops' => 1]);

        $this->currentApp = app(Apps::class);
        $this->member = $this->createUser();
        $this->appKey = new CreateAppKeyAction(
            new AppKeyInput('allowed-ips-' . fake()->unique()->uuid(), $this->currentApp, $this->member),
            createUserInApp: false
        )->execute();
    }

    protected function tearDown(): void
    {
        AppKeySource::query()->where('client_id', $this->appKey->client_id)->delete();

        parent::tearDown();
    }

    public function testAKeyWithNoListWorksFromAnywhere(): void
    {
        $this->assertSame(200, $this->statusFrom(self::OTHER));
    }

    public function testAKeyWithAListWorksOnlyFromIt(): void
    {
        $this->allow(self::ALLOWED, '10.20.0.0/16', '2001:db8::/32')->assertExitCode(0);

        foreach ([self::ALLOWED, '10.20.30.40', '2001:db8::5'] as $ip) {
            $this->assertSame(200, $this->statusFrom($ip), $ip);
        }

        foreach ([self::OTHER, '10.21.0.1', '2001:db9::5', ''] as $ip) {
            $this->assertSame(403, $this->statusFrom($ip), $ip);
        }
    }

    public function testAForwardedAddressSentByTheCallerDoesNotCount(): void
    {
        $this->allow(self::ALLOWED);

        $this->assertSame(403, $this->statusFrom(self::ALLOWED . ', ' . self::OTHER));
    }

    public function testARefusedUseIsOnFileButIsNotAUseOfTheKey(): void
    {
        $this->allow(self::ALLOWED);
        app()->offsetUnset(AppKey::class);

        $this->statusFrom(self::OTHER);

        $this->assertSame(
            self::OTHER,
            AppKeySource::query()->where('client_id', $this->appKey->client_id)->sole()->ip
        );
        $this->assertNull($this->storedKey()->last_used_date);
        $this->assertFalse(app()->bound(AppKey::class));
    }

    public function testAnAccessTokenIsNotHeldToTheList(): void
    {
        $this->allow(self::ALLOWED);
        $session = $this->member->createToken('test')->toArray();
        $token = AppAccessToken::issue($this->appKey, Sessions::getById($session['sessionId']))->token;

        $this->assertSame(200, $this->statusFrom(self::OTHER, $token));
    }

    public function testRotatingTheKeyKeepsItsList(): void
    {
        $this->allow(self::ALLOWED);

        $this->artisan('kanvas:app-key-revoke', [...$this->arguments(), '--rotate' => true, '--force' => true])
            ->assertExitCode(0);

        $this->assertSame([self::ALLOWED], $this->storedKey()->allowed_ips);
    }

    public function testTheListIsNotSetWhileCallersCanChooseTheirAddress(): void
    {
        config(['kanvas.trusted_proxy_hops' => 0]);

        $this->allow(self::ALLOWED)->assertExitCode(1);

        $this->assertNull($this->storedKey()->allowed_ips);
    }

    public function testOnlyIpsAndRangesAreAccepted(): void
    {
        foreach (['example.com', '10.0.0.0/33', '0.0.0.0/0', '10.0.0.0/', '2001:db8::/129'] as $value) {
            $this->allow($value)->assertExitCode(1);
        }

        $this->assertNull($this->storedKey()->allowed_ips);
    }

    public function testRemovingTheLastAddressDoesNotOpenTheKey(): void
    {
        $this->allow(self::ALLOWED);

        $this->artisan('kanvas:app-key-allow-ips', [...$this->arguments(), '--remove' => [self::ALLOWED]])
            ->assertExitCode(1);
        $this->assertSame([self::ALLOWED], $this->storedKey()->allowed_ips);

        $this->artisan('kanvas:app-key-allow-ips', [...$this->arguments(), '--clear' => true])->assertExitCode(0);
        $this->assertNull($this->storedKey()->allowed_ips);
    }

    public function testItAsksBeforeRefusingAnAddressInUse(): void
    {
        $this->statusFrom(self::OTHER);
        $question = 'Save the list and refuse them?';

        $this->allow(self::ALLOWED)->expectsConfirmation($question, 'no')->assertExitCode(0);
        $this->assertNull($this->storedKey()->allowed_ips);

        $this->allow(self::ALLOWED)->expectsConfirmation($question, 'yes')->assertExitCode(0);
        $this->assertSame([self::ALLOWED], $this->storedKey()->allowed_ips);
    }

    private function allow(string ...$ranges): PendingCommand
    {
        return $this->artisan('kanvas:app-key-allow-ips', [...$this->arguments(), '--add' => $ranges]);
    }

    private function arguments(): array
    {
        return ['app_id' => $this->currentApp->getId(), '--key' => $this->appKey->client_id];
    }

    private function storedKey(): AppKey
    {
        return AppKey::query()->disableCache()->where('client_id', $this->appKey->client_id)->sole();
    }

    private function statusFrom(string $forwardedFor, ?string $credential = null): int
    {
        $request = Request::create('/graphql', 'POST');
        $request->headers->set(
            AppEnums::KANVAS_APP_KEY_HEADER->getValue(),
            $credential ?? $this->appKey->client_secret_id
        );
        $request->headers->set('X-Forwarded-For', $forwardedFor === '' ? ',' : $forwardedFor);

        return new KanvasAppKeyMiddleware()->handle($request, fn () => new Response())->getStatusCode();
    }
}
