<?php

declare(strict_types=1);

namespace Tests\GraphQL\Guild;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Kanvas\AccessControlList\Enums\RolesEnums;
use Kanvas\Approvals\Actions\ApproveAction;
use Kanvas\Approvals\Enums\ApprovalStatusEnum;
use Kanvas\Approvals\Models\ApprovalRequest;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Actions\RequestCampaignApprovalAction;
use Kanvas\Guild\Campaigns\Actions\UpdateUserCampaignAction;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalHandler;
use Kanvas\Guild\Campaigns\Approvals\CampaignApprovalPolicyService;
use Kanvas\Guild\Campaigns\Enums\CampaignApprovalReasonEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignRecipientStatusEnum;
use Kanvas\Guild\Campaigns\Enums\CampaignStatusEnum;
use Kanvas\Guild\Campaigns\Enums\UserCampaignSettingEnum;
use Kanvas\Guild\Campaigns\Jobs\BuildCampaignAudienceJob;
use Kanvas\Guild\Campaigns\Jobs\ProcessCampaignJob;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Guild\Campaigns\Models\CampaignRecipient;
use Kanvas\Guild\Campaigns\Notifications\CampaignNotification;
use Kanvas\Users\Models\Users;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Tests\Traits\MakesCampaignUsers;
use Tests\Traits\MakesTemplates;
use Tests\Traits\MakesUserCampaignTools;

