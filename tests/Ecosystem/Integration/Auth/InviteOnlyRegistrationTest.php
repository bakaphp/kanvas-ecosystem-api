<?php

declare(strict_types=1);

namespace Tests\Ecosystem\Integration\Auth;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Enums\AppSettingsEnums;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersInvite;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Serial: it rewrites an app setting every parallel process reads.
 */
#[Group('serial')]
final class InviteOnlyRegistrationTest extends TestCase
{
    private Apps $currentApp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->currentApp = app(Apps::class);
        $this->currentApp->set(AppSettingsEnums::INVITE_ONLY_REGISTRATION->getValue(), 1);
        RateLimiter::clear('register_attempt:' . $this->currentApp->getId() . ':127.0.0.1');
    }

    protected function tearDown(): void
    {
        $this->currentApp->del(AppSettingsEnums::INVITE_ONLY_REGISTRATION->getValue());

        parent::tearDown();
    }

    public function testRegisterIsRefused(): void
    {
        $email = 'signup-' . Str::uuid() . '@kanvas.dev';

        $this->graphQL(
            /** @lang GraphQL */
            'mutation ($data: RegisterInput!) { register(data: $data) { user { id } } }',
            ['data' => [
                'email' => $email,
                'password' => 'a-long-password-1',
                'password_confirmation' => 'a-long-password-1',
            ]]
        )->assertGraphQLErrorMessage('Registration is closed, you need an invitation to join.');

        $this->assertFalse(Users::where('email', $email)->exists());
    }

    public function testAnInvitedPersonCanStillJoin(): void
    {
        Notification::fake();
        $email = 'invited-' . Str::uuid() . '@kanvas.dev';

        $inviteId = $this->graphQL(
            /** @lang GraphQL */
            'mutation ($data: InviteInput!) { inviteUser(input: $data) { id } }',
            ['data' => [
                'email' => $email,
                'firstname' => 'Invited',
                'role_id' => RolesRepository::getByNameFromCompany(
                    RolesEnums::USER->value,
                    auth()->user()->getCurrentCompany()
                )->id,
                'custom_fields' => [],
            ]]
        )->assertGraphQLErrorFree()->json('data.inviteUser.id');

        $this->graphQL(
            /** @lang GraphQL */
            'mutation ($data: CompleteInviteInput!) { processInvite(input: $data) { id } }',
            ['data' => [
                'invite_hash' => UsersInvite::getById($inviteId)->invite_hash,
                'password' => 'a-long-password-1',
                'firstname' => 'Invited',
                'lastname' => 'Person',
            ]]
        )->assertGraphQLErrorFree();

        $this->assertTrue(Users::where('email', $email)->exists());
    }
}
