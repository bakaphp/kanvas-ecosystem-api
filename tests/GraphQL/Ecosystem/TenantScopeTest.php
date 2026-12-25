<?php

declare(strict_types=1);

namespace Tests\GraphQL\Ecosystem;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Jobs\DeleteCompanyJob;
use Kanvas\Companies\Models\Companies;
use Kanvas\Dashboard\Enums\DashboardEnum;
use Kanvas\Event\Events\Jobs\GenerateTimeSlots;
use Kanvas\Event\Events\Models\ScheduleHistory;
use Kanvas\Event\Events\Models\ScheduleRules;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Leads\Models\LeadReceiver;
use Kanvas\Guild\Leads\Models\LeadRotation;
use Kanvas\Intelligence\FollowUp\Models\FollowUp;
use Kanvas\Intelligence\FollowUp\Models\FollowUpDay;
use Kanvas\Intelligence\FollowUp\Models\FollowUpTemplate;
use Kanvas\Inventory\Categories\Models\Categories;
use Kanvas\Inventory\Channels\Models\Channels;
use Kanvas\Inventory\Products\Models\Products;
use Kanvas\Inventory\Variants\Models\Variants;
use Kanvas\Social\Channels\Models\Channel;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\MessagesTypes\Models\MessageType;
use Kanvas\Social\Topics\Models\Topic;
use Kanvas\Social\UsersLists\Models\UserList;
use Kanvas\Souk\Affiliates\Models\Affiliate;
use Kanvas\Souk\Affiliates\Models\AffiliateConversion;
use Kanvas\Souk\Affiliates\Models\AffiliateProgram;
use Kanvas\Souk\Orders\Models\Order;
use Kanvas\Souk\Orders\Models\OrderProvider;
use Kanvas\Souk\Orders\Models\OrderTransitionHistory;
use Kanvas\Souk\Payments\Enums\PaymentStatusEnum;
use Kanvas\Souk\Payments\Models\Payments;
use Kanvas\SystemModules\Repositories\SystemModulesRepository;
use Kanvas\Templates\Models\Templates;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Models\UsersInvite;
use Kanvas\Workflow\Integrations\Models\EntityIntegrationHistory;
use Kanvas\Workflow\Integrations\Models\Status;
use Kanvas\Workflow\Rules\Models\Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use Silber\Bouncer\BouncerFacade as Bouncer;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;
use Tests\Traits\CreatesBareApps;

final class TenantScopeTest extends TestCase
{
    use ActsAsAppOwner;
    use CreatesBareApps;
    use DatabaseTransactions;

    protected $connectionsToTransact = [
        null,
        'ecosystem',
        'crm',
        'social',
        'intelligence',
        'workflow',
        'commerce',
        'event',
        'inventory',
    ];

