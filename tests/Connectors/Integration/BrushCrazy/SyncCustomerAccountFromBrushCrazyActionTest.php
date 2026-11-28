<?php

declare(strict_types=1);

namespace Tests\Connectors\Integration\BrushCrazy;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\BrushCrazy\Actions\SyncCustomerAccountFromBrushCrazyAction;
use Kanvas\Connectors\BrushCrazy\Enums\CustomFieldEnum;
use Kanvas\Connectors\BrushCrazy\Mappers\CustomerAccountMapper;
use Kanvas\Connectors\BrushCrazy\Support\AccountSync;
use Kanvas\Users\Models\UserCompanyApps;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersAssociatedApps;
use Tests\TestCase;

final class SyncCustomerAccountFromBrushCrazyActionTest extends TestCase
{
    use DatabaseTransactions;

    /** bcrypt of "secret-pass". */
    private const string HASH = '$2y$04$8XyjsVZWwSmI4owWERm4vuNx.k5knFyzw8JPTaHooadcJ5xiGBSLW';

    private const string OTHER_HASH = '$2y$04$Q4kQ3vI2z8V0w5e3l3Yp4uX3eFJ0aW8x9Yb2c1d0e9f8g7h6i5j4k';

    protected $connectionsToTransact = [null, 'ecosystem'];

    private int $bcUserId;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Mail::fake();
        Queue::fake();

