<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem\Users;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\AccessControlList\Repositories\RolesRepository;
use Kanvas\Apps\Models\Apps;
use Kanvas\Users\Models\AdminInvite;
use Kanvas\Users\Models\Users;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;
use Tests\Traits\CreatesBareApps;

class AdminInviteTest extends TestCase
{
    use ActsAsAppOwner;
    use CreatesBareApps;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAppOwner();
    }

    public function testInviteNewAdmin(): void
    {
        Notification::fake();

        $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        )
        ->assertSuccessful()
        ->assertGraphQLErrorFree()
        ->assertJsonStructure(['data' => ['inviteAdmin' => ['id']]])
        ->assertJsonPath('data.inviteAdmin.invite_hash', null);
    }

    public function testProcessAdminInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteAdmin');

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation processAdminInvite($data: CompleteInviteInput!) {
                processAdminInvite(input: $data)
                {
                   id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => AdminInvite::getById($invite['id'])->invite_hash,
                    'phone_number' => fake()->phoneNumber(),
                ],
            ]
        )->assertSuccessful()
        ->assertSeeText('id');

        $this->assertArrayHasKey('id', $response->json('data.processAdminInvite'));
        $userId = $response->json('data.processAdminInvite.id');
        $user = Users::getById($userId);
        $this->assertEquals($user->email, $invite['email']);
    }

    public function testDeleteInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $invite = $response->json('data.inviteAdmin');

        $this->graphQL( /** @lang GraphQL */
            '
            mutation deleteAdminInvite($id: Int!) {
                deleteAdminInvite(id: $id)
            }',
            [
                'id' => $invite['id'],
            ]
        )->assertSuccessful();
    }

    public function testListInvites(): void
    {
        Notification::fake();

        $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        );

        $this->graphQL( /** @lang GraphQL */
            '
                query adminInvites {
                    adminInvites(first: 10) {
                        data {
                            email,
                            id,
                            invite_hash
                        }
                    }
                }',
            [
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('email')
        ->assertSeeText('invite_hash');
    }

    public function testGetAdminInvite(): void
    {
        Notification::fake();

        $response = $this->graphQL( /** @lang GraphQL */
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data)
                {
                   id,
                   email,
                   invite_hash,
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                ],
            ]
        );

        $invite = $response->json('data.inviteAdmin');

        $response = $this->graphQL( /** @lang GraphQL */
            '
                query getAdminInvite($hash: String!) {
                    getAdminInvite(hash: $hash)
                    {
                        email,
                        invite_hash,
                    }
                }',
            [
                    'hash' => AdminInvite::getById($invite['id'])->invite_hash,
            ]
        )
        ->assertSuccessful()
        ->assertSeeText('email')
        ->assertSeeText('invite_hash');

        $this->assertEquals($response->json('data.getAdminInvite.email'), $invite['email']);
    }

    public function testProcessAdminInviteWithRoleId(): void
    {
        Notification::fake();

        $app = app(Apps::class);
        $scope = RolesEnums::getScope($app, global: true);
        Bouncer::scope()->to($scope);

        $role = RolesRepository::getByNameFromCompany(RolesEnums::USER->value, app: $app);

        $response = $this->graphQL(
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data) {
                    id
                    email
                    invite_hash
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                    'role_id' => $role->id,
                ],
            ]
        )->assertSuccessful();

        $invite = $response->json('data.inviteAdmin');

        $processResponse = $this->graphQL(
            '
            mutation processAdminInvite($data: CompleteInviteInput!) {
                processAdminInvite(input: $data) {
                    id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => AdminInvite::getById($invite['id'])->invite_hash,
                    'phone_number' => fake()->phoneNumber(),
                ],
            ]
        )->assertSuccessful();

        $userId = $processResponse->json('data.processAdminInvite.id');
        $user = Users::getById($userId);

        $this->assertEquals($user->email, $invite['email']);

        Bouncer::scope()->to($scope);
        $this->assertTrue($user->isAn(RolesEnums::USER->value));
    }

    public function testReinviteExistingAdminDoesNotFailOnDuplicateKeyName(): void
    {
        Notification::fake();

        $app = app(Apps::class);
        $email = fake()->email();
        $inviteMutation = '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data) {
                    id
                    email
                    invite_hash
                }
            }';

        $invite = $this->graphQL($inviteMutation, [
            'data' => [
                'email' => $email,
                'firstname' => fake()->firstName(),
                'lastname' => fake()->lastName(),
            ],
        ])->assertSuccessful()->json('data.inviteAdmin');

        $userId = $this->graphQL(
            '
            mutation processAdminInvite($data: CompleteInviteInput!) {
                processAdminInvite(input: $data) {
                    id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => AdminInvite::getById($invite['id'])->invite_hash,
                ],
            ]
        )->assertSuccessful()->json('data.processAdminInvite.id');

        $user = Users::getById($userId);
        $this->assertCount(1, $app->getUserKeys($user));

        $this->graphQL($inviteMutation, [
            'data' => [
                'email' => $email,
                'firstname' => $user->firstname,
                'lastname' => $user->lastname,
            ],
        ])
        ->assertSuccessful()
        ->assertJsonMissing(['message' => 'The name has already been taken.'])
        ->assertJsonPath('data.inviteAdmin.email', $email);

        $this->assertCount(1, $app->getUserKeys($user));
    }

    public function testProcessAdminInviteDefaultsToAdminRole(): void
    {
        Notification::fake();

        $app = app(Apps::class);
        $scope = RolesEnums::getScope($app, global: true);
        Bouncer::scope()->to($scope);

        $response = $this->graphQL(
            '
            mutation inviteAdmin($data: AdminInviteInput!) {
                inviteAdmin(input: $data) {
                    id
                    email
                    invite_hash
                }
            }',
            [
                'data' => [
                    'email' => fake()->email(),
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'custom_fields' => [],
                ],
            ]
        )->assertSuccessful();

        $invite = $response->json('data.inviteAdmin');

        $processResponse = $this->graphQL(
            '
            mutation processAdminInvite($data: CompleteInviteInput!) {
                processAdminInvite(input: $data) {
                    id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => AdminInvite::getById($invite['id'])->invite_hash,
                    'phone_number' => fake()->phoneNumber(),
                ],
            ]
        )->assertSuccessful();

        $userId = $processResponse->json('data.processAdminInvite.id');
        $user = Users::getById($userId);

        Bouncer::scope()->to($scope);
        $this->assertTrue($user->isAn(RolesEnums::ADMIN->value));
    }

    public function testProcessAdminInviteForAnotherAppFromTheKanvasApp(): void
    {
        Notification::fake();

        $requestScope = RolesEnums::getScope(app(Apps::class));
        $invitedApp = $this->createBareApp();
        $invitedScope = RolesEnums::getScope($invitedApp);

        Bouncer::scope()->onceTo(
            $invitedScope,
            fn () => Bouncer::role()->create([
                'name' => RolesEnums::ADMIN->value,
                'title' => RolesEnums::ADMIN->value,
            ])
        );

        $invite = new AdminInvite();
        $invite->fill([
            'invite_hash' => Str::random(50),
            'users_id' => auth()->id(),
            'apps_id' => $invitedApp->getId(),
            'email' => 'invite-' . Str::uuid() . '@kanvas.dev',
        ]);
        $invite->saveOrFail();

        $response = $this->graphQL(
            '
            mutation processAdminInvite($data: CompleteInviteInput!) {
                processAdminInvite(input: $data) {
                    id
                }
            }',
            [
                'data' => [
                    'firstname' => fake()->firstName(),
                    'lastname' => fake()->lastName(),
                    'password' => fake()->password(8),
                    'invite_hash' => $invite->invite_hash,
                ],
            ]
        )->assertSuccessful();

        $this->assertNull($response->json('errors'), (string) $response->getContent());

        $user = Users::getById($response->json('data.processAdminInvite.id'));

        $this->assertSame($requestScope, Bouncer::scope()->get());
        $this->assertTrue(Bouncer::scope()->onceTo($invitedScope, fn () => $user->isAn(RolesEnums::ADMIN->value)));
    }
}