    private Users $owner;
    private Companies $company;
    private Users $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->customer();
        $this->company = $this->owner->getCurrentCompany();
        $this->outsider = $this->customer();
    }

    public function testALeadReceiverNeedsALogin(): void
    {
        $receiver = $this->receiver();
        Auth::forgetGuards();

        $this->assertRefused($this->deleteReceiver($receiver));
        $this->assertNotNull(LeadReceiver::find($receiver->getId()));
    }

    public function testALeadReceiverBelongsToItsCompany(): void
    {
        $receiver = $this->receiver();

        $this->assertRefused($this->as($this->outsider)->deleteReceiver($receiver));
        $this->as($this->owner)->deleteReceiver($receiver)->assertGraphQLErrorFree();
    }

    public function testALeadRotationBelongsToItsCompany(): void
    {
        $rotation = LeadRotation::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'name' => 'Rotation',
            'hits' => 0,
            'leads_rotations_email' => '',
        ]);
        $delete = 'mutation ($id: ID!) { deleteLeadRotation(id: $id) }';

        $this->assertRefused($this->as($this->outsider)->graphQL($delete, ['id' => $rotation->getId()]));
        $this->as($this->owner)->graphQL($delete, ['id' => $rotation->getId()])->assertGraphQLErrorFree();
    }

    public function testIntegrationHistoryBelongsToItsCompany(): void
    {
        $person = People::withoutSyncingToSearch(
            fn () => People::factory()
                ->withAppId(app(Apps::class)->getId())
                ->withCompanyId($this->company->getId())
                ->create()
        );
        $history = new EntityIntegrationHistory();
        $history->forceFill([
            'entity_namespace' => People::class,
            'entity_id' => $person->getId(),
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'integrations_company_id' => 0,
            'integrations_id' => 0,
            'status_id' => Status::firstOrFail()->getId(),
            'workflow_id' => 0,
        ])->saveQuietly();

        $this->assertRefused($this->as($this->outsider)->history(People::class, $person->getId()));
        $this->assertCount(
            1,
            $this->as($this->owner)
                ->history(People::class, $person->getId())
                ->assertGraphQLErrorFree()
                ->json('data.integrationsByEntityHistory.data')
        );
    }

    /**
     * @return array<string, array{class-string}>
     */
    public static function accountProvider(): array
    {
        return [
            'user' => [Users::class],
            'company' => [Companies::class],
        ];
    }

    #[DataProvider('accountProvider')]
    public function testAnActivityLogBelongsToItsCompany(string $class): void
    {
        $id = $class === Users::class ? $this->owner->getId() : $this->company->getId();

        $this->assertRefused($this->as($this->outsider)->activity($class, $id));
        $this->assertRefused($this->as($this->outsider)->writeActivity($class, $id));
        $this->as($this->owner)->activity($class, $id)->assertGraphQLErrorFree();
        $this->as($this->owner)->writeActivity($class, $id)->assertGraphQLErrorFree();
    }

    public function testFollowUpDaysAndTemplatesBelongToTheirCompany(): void
    {
        $followUp = FollowUp::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'pipelines_id' => 0,
            'name' => 'Follow up',
            'follow_up_type' => 1,
        ]);
        $day = FollowUpDay::create([
            'follow_ups_id' => $followUp->getId(),
            'pipeline_stages_id' => 0,
            'name' => 'Day 1',
            'time_value' => 1,
            'weight' => 1,
        ]);
        $template = FollowUpTemplate::create([
            'follow_up_days_id' => $day->getId(),
            'communication_channel' => 'sms',
            'name' => 'Template',
            'template' => 'Hello',
        ]);
        $list = '{ followUpDays(first: 100) { data { id } } followUpTemplates(first: 100) { data { id } } }';

        $this->as($this->outsider);
        $seen = $this->graphQL($list)->assertGraphQLErrorFree();
        $this->assertEmpty($seen->json('data.followUpDays.data'));
        $this->assertEmpty($seen->json('data.followUpTemplates.data'));

        $deleteTemplate = 'mutation ($id: ID!) { deleteFollowUpTemplate(id: $id) }';
        $deleteDay = 'mutation ($id: ID!) { deleteFollowUpDay(id: $id) }';
        $this->assertRefused($this->graphQL($deleteTemplate, ['id' => $template->getId()]));
        $this->assertRefused($this->graphQL($deleteDay, ['id' => $day->getId()]));

        $this->as($this->owner);
        $own = $this->graphQL($list)->assertGraphQLErrorFree();
        $this->assertSame([(string) $day->getId()], $own->json('data.followUpDays.data.*.id'));
        $this->assertSame([(string) $template->getId()], $own->json('data.followUpTemplates.data.*.id'));
        $this->graphQL($deleteDay, ['id' => $day->getId()])->assertGraphQLErrorFree();
    }

    public function testADraftOrderIsOnlyUpdatedByItsCompany(): void
    {
        $order = $this->draftOrder();
        $update = 'mutation ($id: ID!) { updateDraftOrderStatus(order_id: $id, status: CANCELED) { id } }';

        $this->assertRefused($this->as($this->outsider)->graphQL($update, ['id' => $order->getId()]));
        $this->assertSame('draft', $order->refresh()->status);

        $this->as($this->owner);
        Order::withoutSyncingToSearch(
            fn () => $this->graphQL($update, ['id' => $order->getId()])->assertGraphQLErrorFree()
        );
    }

    public function testAnAdminCannotDeleteACompanyTheyAreNotIn(): void
    {
        Bus::fake([DeleteCompanyJob::class]);
        $delete = 'mutation ($id: ID!) { deleteCompany(id: $id) }';
        $admin = $this->customer(RolesEnums::ADMIN);
        $company = Companies::factory()->create(['users_id' => $this->owner->getId()]);
        $company->associateUser($this->owner, 1, $company->branch()->first() ?? $company->defaultBranch);
        $company->associateApp(app(Apps::class));

        $this->assertRefused($this->as($admin)->graphQL($delete, ['id' => $company->getId()]));
        Bus::assertNotDispatched(DeleteCompanyJob::class);
    }

    #[DataProvider('messageListProvider')]
    public function testAPrivateMessageCannotBeAddedToAnotherUsersList(string $mutation): void
    {
        $private = $this->message(isPublic: 0);
        $public = $this->message(isPublic: 1);
        $list = UserList::withoutSyncingToSearch(fn () => UserList::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->outsider->getCurrentCompany()->getId(),
            'users_id' => $this->outsider->getId(),
            'name' => 'List',
            'description' => '',
            'is_public' => 0,
            'is_default' => 0,
        ]));
        $this->as($this->outsider);

        $this->assertRefused($this->graphQL($mutation, ['list' => $list->getId(), 'id' => $private->getId()]));
        $this->graphQL($mutation, ['list' => $list->getId(), 'id' => $public->getId()])->assertGraphQLErrorFree();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function messageListProvider(): array
    {
        return [
            'message' => ['mutation ($list: ID!, $id: ID!) { addToUserList(users_lists_id: $list, messages_id: $id) }'],
            'entity' => ['mutation ($list: ID!, $id: ID!) {
                addEntityToUserList(entity: { users_lists_id: $list, entity_id: $id, entity_type: "message" })
            }'],
        ];
    }

    public function testADashboardWithoutDefaultsReturnsZeros(): void
    {
        $this->as($this->owner);
        $this->company->del(DashboardEnum::DEFAULT_ENUM->value);

        $fields = $this->graphQL('{ dashboard { name fields } }')
            ->assertGraphQLErrorFree()
            ->json('data.dashboard.fields');

        $this->assertArrayHasKey('total_lead', json_decode($fields, true));
    }

    #[DataProvider('uploadProvider')]
    public function testAFileIsOnlyUploadedToTheCompanysCatalog(string $mutation, string $class): void
    {
        $attributes = $class === Variants::class
            ? ['products_id' => $this->catalogRecord(Products::class)->getId(), 'sku' => Str::random(12)]
            : [];
        $record = $this->catalogRecord($class, $attributes);

        $response = $this->as($this->outsider)->multipartGraphQL(
            [
                'query' => "mutation (\$id: ID!, \$file: Upload!) { $mutation(id: \$id, file: \$file) { id } }",
                'variables' => ['id' => $record->getId(), 'file' => null],
            ],
            ['0' => ['variables.file']],
            ['0' => UploadedFile::fake()->image('scope.jpg')]
        );

        $this->assertStringContainsString('No query results', (string) $response->json('errors.0.message'));
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function uploadProvider(): array
    {
        return [
            'product' => ['uploadFileToProduct', Products::class],
            'variant' => ['uploadFileToVariant', Variants::class],
            'category' => ['uploadFileToCategory', Categories::class],
        ];
    }

    public function testScheduleRulesOnlyUseTheCompanysResources(): void
    {
        Queue::fake([GenerateTimeSlots::class]);
        $this->shareMembership($this->outsider);
        $this->shareMembership($this->owner);
        $create = 'mutation ($input: ScheduleRulesInput!) { createScheduleRules(input: $input) { id } }';
        $update = 'mutation ($id: ID!, $input: ScheduleRulesUpdateInput!) {
            updateScheduleRules(id: $id, input: $input) { id }
        }';
        $rule = fn (Users $user): array => ['input' => [
            'resources_id' => $user->getId(),
            'resources_type' => 'user',
            'start_at' => '2027-01-01 00:00:00',
            'rrule' => 'FREQ=DAILY',
            'slot_duration_min' => 60,
        ]];
        $this->as($this->outsider);

        $this->assertRefused($this->graphQL($create, $rule($this->owner)));
        $id = $this->graphQL($create, $rule($this->outsider))
            ->assertGraphQLErrorFree()
            ->json('data.createScheduleRules.id');

        $this->assertRefused(
            $this->graphQL($update, ['id' => $id, 'input' => ['resources_id' => $this->owner->getId()]])
        );
        $this->graphQL($update, ['id' => $id, 'input' => ['slot_duration_min' => 30]])->assertGraphQLErrorFree();
        $this->assertSame($this->outsider->getId(), (int) ScheduleRules::findOrFail($id)->resources_id);
    }

    public function testScheduleHistoryBelongsToItsCompany(): void
    {
        $entry = ScheduleHistory::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'resources_id' => $this->owner->getId(),
            'resources_type' => Users::class,
            'action' => 'scope',
        ]);

        $this->assertListedOnlyFor('scheduleHistory', $entry->getId());
    }

    public function testAMessageIsOnlyTaggedByItsCompany(): void
    {
        $topic = $this->topic();
        $variables = ['message' => $this->message(isPublic: 1)->getId(), 'topic' => $topic->getId()];
        $attach = 'mutation ($message: ID!, $topic: ID!) {
            attachTopicToMessage(message_id: $message, topic_id: $topic) { id }
        }';
        $detach = 'mutation ($message: ID!, $topic: ID!) {
            detachTopicToMessage(message_id: $message, topic_id: $topic) { id }
        }';

        $this->assertRefused($this->as($this->customer(RolesEnums::ADMIN))->graphQL($attach, $variables));

        $this->as($this->owner)->graphQL($attach, $variables)->assertGraphQLErrorFree();
        $this->assertSame(1, $topic->entities()->count());
        $this->graphQL($detach, $variables)->assertGraphQLErrorFree();
        $this->assertSame(0, $topic->entities()->count());
    }

    public function testAnAdminChangesTheMessagesOfTheirCompanies(): void
    {
        $id = $this->message(isPublic: 1)->getId();
        $update = 'mutation ($id: ID!) { updateMessage(id: $id, input: { is_locked: 0 }) { id } }';
        $delete = 'mutation ($ids: [ID!]!) { deleteMultipleMessages(ids: $ids) }';
        $admin = $this->customer(RolesEnums::ADMIN);

        $this->assertRefused($this->as($admin)->graphQL($update, ['id' => $id]));
        $this->assertRefused($this->graphQL($delete, ['ids' => [$id]]));

        $this->company->associateUserApp($admin, app(Apps::class), 1);
        $this->as($admin)->graphQL($update, ['id' => $id])->assertGraphQLErrorFree();
    }

    public function testAConversionIsCreatedForTheCompanyOfItsAffiliate(): void
    {
        $program = $this->catalogRecord(AffiliateProgram::class);
        $affiliate = new Affiliate();
        $affiliate->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'uuid' => (string) Str::uuid(),
            'name' => 'Scope',
            'email' => 'scope@kanvas.dev',
            'affiliate_programs_id' => $program->getId(),
            'unique_identifier' => Str::random(12),
        ])->saveQuietly();
        $variables = ['input' => [
            'affiliate_id' => $affiliate->getId(),
            'order_id' => $this->draftOrder()->getId(),
            'order_total' => 1,
            'eligible_amount' => 1,
            'commission_type' => 'PERCENTAGE',
            'commission_rate' => 1,
            'commission_amount' => 1,
        ]];
        $create = 'mutation ($input: AffiliateConversionInput!) { createAffiliateConversion(input: $input) { id } }';

        Bouncer::sync($this->owner)->roles([RolesEnums::ADMIN->value]);
        Bouncer::refreshFor($this->owner);

        $this->assertRefused($this->as($this->customer(RolesEnums::ADMIN))->graphQL($create, $variables));
        $this->as($this->owner)->graphQL($create, $variables)->assertGraphQLErrorFree();
    }

    public function testAPrivateMessageIsOnlyCommentedByThoseWhoSeeIt(): void
    {
        $private = $this->message(isPublic: 0);
        $public = $this->message(isPublic: 1);

        $this->assertRefused($this->as($this->outsider)->comment($private));
        $this->comment($public)->assertGraphQLErrorFree();
        $this->as($this->owner)->comment($private)->assertGraphQLErrorFree();
    }

    public function testAReplyStaysOnTheMessageOfItsParent(): void
    {
        $this->as($this->owner);
        $message = $this->message(isPublic: 1);
        $parent = (int) $this->comment($message)->assertGraphQLErrorFree()->json('data.addComment.id');

        $this->assertRefused($this->comment($this->message(isPublic: 1), $parent));
        $this->comment($message, $parent)->assertGraphQLErrorFree();
    }

    public function testACommentIsNotChangedByTheAdminOfAnotherCompany(): void
    {
        $id = $this->as($this->owner)
            ->comment($this->message(isPublic: 1))
            ->assertGraphQLErrorFree()
            ->json('data.addComment.id');
        $delete = 'mutation ($id: ID!) { deleteComment(id: $id) }';

        $this->assertRefused($this->as($this->customer(RolesEnums::ADMIN))->graphQL($delete, ['id' => $id]));
        $this->as($this->owner)->graphQL($delete, ['id' => $id])->assertGraphQLErrorFree();
    }

    public function testAPrivateMessageIsOnlyOpenedByThoseWhoSeeIt(): void
    {
        $message = $this->message(isPublic: 0);
        $view = 'mutation ($id: ID!) { viewMessage(id: $id) }';

        $this->assertRefused($this->as($this->outsider)->graphQL($view, ['id' => $message->getId()]));

        $channel = Channel::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'name' => 'Scope',
            'description' => '',
            'slug' => 'scope-' . Str::random(12),
            'entity_id' => $this->owner->getId(),
            'entity_namespace' => Users::class,
        ]);
        DB::connection('social')->table('channel_users')->insert([
            'channel_id' => $channel->getId(),
            'users_id' => $this->outsider->getId(),
            'roles_id' => 0,
            'created_at' => now(),
        ]);
        $channel->messages()->attach($message->getId(), ['users_id' => $this->owner->getId()]);

        $this->graphQL($view, ['id' => $message->getId()])->assertGraphQLErrorFree();
    }

    public function testAbilitiesAreOnlyReadInYourOwnCompanies(): void
    {
        $this->shareMembership($this->owner);
        $query = 'query ($user: ID!, $company: ID) { getAllAbilities(userId: $user, companyId: $company) }';
        $variables = ['user' => $this->owner->getId(), 'company' => $this->company->getId()];

        $this->assertRefused($this->as($this->outsider)->graphQL($query, $variables));
        $this->as($this->owner)->graphQL($query, $variables)->assertGraphQLErrorFree();
    }

    public function testAnOrderIsOnlyUpdatedByThoseWhoReadIt(): void
    {
        $order = $this->draftOrder();
        $update = 'mutation ($id: ID!) { updateOrder(id: $id, input: { metadata: { scope: 1 } }) { message } }';

        $this->assertRefused(
            $this->as($this->customer(RolesEnums::ADMIN))->graphQL($update, ['id' => $order->getId()])
        );

        Bouncer::sync($this->owner)->roles([RolesEnums::ADMIN->value]);
        Bouncer::refreshFor($this->owner);
        $this->as($this->owner);
        Order::withoutSyncingToSearch(
            fn () => $this->graphQL($update, ['id' => $order->getId()])->assertGraphQLErrorFree()
        );
    }

    public function testOrdersAreReadByTheirCompanyTheirBuyerAndTheirProvider(): void
    {
        $order = $this->draftOrder();
        $reads = fn (Users $user): bool => Order::query()->readableBy($user)->whereKey($order->getId())->exists();
        $colleague = $this->customer();
        $colleague->set(Companies::cacheKey(), $this->company->getId());

        $this->assertTrue($reads($this->owner));
        $this->assertFalse($reads($colleague));
        $this->assertFalse($reads($this->customer(RolesEnums::ADMIN)));
        $this->assertFalse($reads($this->outsider));

        Bouncer::sync($colleague)->roles([RolesEnums::ADMIN->value]);
        Bouncer::refreshFor($colleague);
        $this->assertTrue($reads($colleague));

        OrderProvider::query()->insert([
            'order_id' => $order->getId(),
            'company_id' => $this->outsider->getCurrentCompany()->getId(),
        ]);
        $this->assertTrue($reads($this->outsider));
    }

    public function testAnOrderIsPaidByTheCompanyItBelongsTo(): void
    {
        $order = $this->draftOrder();
        $colleague = $this->customer();
        $colleague->set(Companies::cacheKey(), $this->company->getId());

        $this->assertTrue($this->pays($this->owner, $order));
        $this->assertTrue($this->pays($colleague, $order));
        $this->assertFalse($this->pays($this->outsider, $order));
        $this->assertFalse($this->pays($this->customer(RolesEnums::ADMIN), $order));
        $this->assertTrue($this->pays($this->actingAsAppOwner(), $order));
    }

    public function testOnlyStaffRegistersACashPayment(): void
    {
        $order = $this->draftOrder();
        $this->assertFalse($order->acceptsOfflinePaymentFrom($this->owner));
        $this->assertFalse($order->acceptsOfflinePaymentFrom($this->outsider));

        $this->as($this->owner)->pay($order, ['payment_method' => 'CASH', 'amount' => 500])
            ->assertJsonPath('data.addPaymentToOrder.status', 'error')
            ->assertJsonPath('data.addPaymentToOrder.message', 'Only staff can register a cash payment');
        $this->assertFalse($order->fresh()->isPaid());

        OrderProvider::query()->insert([
            'order_id' => $order->getId(),
            'company_id' => $this->outsider->getCurrentCompany()->getId(),
        ]);
        $this->assertTrue($order->acceptsOfflinePaymentFrom($this->outsider));
    }

    public function testOnlyAdminsAndOperationsOfTheCompanyValidateAPayment(): void
    {
        $colleague = $this->customer();
        $colleague->set(Companies::cacheKey(), $this->company->getId());
        $corporateAdmin = $this->customer(RolesEnums::ADMIN);
        $this->allowToValidatePayments($corporateAdmin);

        $this->assertValidation($this->owner, $this->owner, false);
        $this->assertValidation($colleague, $this->owner, false);
        $this->assertValidation($corporateAdmin, $corporateAdmin, false);

        $this->allowToValidatePayments($colleague);
        $this->assertValidation($colleague, $this->owner, true);

        $companyAdmin = $this->customer(RolesEnums::ADMIN);
        $companyAdmin->set(Companies::cacheKey(), $this->company->getId());
        $this->assertValidation($companyAdmin, $this->owner, true);

        $appOwner = $this->actingAsAppOwner();
        $appOwner->set(Companies::cacheKey(), $this->company->getId());
        $this->assertValidation($appOwner, $this->owner, true);
    }

    public function testOperationsOfTheProviderValidatesAPayment(): void
    {
        $operations = $this->customer();
        $this->allowToValidatePayments($operations);
        $order = $this->draftOrder();
        OrderProvider::query()->insert([
            'order_id' => $order->getId(),
            'company_id' => $operations->getCurrentCompany()->getId(),
        ]);
        $payment = $this->authorizedPayment($order);

        $this->as($operations)->graphQL(
            'mutation ($id: ID!) { validatePaymentByOrder(orderId: $id) { status } }',
            ['id' => $order->getId()]
        )->assertJsonPath('data.validatePaymentByOrder.status', 'success');
        $this->assertSame(PaymentStatusEnum::PAID->value, $payment->fresh()->status);
    }

    private function allowToValidatePayments(Users $user): void
    {
        Bouncer::allow($user)->to('validate-payments');
        Bouncer::refreshFor($user);
    }

    private function authorizedPayment(Order $order): Payments
    {
        return $order->payments()->create([
            'amount' => 500,
            'payment_date' => date('Y-m-d'),
            'concept' => 'hung payment',
            'users_id' => $order->users_id,
            'companies_id' => $order->companies_id,
            'status' => PaymentStatusEnum::AUTHORIZED->value,
        ]);
    }

    private function assertValidation(Users $user, Users $buyer, bool $allowed): void
    {
        $mutations = [
            'validatePaymentByOrder' => 'mutation ($id: ID!) { validatePaymentByOrder(orderId: $id) { status } }',
            'validatePayment' => 'mutation ($id: ID!) { validatePayment(paymentId: $id) { status } }',
        ];

        foreach ($mutations as $name => $mutation) {
            $order = $this->draftOrder();
            $order->updateQuietly(['users_id' => $buyer->getId()]);
            $payment = $this->authorizedPayment($order);
            $id = $name === 'validatePayment' ? $payment->getId() : $order->getId();
            $response = $this->as($user)->graphQL($mutation, ['id' => $id]);

            $this->assertSame($allowed, $response->json("data.{$name}.status") === 'success', $response->getContent());
            $this->assertSame(
                $allowed ? PaymentStatusEnum::PAID->value : PaymentStatusEnum::AUTHORIZED->value,
                $payment->fresh()->status
            );
        }
    }

    public function testABuyerPaysAtLeastWhatIsDue(): void
    {
        $order = $this->draftOrder();
        $order->total_net_amount = 100;
        $order->saveQuietly();

        $this->as($this->owner)->pay($order, ['payment_method' => 'BANK_TRANSFER', 'amount' => 1])
            ->assertJsonPath('data.addPaymentToOrder.status', 'error');
        $this->assertSame(0, $order->payments()->count());
    }

    public function testRefundsCapturesAndVoidsNeedAnAdmin(): void
    {
        foreach (['capturePayment', 'refundPayment', 'voidPayment'] as $mutation) {
            $this->as($this->owner)
                ->graphQL("mutation { {$mutation}(paymentId: 1) { status message } }")
                ->assertJsonPath("data.{$mutation}.message", 'Only administrators can do this.');
        }
    }

    public function testAnOrderIsOnlyDeletedByThoseWhoReadIt(): void
    {
        $order = $this->draftOrder();
        $delete = 'mutation ($id: ID!) { deleteOrder(id: $id) }';

        $this->assertRefused(
            $this->as($this->customer(RolesEnums::ADMIN))->graphQL($delete, ['id' => $order->getId()])
        );
        $this->assertNotNull(Order::query()->notDeleted()->find($order->getId()));
    }

    public function testARoleIsOnlyDeletedInItsApp(): void
    {
        $role = Bouncer::scope()->onceTo(
            RolesEnums::getScope($this->createBareApp()),
            fn () => Bouncer::role()->create(['name' => 'Custom ' . Str::random(8), 'title' => 'Custom'])
        );

        $this->assertRefused(
            $this->as($this->customer(RolesEnums::ADMIN))
                ->graphQL('mutation ($id: ID!) { deleteRole(id: $id) }', ['id' => $role->id])
        );
        $this->assertTrue(DB::table('roles')->where('id', $role->id)->exists());
    }

    public function testARoleIsNotCreatedWhenItsTemplateIsNotInTheApp(): void
    {
        $name = 'Custom ' . Str::random(8);

        $this->assertRefused($this->as($this->customer(RolesEnums::ADMIN))->graphQL(
            'mutation ($input: RoleInput!) { createRole(input: $input) { id } }',
            ['input' => ['name' => $name, 'title' => $name, 'template_id' => 999999999, 'permissions' => []]]
        ));
        $this->assertFalse(DB::table('roles')->where('name', $name)->exists());
    }

    public function testAChannelNameIsOnlyText(): void
    {
        $channel = Channels::withoutEvents(fn () => Channels::forceCreate([
            'uuid' => (string) Str::uuid(),
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'name' => "Ana's store",
            'slug' => Str::random(12),
            'is_default' => 1,
            'is_published' => 1,
        ]));

        $this->graphQL('query ($id: String!) { channelVariants(id: $id) { data { id } } }', ['id' => $channel->uuid])
            ->assertGraphQLErrorFree();
    }

    public function testOrderTransitionsFollowTheirOrder(): void
    {
        $transition = new OrderTransitionHistory();
        $transition->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'order_id' => $this->draftOrder()->getId(),
            'transition_id' => 0,
            'from_status_id' => 0,
            'to_status_id' => 0,
            'changed_by' => $this->owner->getId(),
            'changed_at' => now(),
        ])->saveQuietly();

        $this->assertListedOnlyFor('orderTransitionHistory', $transition->getId());
    }

    public function testAffiliateConversionsBelongToTheCompanyOfTheAffiliate(): void
    {
        $program = new AffiliateProgram();
        $program->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'uuid' => (string) Str::uuid(),
            'name' => 'Scope',
            'slug' => 'scope-' . Str::random(12),
        ])->saveQuietly();
        $affiliate = new Affiliate();
        $affiliate->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'uuid' => (string) Str::uuid(),
            'name' => 'Scope',
            'email' => 'scope@kanvas.dev',
            'affiliate_programs_id' => $program->getId(),
            'unique_identifier' => Str::random(12),
        ])->saveQuietly();
        $conversion = new AffiliateConversion();
        $conversion->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'uuid' => (string) Str::uuid(),
            'affiliates_id' => $affiliate->getId(),
            'orders_id' => $this->draftOrder()->getId(),
            'order_total' => 1,
            'eligible_amount' => 1,
            'commission_type' => 'percentage',
            'commission_rate' => 1,
            'commission_amount' => 1,
        ])->saveQuietly();
        $id = $conversion->getId();
        $delete = 'mutation ($id: ID!) { deleteAffiliateConversion(id: $id) }';

        $this->assertListedOnlyFor('affiliateConversions', $id);
        $this->assertSame([], $this->as($this->outsider)->searchedConversions($conversion));
        $this->assertSame([(string) $id], $this->as($this->owner)->searchedConversions($conversion));
        $this->assertRefused($this->as($this->customer(RolesEnums::ADMIN))->graphQL($delete, ['id' => $id]));
    }

    #[DataProvider('sharedListProvider')]
    public function testSharedListsHideOtherCompanies(string $query, string $class, array $attributes): void
    {
        $create = function (int $companyId) use ($class, $attributes): int {
            $record = new $class();
            $record->forceFill([
                ...$attributes,
                'apps_id' => app(Apps::class)->getId(),
                'companies_id' => $companyId,
                'name' => 'scope-' . Str::random(12),
            ])->saveQuietly();

            return $record->getId();
        };
        $company = $create($this->company->getId());
        $global = $create(0);

        $this->assertListedOnlyFor($query, $company);
        $this->assertSame([], $this->as($this->customer(RolesEnums::ADMIN))->listed($query, $company));
        $this->assertSame([(string) $global], $this->as($this->outsider)->listed($query, $global));
    }

    /**
     * @return array<string, array{string, class-string, array<string, mixed>}>
     */
    public static function sharedListProvider(): array
    {
        return [
            'rules' => ['rules', Rule::class, [
                'systems_modules_id' => 1,
                'pattern' => '1',
                'params' => [],
            ]],
            'templates' => ['templates', Templates::class, ['users_id' => 1, 'template' => 'scope']],
        ];
    }

    public function testAnInviteIsOnlyListedForItsSenderAndTheAdmins(): void
    {
        $invite = new UsersInvite();
        $invite->forceFill([
            'invite_hash' => Str::random(30),
            'users_id' => $this->owner->getId(),
            'companies_id' => $this->company->getId(),
            'companies_branches_id' => $this->company->defaultBranch->getId(),
            'role_id' => 1,
            'apps_id' => app(Apps::class)->getId(),
            'email' => 'scope@kanvas.dev',
        ])->saveQuietly();
        $colleague = $this->customer();
        $colleague->set(Companies::cacheKey(), $this->company->getId());
        $id = $invite->getId();

        $this->assertSame([], $this->as($colleague)->listed('usersInvites', $id));
        $this->assertSame([(string) $id], $this->as($this->owner)->listed('usersInvites', $id));

        Bouncer::sync($colleague)->roles([RolesEnums::ADMIN->value]);
        Bouncer::refreshFor($colleague);
        $this->assertSame([(string) $id], $this->as($colleague)->listed('usersInvites', $id));
    }

    private function as(Users $user): self
    {
        $this->actingAs($user, 'api');

        return $this;
    }

    private function customer(RolesEnums $role = RolesEnums::USER): Users
    {
        $user = $this->createUser();
        Bouncer::sync($user)->roles([$role->value]);
        Bouncer::refreshFor($user);
        $this->assertFalse($user->isAppOwner());

        return $user;
    }

    /**
     * Users reads through `mysql` and its memberships are written through `ecosystem`: same database,
     * two open transactions, so a join from users cannot see the row the signup wrote.
     */
    private function shareMembership(Users $user): void
    {
        DB::connection('mysql')->table('users_associated_company')->insert([
            'users_id' => $user->getId(),
            'companies_id' => $user->getCurrentCompany()->getId(),
            'companies_branches_id' => 999999999,
            'identify_id' => $user->getId(),
            'user_active' => 1,
            'user_role' => 1,
        ]);
    }

    private function assertRefused(TestResponse $response): void
    {
        // A resolver error has a path. A query the schema rejects has none, and proves nothing.
        $this->assertNotNull($response->json('errors.0.path'), $response->getContent());
    }

    private function receiver(): LeadReceiver
    {
        return LeadReceiver::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'companies_branches_id' => $this->company->defaultBranch->getId(),
            'users_id' => $this->owner->getId(),
            'agents_id' => 0,
            'rotations_id' => 0,
            'leads_sources_id' => 0,
            'lead_types_id' => 0,
            'name' => 'Receiver',
            'source_name' => 'test',
            'is_default' => 0,
        ]);
    }

    private function deleteReceiver(LeadReceiver $receiver): TestResponse
    {
        return $this->graphQL('mutation ($id: ID!) { deleteLeadReceiver(id: $id) }', ['id' => $receiver->getId()]);
    }

    private function history(string $class, int $id): TestResponse
    {
        return $this->graphQL(
            'query ($module: String!, $id: ID!) {
                integrationsByEntityHistory(system_module_uuid: $module, entity_id: $id) { data { created_at } }
            }',
            ['module' => $this->moduleUuid($class), 'id' => $id]
        );
    }

    private function activity(string $class, int $id): TestResponse
    {
        return $this->graphQL(
            'query ($module: String!, $id: Int!) {
                getActivityLog(system_module_uuid: $module, entity_id: $id) { data { id } }
            }',
            ['module' => $this->moduleUuid($class), 'id' => $id]
        );
    }

    private function writeActivity(string $class, int $id): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: ActivityLogInput!) { createActivityLog(input: $input) { id } }',
            ['input' => [
                'system_module_uuid' => $this->moduleUuid($class),
                'entity_id' => $id,
                'log_name' => 'scope',
                'description' => 'scope',
                'properties' => ['key' => 'value'],
            ]]
        );
    }

    private function moduleUuid(string $class): string
    {
        return SystemModulesRepository::getByModelName($class, app(Apps::class))->uuid;
    }

    private function pays(Users $user, Order $order): bool
    {
        try {
            return Order::getPayableById($order->getId(), $user, app(Apps::class))->is($order);
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    private function pay(Order $order, array $input): TestResponse
    {
        return $this->graphQL(
            'mutation ($id: ID!, $input: PaymentInput!) {
                addPaymentToOrder(orderID: $id, input: $input) { status message }
            }',
            ['id' => $order->getId(), 'input' => $input]
        );
    }

    /**
     * @template T of Model
     * @param class-string<T> $class
     * @return T
     */
    private function catalogRecord(string $class, array $attributes = []): Model
    {
        $record = new $class();
        $record->forceFill([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'uuid' => (string) Str::uuid(),
            'name' => 'Scope',
            'slug' => 'scope-' . Str::random(12),
            ...$attributes,
        ])->saveQuietly();

        return $record;
    }

    private function draftOrder(): Order
    {
        $app = app(Apps::class);

        return Order::withoutSyncingToSearch(
            fn () => Order::factory()
                ->withAppId($app->getId())
                ->withCompanyId($this->company->getId())
                ->withUserId($this->owner->getId())
                ->create([
                    'region_id' => 0,
                    'people_id' => 0,
                    'status' => 'draft',
                ])
        );
    }

    private function message(int $isPublic): Message
    {
        $message = Message::factory()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'message_types_id' => MessageType::factory()->create()->getId(),
        ]);
        $message->forceFill(['is_public' => $isPublic, 'is_locked' => 0])->saveQuietly();

        return $message->refresh();
    }

    private function assertListedOnlyFor(string $query, int $id): void
    {
        $this->assertSame([], $this->as($this->outsider)->listed($query, $id));
        $this->assertSame([(string) $id], $this->as($this->owner)->listed($query, $id));
    }

    /**
     * @return array<int, string>
     */
    private function listed(string $query, int $id): array
    {
        return $this->graphQL(
            "query (\$id: Mixed!) {
                $query(first: 100, where: { column: ID, operator: EQ, value: \$id }) { data { id } }
            }",
            ['id' => $id]
        )->assertGraphQLErrorFree()->json("data.$query.data.*.id");
    }

    /**
     * @return array<int, string>
     */
    private function searchedConversions(AffiliateConversion $conversion): array
    {
        return $this->graphQL(
            'query ($search: String!) { affiliateConversions(search: $search, first: 100) { data { id } } }',
            ['search' => $conversion->uuid]
        )->assertGraphQLErrorFree()->json('data.affiliateConversions.data.*.id');
    }

    private function comment(Message $message, ?int $parentId = null): TestResponse
    {
        return $this->graphQL(
            'mutation ($input: CommentInput!) { addComment(input: $input) { id } }',
            ['input' => [
                'message_id' => $message->getId(),
                'comment' => 'scope',
                ...($parentId !== null ? ['parent_id' => $parentId] : []),
            ]]
        );
    }

    private function topic(): Topic
    {
        return Topic::create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'name' => 'Scope',
            'slug' => 'scope-' . Str::random(12),
            'weight' => 0,
            'is_feature' => 0,
            'status' => 1,
        ]);
    }
}