#[Group('serial')]
final class UserCampaignTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCampaignUsers;
    use MakesTemplates;
    use MakesUserCampaignTools;

    protected $connectionsToTransact = ['mysql', 'crm', 'ecosystem', 'intelligence'];

    private const array FILTERS = ['registered_from' => '2031-03-01', 'registered_to' => '2031-03-03'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareUserCampaignTenant();
        $this->sender = auth()->user()->getCurrentCompany();
        $this->tenant->set(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value, $this->sender->getId());
        CampaignApprovalPolicyService::provision($this->tenant, $this->sender)
            ->update(['allow_authority_override' => true]);
        $this->layout = $this->makeTemplate(
            '<main>[body]<a href="{{ unsubscribe_url }}">Unsubscribe</a></main>',
            $this->sender
        );
        $this->body = $this->makeTemplate(
            '<p>Hi [{{ recipient.firstname }}] {{ campaign.cta_label }}</p>',
            $this->sender
        );
        $this->body->addParentTemplate($this->layout);
        $this->body->refresh();
    }

    protected function tearDown(): void
    {
        $this->releaseUserCampaignTenant();

        parent::tearDown();
    }

    public function testTheAudienceSaysHowManyAndWhoIsLeftOutAndWritesNothing(): void
    {
        $this->audienceMember();
        $this->muteMarketing($this->audienceMember());
        $before = $this->campaignsOf($this->sender);

        $audience = $this->data($this->graphQL('
            query($filters: UserCampaignFiltersInput) {
                userCampaignAudience(filters: $filters) {
                    eligible_count samples { first_name email } excluded_count excluded { reason count } size_cap
                }
            }
        ', ['filters' => self::FILTERS]), 'userCampaignAudience');

        $this->assertSame(1, $audience['eligible_count']);
        $this->assertSame([['reason' => 'marketing_disabled', 'count' => 1]], $audience['excluded']);
        $this->assertSame(1, $audience['excluded_count']);
        $this->assertSame(UserCampaignSettingEnum::DEFAULT_SIZE_CAP, $audience['size_cap']);
        $this->assertStringContainsString('*', $audience['samples'][0]['email']);
        $this->assertSame($before, $this->campaignsOf($this->sender));
    }

    public function testThePreviewRendersTheEmailWithoutAWorkingUnsubscribeLink(): void
    {
        $preview = $this->data($this->graphQL('
            query($input: UserCampaignInput!) {
                userCampaignPreview(input: $input) { subject html has_unsubscribe_link }
            }
        ', ['input' => $this->input(['cta_label' => 'Open it'])]), 'userCampaignPreview');

        $this->assertSame('December news', $preview['subject']);
        $this->assertTrue($preview['has_unsubscribe_link']);
        $this->assertStringContainsString('Open it', $preview['html']);
        $this->assertStringContainsString('<main>', $preview['html']);
        $this->assertStringContainsString('href="#"', $preview['html']);
        Notification::assertNothingSent();
    }

    public function testATestGoesTwiceToThePersonAskingAndCreatesNothing(): void
    {
        $before = $this->campaignsOf($this->sender);

        $test = $this->data($this->graphQL('
            mutation($input: UserCampaignInput!) {
                sendUserCampaignTest(input: $input) { sent_to has_unsubscribe_link }
            }
        ', ['input' => $this->input()]), 'sendUserCampaignTest');

        $this->assertSame(auth()->user()->email, $test['sent_to']);
        Notification::assertSentToTimes(auth()->user(), CampaignNotification::class, 2);
        $this->assertSame($before, $this->campaignsOf($this->sender));
    }

    public function testACampaignIsCreatedReviewedApprovedAndOnlyThenSent(): void
    {
        $lastDay = $this->member(profile: ['created_at' => '2031-03-03 22:00:00']);
        $dayAfter = $this->member(profile: ['created_at' => '2031-03-04 01:00:00']);

        $campaign = $this->waitingCampaign();

        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->status);
        $this->assertSame([$lastDay->getId()], $this->recipientIds($campaign));
        $this->assertNotContains($dayAfter->getId(), $this->recipientIds($campaign));

        $page = $this->data($this->graphQL('
            query($id: Mixed!) {
                leadCampaigns(where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        recipient_type cta_label preview_html problem
                        approval_request { id status approvers { user { id } } }
                    }
                }
            }
        ', ['id' => $campaign->getId()]), 'leadCampaigns')['data'][0];

        $this->assertSame('user', $page['recipient_type']);
        $this->assertSame('Go', $page['cta_label']);
        $this->assertStringContainsString('Go', $page['preview_html']);
        $this->assertNull($page['problem']);
        $this->assertSame('pending', $page['approval_request']['status']);
        Queue::assertNotPushed(ProcessCampaignJob::class);

        $this->data($this->graphQL('
            mutation($id: ID!) { approveApprovalRequest(input: { id: $id }) { id status } }
        ', ['id' => $page['approval_request']['id']]), 'approveApprovalRequest');

        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        Queue::assertPushed(ProcessCampaignJob::class, 1);
    }

    public function testAnEditAsksForANewApprovalAndTheOldOneCanNoLongerSend(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $old = $campaign->openApprovalRequest();

        $edited = $this->data($this->graphQL('
            mutation($id: ID!, $input: UpdateUserCampaignInput!) {
                updateUserCampaign(id: $id, input: $input) {
                    status subject cta_label total_recipients approval_request { id }
                }
            }
        ', [
            'id' => $campaign->getId(),
            'input' => ['subject' => 'Better subject', 'filters' => null],
        ]), 'updateUserCampaign');

        $this->assertSame('Better subject', $edited['subject']);
        $this->assertSame('Go', $edited['cta_label']);
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $edited['status']);
        $this->assertSame(1, $edited['total_recipients']);
        $this->assertNotSame((string) $old->getId(), (string) $edited['approval_request']['id']);
        $this->assertSame(ApprovalStatusEnum::CANCELLED, $old->refresh()->status);
        $this->assertSame(
            ['content' => 'Better subject', 'reason' => 'edited'],
            [
                'content' => ApprovalRequest::find($edited['approval_request']['id'])->payload['subject'],
                'reason' => ApprovalRequest::find($edited['approval_request']['id'])->payload['reason'],
            ]
        );

        $this->assertNotNull($this->errorOf($this->graphQL('
            mutation($id: ID!) { approveApprovalRequest(input: { id: $id }) { id } }
        ', ['id' => $old->getId()])));
        Queue::assertNotPushed(ProcessCampaignJob::class);

        new ApproveAction($campaign->refresh()->openApprovalRequest(), auth()->user())->execute();
        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
    }

    public function testAnApprovalAlreadyInFlightWhenTheEditLandsStartsNothing(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $old = $campaign->openApprovalRequest();

        $this->edit($campaign, ['subject' => 'Better subject']);

        try {
            new CampaignApprovalHandler()->handle($old->refresh(), auth()->user());
        } catch (ValidationException) {
        }

        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->refresh()->status);
        Queue::assertNotPushed(ProcessCampaignJob::class);
    }

    public function testAnEditThatStoppedBeforeAskingAgainIsPickedUpByTheSweep(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $old = $campaign->openApprovalRequest();
        Campaign::query()->whereKey($campaign->getId())->update([
            'approval_request_id' => null,
            'updated_at' => now()->subHour(),
        ]);

        $this->artisan('kanvas:campaigns-redispatch-stuck')->assertSuccessful();

        $open = $campaign->refresh()->openApprovalRequest();
        $this->assertNotNull($open);
        $this->assertNotSame($old->getId(), $open->getId());
        $this->assertSame(ApprovalStatusEnum::CANCELLED, $old->refresh()->status);
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->status);
    }

    public function testTwoEditsFromTheSameOldCopyBothStay(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $sameCopy = Campaign::query()->whereKey($campaign->getId())->firstOrFail();

        new UpdateUserCampaignAction($campaign, ['subject' => 'Better subject'])->execute();
        new UpdateUserCampaignAction($sameCopy, ['cta_label' => 'Read it'])->execute();

        $campaign->refresh();
        $this->assertSame('Better subject', $campaign->subject);
        $this->assertSame('Read it', $campaign->ctaLabel());
        $this->assertSame('Better subject', $campaign->openApprovalRequest()->payload['subject']);
    }

    public function testABuildThatCannotBeQueuedLeavesTheCampaignFailedNotBuilding(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $this->mock(Dispatcher::class)
            ->shouldIgnoreMissing()
            ->shouldReceive('dispatch')
            ->andReturnUsing(
                fn (object $job) => $job instanceof BuildCampaignAudienceJob
                    ? throw new RuntimeException('queue down')
                    : null
            );
        $heard = null;

        try {
            new UpdateUserCampaignAction($campaign, ['filters' => ['registered_from' => '2032-05-01']])->execute();
        } catch (RuntimeException $exception) {
            $heard = $exception->getMessage();
        }

        $this->assertSame('queue down', $heard);
        $this->assertSame(CampaignStatusEnum::FAILED->value, $campaign->refresh()->status);
        $this->assertSame('build_failed', $campaign->problem());
    }

    public function testNewFiltersBuildTheListAgainAndNobodyFromTheOldOneStays(): void
    {
        $old = $this->audienceMember();
        $new = $this->member(profile: ['created_at' => '2032-05-05 10:00:00']);
        $campaign = $this->waitingCampaign();
        $staleBuild = Queue::pushed(BuildCampaignAudienceJob::class)->last();
        $this->assertSame([$old->getId()], $this->recipientIds($campaign));

        $edited = $this->data(
            $this->edit($campaign, ['filters' => ['registered_from' => '2032-05-01']]),
            'updateUserCampaign'
        );

        $this->assertSame(CampaignStatusEnum::BUILDING->value, $edited['status']);
        $this->assertSame([], $this->recipientIds($campaign));

        $staleBuild->handle();
        $staleBuild->failed(new RuntimeException('late failure'));
        $this->assertSame([], $this->recipientIds($campaign));
        $this->assertSame(CampaignStatusEnum::BUILDING->value, $campaign->refresh()->status);

        Queue::pushed(BuildCampaignAudienceJob::class)->last()->handle();

        $this->assertSame([$new->getId()], $this->recipientIds($campaign));
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->refresh()->status);
    }

    public function testWhoGetsItCannotChangeOnceSomeoneWasMailed(): void
    {
        $campaign = $this->userCampaign(CampaignStatusEnum::PAUSED);
        $this->campaignRow($campaign, $this->audienceMember(), CampaignRecipientStatusEnum::SENT);

        $this->assertStringContainsString(
            'already went out',
            $this->errorOf($this->edit($campaign, ['filters' => self::FILTERS]))
        );
        $this->assertSame(CampaignStatusEnum::PAUSED->value, $campaign->refresh()->status);
        $this->assertSame(1, $campaign->recipients()->count());
    }

    public function testACampaignThatIsNoLongerWaitingCannotBeEdited(): void
    {
        foreach ([CampaignStatusEnum::BUILDING, CampaignStatusEnum::SENDING, CampaignStatusEnum::CANCELLED] as $status) {
            $campaign = $this->userCampaign($status);

            $this->assertStringContainsString(
                'waiting for approval',
                $this->errorOf($this->edit($campaign, ['subject' => 'Too late']))
            );
            $this->assertSame('Our newsletter', $campaign->refresh()->subject);
        }
    }

    public function testAnEditToATemplateWithoutTheUnsubscribeLinkIsRefusedAndTheApprovalStaysOpen(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $request = $campaign->openApprovalRequest();
        $bare = $this->makeTemplate('<p>No link</p>', $this->sender);

        $this->assertStringContainsString(
            'unsubscribe',
            $this->errorOf($this->edit($campaign, ['template_name' => $bare->name]))
        );
        $this->assertSame(ApprovalStatusEnum::PENDING, $request->refresh()->status);
        $this->assertSame($this->body->name, $campaign->refresh()->template_name);
    }

    public function testAnotherCompanyCannotUseAnyOfIt(): void
    {
        $campaign = $this->userCampaign(CampaignStatusEnum::PENDING_APPROVAL, Companies::factory()->create());
        $this->assertStringContainsString(
            'No campaign',
            $this->errorOf($this->edit($campaign, ['subject' => 'Mine now']))
        );

        $this->tenant->set(UserCampaignSettingEnum::ALLOWED_COMPANY_ID->value, $this->sender->getId() + 1);

        $this->errorOf($this->create());
        $this->errorOf($this->graphQL('{ userCampaignAudience { eligible_count } }'));
        Queue::assertNotPushed(BuildCampaignAudienceJob::class);
    }

    public function testAnyAdminOfTheCompanyCanGiveTheFinalApprovalAndAMemberCannot(): void
    {
        $this->audienceMember();
        $campaign = $this->waitingCampaign();
        $request = $campaign->openApprovalRequest();
        $admin = $this->companyUser(RolesEnums::ADMIN);
        $member = $this->companyUser(RolesEnums::USER);

        $refused = false;

        try {
            new ApproveAction($request, $member)->execute();
        } catch (ValidationException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'A member without the admin role must not approve.');
        $this->assertSame(CampaignStatusEnum::PENDING_APPROVAL->value, $campaign->refresh()->status);

        new ApproveAction($request->refresh(), $admin)->execute();

        $this->assertSame(CampaignStatusEnum::SENDING->value, $campaign->refresh()->status);
        $this->assertSame($admin->getId(), (int) $request->refresh()->resolved_by_users_id);
    }

    private function companyUser(RolesEnums $role): Users
    {
        $user = Users::factory()->create();
        $this->sender->associateUser($user, 1, $this->sender->branch);
        $user->assign($role->value);

        return $user;
    }

    private function input(array $overrides = []): array
    {
        return [
            'template_name' => $this->body->name,
            'subject' => 'December news',
            'filters' => self::FILTERS,
            'cta_label' => 'Go',
            ...$overrides,
        ];
    }

    private function create(): TestResponse
    {
        return $this->graphQL('
            mutation($input: UserCampaignInput!) { createUserCampaign(input: $input) { id status } }
        ', ['input' => $this->input()]);
    }

    private function edit(Campaign $campaign, array $input): TestResponse
    {
        return $this->graphQL('
            mutation($id: ID!, $input: UpdateUserCampaignInput!) {
                updateUserCampaign(id: $id, input: $input) { id status }
            }
        ', ['id' => $campaign->getId(), 'input' => $input]);
    }

    private function waitingCampaign(): Campaign
    {
        $created = $this->data($this->create(), 'createUserCampaign');
        $this->assertSame(CampaignStatusEnum::BUILDING->value, $created['status']);

        Queue::pushed(BuildCampaignAudienceJob::class)->last()->handle();
        $campaign = Campaign::query()->whereKey($created['id'])->firstOrFail();
        new RequestCampaignApprovalAction($campaign, CampaignApprovalReasonEnum::AUDIENCE_BUILT)->execute();

        return $campaign->refresh();
    }

    private function recipientIds(Campaign $campaign): array
    {
        return CampaignRecipient::query()
            ->where('lead_campaigns_id', $campaign->getId())
            ->pluck('recipient_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function data(TestResponse $response, string $field): array
    {
        $response->assertSuccessful();
        $this->assertNull($response->json('errors'), json_encode($response->json()));

        return $response->json('data.' . $field);
    }

    private function errorOf(TestResponse $response): string
    {
        $message = $response->json('errors.0.message');
        $this->assertNotNull($message, json_encode($response->json()));

        return $message;
    }
}