        $this->bcUserId = random_int(10_000_000, 99_999_999);
    }

    public function testNewCustomerSignsInWithTheirBrushCrazyPasswordAndHearsNothing(): void
    {
        $user = $this->action()->fromRow($this->row());

        $this->assertNotNull($user);
        $this->assertTrue(Hash::check('secret-pass', $user->getAppProfile(app(Apps::class))->password));
        $this->assertEquals(120, $user->get(CustomerAccountMapper::REWARD_POINTS_FIELD));
        $this->assertEquals(35.0, $user->get(CustomerAccountMapper::PAINT_MONEY_FIELD));
        $this->assertFalse((bool) $user->get(CustomFieldEnum::BRUSHCRAZY_NEEDS_PASSWORD->value));
        $this->assertSame($this->bcUserId, (int) $user->get(CustomFieldEnum::BRUSHCRAZY_USER_ID->value));
        $this->assertSame(
            [$this->bcUserId => $user->getId()],
            SyncCustomerAccountFromBrushCrazyAction::userIdsFor(app(Apps::class), [$this->bcUserId])
        );

        Notification::assertNothingSent();
        Mail::assertNothingSent();
    }

    /**
     * A login queues none of the app-wide user/company recounts, and those listeners are back after.
     */
    public function testANewLoginQueuesNoRecounts(): void
    {
        // Booted first: #[ObservedBy] registers on boot, so an unbooted model has no listeners to compare.
        new UsersAssociatedApps();
        new UserCompanyApps();

        $dispatcher = Model::getEventDispatcher();
        $events = [
            'eloquent.created: ' . UsersAssociatedApps::class,
            'eloquent.updated: ' . UsersAssociatedApps::class,
            'eloquent.created: ' . UserCompanyApps::class,
        ];
        $before = array_map(fn (string $event) => $dispatcher->getRawListeners()[$event] ?? [], $events);

        $this->assertNotSame([], array_filter($before));

        $user = $this->action()->fromRow($this->row(['birthday' => 3]));

        $this->assertNotEmpty($user->uuid);
        $this->assertSame('1900-03-01', substr((string) $user->fresh()->dob, 0, 10));
        Queue::assertNotPushed(CallQueuedListener::class);
        $this->assertSame($before, array_map(fn (string $event) => $dispatcher->getRawListeners()[$event] ?? [], $events));
    }

    /** Someone who signed up on the new site owns their password; BrushCrazy only refreshes balances. */
    public function testCustomerAlreadyInTheAppKeepsTheirPassword(): void
    {
        $first = $this->action()->fromRow($this->row());
        $profile = $first->getAppProfile(app(Apps::class));
        $profile->password = Hash::make('chosen-on-the-site');
        $profile->saveQuietly();

        $again = $this->action()->fromRow($this->row([
            'password' => '$2y$04$Q4kQ3vI2z8V0w5e3l3Yp4uX3eFJ0aW8x9Yb2c1d0e9f8g7h6i5j4k',
            'points' => 150,
        ]));

        $this->assertSame($first->getId(), $again->getId());
        $this->assertTrue(Hash::check('chosen-on-the-site', $again->getAppProfile(app(Apps::class))->password));
        $this->assertEquals(150, $again->get(CustomerAccountMapper::REWARD_POINTS_FIELD));
        $this->assertSame(1, Users::where('email', $this->email())->count());
    }

    /** The chunk preload must hand back the global profile, the one the site checks the password on. */
    public function testAPasswordChangedInBrushCrazyReachesTheSiteLoginThroughThePreload(): void
    {
        $this->action()->fromRow($this->row());
        $changed = $this->row(['password' => self::OTHER_HASH, 'points' => 150]);

        $action = $this->action();
        $action->preload([$changed]);
        $user = $action->fromRow($changed);

        $this->assertSame(self::OTHER_HASH, $user->getAppProfile(app(Apps::class))->password);
        $this->assertEquals(150, $user->get(CustomerAccountMapper::REWARD_POINTS_FIELD));
        $this->assertSame(
            AccountSync::passwordFingerprint(self::OTHER_HASH),
            $user->get(CustomFieldEnum::BRUSHCRAZY_SYNCED_PASSWORD->value)
        );
    }

    /** Two BrushCrazy users with one email in a chunk share one login instead of failing the second. */
    public function testASharedEmailInOneChunkMakesOneLogin(): void
    {
        $first = $this->row();
        $second = $this->row(['id' => $this->bcUserId + 1]);

        $action = $this->action();
        $action->preload([$first, $second]);

        $this->assertSame($action->fromRow($first)->getId(), $action->fromRow($second)->getId());
        $this->assertSame(1, Users::where('email', $this->email())->count());
    }

    /** A phone BrushCrazy cleared stays on the login, so the agreed profile is the login's, not BrushCrazy's. */
    public function testTheAgreedProfileIsWhatTheLoginKept(): void
    {
        $this->action()->fromRow($this->row(['phone_number' => '406-555-0100']));

        $user = $this->action()->fromRow($this->row(['name' => 'Jane Roe', 'phone_number' => null]));
        $user = $user->fresh();
        $site = AccountSync::siteProfile($user, $user->getAppProfile(app(Apps::class)));

        $this->assertSame('Roe', $site['lastname']);
        $this->assertSame('406-555-0100', $site['phone']);
        $this->assertSame(
            AccountSync::profileFingerprint(...$site),
            $user->get(CustomFieldEnum::BRUSHCRAZY_SYNCED_PROFILE->value)
        );
    }

    /** Without an agreed state, a password changed later on the site would look stale and be put back. */
    public function testAKanvasUserFromAnotherAppJoinsAgreeingWithTheirLogin(): void
    {
        $existing = Users::factory()->create(['email' => $this->email()]);

        $user = $this->action()->fromRow($this->row());
        $profile = $user->getAppProfile(app(Apps::class));

        $this->assertSame($existing->getId(), $user->getId());
        $this->assertSame(
            AccountSync::passwordFingerprint(AccountSync::sitePasswordHash($user, $profile)),
            $user->get(CustomFieldEnum::BRUSHCRAZY_SYNCED_PASSWORD->value)
        );
        $this->assertSame(
            AccountSync::profileFingerprint(...AccountSync::siteProfile($user, $profile)),
            $user->get(CustomFieldEnum::BRUSHCRAZY_SYNCED_PROFILE->value)
        );
    }

    public function testWithoutACustomersBranchNoLoginIsMade(): void
    {
        $this->assertNull(new SyncCustomerAccountFromBrushCrazyAction(app(Apps::class))->fromRow($this->row()));
        $this->assertSame(0, Users::where('email', $this->email())->count());
    }

    private function action(): SyncCustomerAccountFromBrushCrazyAction
    {
        return new SyncCustomerAccountFromBrushCrazyAction(
            app(Apps::class),
            branch: auth()->user()->getCurrentCompany()->defaultBranch,
        );
    }

    private function email(): string
    {
        return 'bc-' . $this->bcUserId . '@example.com';
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function row(array $overrides = []): object
    {
        return (object) ($overrides + [
            'id' => $this->bcUserId,
            'name' => 'Jane Doe',
            'display_name' => 'Jane',
            'email' => $this->email(),
            'phone_number' => null,
            'password' => self::HASH,
            'registration_method' => 'Website',
            'birthday' => null,
            'points' => 120,
            'rewards' => '{"amount":3500,"currency":"USD"}',
            'card' => null,
            'deleted_at' => null,
            'created_at' => '2020-01-01 00:00:00',
        ]);
    }
}
