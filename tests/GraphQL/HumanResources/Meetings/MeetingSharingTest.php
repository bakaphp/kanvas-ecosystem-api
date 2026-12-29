<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Enums\AppEnums;
use Kanvas\HumanResources\Meetings\Deliveries\Models\MeetingDelivery;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingInsightsAction;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingNoteAction;
use Kanvas\HumanResources\Meetings\Notes\DataTransferObject\MeetingNote as MeetingNoteData;
use Kanvas\HumanResources\Meetings\Notes\Enums\MeetingNoteKindEnum;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Sharing\Actions\GetMeetingByShareTokenAction;
use Kanvas\HumanResources\Meetings\Sharing\Actions\ShareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Sharing\Models\MeetingShare;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\CreateMeetingTranscriptAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\StoreMeetingTranscriptSegmentsAction;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\Intelligence\Agents\Neuron\Tools\HumanResources\GetMeetingTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\HumanResources\SearchMeetingsTool;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\ActsAsAppOwner;

class MeetingSharingTest extends TestCase
{
    use ActsAsAppOwner;
    use DatabaseTransactions;

    protected $connectionsToTransact = [null, 'hr', 'crm'];

    private Users $owner;
    private Companies $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = auth()->user();
        $this->company = $this->owner->getCurrentCompany();
    }

    /**
     * Every request names its company: the location a request binds outlives it inside one test.
     */
    private function ask(Users $as, string $query, array $variables = [], ?Companies $in = null): TestResponse
    {
        $this->actingAs($as, 'api');

        return $this->graphQL($query, $variables, [], [
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => ($in ?? $this->company)->branch->uuid,
        ]);
    }

    private function colleague(): Users
    {
        $user = $this->createUser();
        $this->company->associateUser($user, 1, $this->company->branch);
        $this->company->associateUserApp($user, app(Apps::class), 1);

        return $user;
    }

    private function meeting(
        Users $of,
        string $title = 'Weekly sync',
        MeetingVisibilityEnum $visibility = MeetingVisibilityEnum::PRIVATE,
    ): Meeting {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => $of->getId(),
            'title' => $title,
            'visibility' => $visibility->value,
            'started_at' => '2026-11-14 10:00:00',
        ]);
    }

    /**
     * A meeting with everything a reader may open, and a delivery, which only its owner may.
     */
    private function recordedMeeting(Users $of, string $title = 'Client call'): Meeting
    {
        $meeting = $this->meeting($of, $title);

        new AttachMeetingRecordingAction(
            MeetingRecordingData::from($meeting, [
                'storage_key' => 'meetings/' . $meeting->uuid . '/audio.webm',
                'mime_type' => 'audio/webm',
                'size_bytes' => 1000,
                'sha256' => hash('sha256', $meeting->uuid),
            ]),
        )->execute();

        $transcript = new StoreMeetingTranscriptSegmentsAction(
            new CreateMeetingTranscriptAction(
                new MeetingTranscriptData($meeting, 'gemini', 'gemini-transcribe-1'),
            )->execute(),
            [
                ['text' => 'Welcome everybody.', 'speaker_label' => 'spk:0', 'start_ms' => 0, 'end_ms' => 4000],
                ['text' => 'We still owe them the Quillbrook contract.', 'speaker_label' => 'spk:1', 'start_ms' => 5000, 'end_ms' => 9000],
            ],
        )->execute();

        new SaveMeetingInsightsAction($transcript, [
            'headline' => 'Quillbrook review',
            'overview' => 'The team went over the Quillbrook account.',
            'key_points' => ['Quillbrook renews in May'],
            'decisions' => [],
            'key_questions' => [],
            'chapters' => [],
            'action_items' => [['text' => 'Send the Quillbrook contract', 'owner' => 'Marta', 'due_at' => null, 'at_ms' => 5000]],
            'sentiment' => 'positive',
            'score' => 80,
        ])->execute();

        new SaveMeetingNoteAction(new MeetingNoteData($meeting, 'My own jottings', MeetingNoteKindEnum::MANUAL))->execute();
        new SaveMeetingNoteAction(
            new MeetingNoteData($meeting, 'The written report', MeetingNoteKindEnum::ENHANCED, $transcript),
        )->execute();

        MeetingDelivery::query()->create([
            'meetings_id' => $meeting->getId(),
            'target' => 'company_knowledge',
            'target_id' => 0,
            'status' => 'delivered',
            'reason' => 'Uploaded',
        ]);

        return $meeting->refresh();
    }

    private function shareWith(Meeting $meeting, Users $user): MeetingShare
    {
        return new ShareMeetingAction(
            MeetingShareData::from($meeting, ['user_id' => $user->getId()]),
        )->execute();
    }

    private function share(Meeting $meeting, array $input): TestResponse
    {
        return $this->ask($this->owner, '
            mutation($id: ID!, $input: ShareMeetingInput!) {
                shareMeeting(meeting_id: $id, input: $input) {
                    id email is_guest token expires_at user { id } shared_by { id }
                }
            }
        ', ['id' => $meeting->getId(), 'input' => $input]);
    }

    private function setVisibility(Meeting $meeting, string $visibility): TestResponse
    {
        return $this->ask($this->owner, '
            mutation($id: ID!, $visibility: MeetingVisibility!) {
                setMeetingVisibility(meeting_id: $id, visibility: $visibility) { id visibility shares { id } }
            }
        ', ['id' => $meeting->getId(), 'visibility' => $visibility]);
    }

    /**
     * @return list<string> the ids listed, newest first
     */
    private function listed(Users $as, ?string $scope = null, ?Companies $in = null): array
    {
        return $this->ask(
            $as,
            'query { meetings(first: 100, ' . ($scope !== null ? 'scope: ' . $scope . ', ' : '')
                . 'orderBy: [{ column: ID, order: DESC }]) { data { id } } }',
            in: $in,
        )->assertSuccessful()->json('data.meetings.data.*.id');
    }

    private function guest(string $token): TestResponse
    {
        Auth::forgetGuards();

        return $this->graphQL('
            query($token: String!) {
                sharedMeeting(token: $token) {
                    uuid
                    title
                    status
                    owner_name
                    recording { mime_type size_bytes }
                    transcript { version speakers { provider_label } segments { data { position text } } }
                    note { body }
                    insights { headline action_items { text } }
                }
            }
        ', ['token' => $token]);
    }

    public function testTheDefaultListIsStillOnlyMyOwnMeetings(): void
    {
        $colleague = $this->colleague();
        $mine = $this->meeting($this->owner);
        $published = $this->meeting($colleague, 'Published', MeetingVisibilityEnum::COMPANY);
        $given = $this->meeting($colleague, 'Given');
        $this->shareWith($given, $this->owner);

        $rows = $this->ask($this->owner, '
            query { meetings(first: 100, orderBy: [{ column: ID, order: DESC }]) {
                data { id visibility is_owner shares { id } }
            } }
        ')->assertSuccessful()->json('data.meetings.data');
        $ids = array_column($rows, 'id');

        $this->assertContains((string) $mine->getId(), $ids);
        $this->assertNotContains((string) $published->getId(), $ids);
        $this->assertNotContains((string) $given->getId(), $ids);
        $this->assertSame(
            ['id' => (string) $mine->getId(), 'visibility' => 'PRIVATE', 'is_owner' => true, 'shares' => []],
            collect($rows)->firstWhere('id', (string) $mine->getId())
        );
        $this->assertSame($ids, $this->listed($this->owner, 'MINE'));
    }

    public function testEachScopeListsItsOwnSlice(): void
    {
        $colleague = $this->colleague();
        $mine = (string) $this->meeting($this->owner)->getId();
        $minePublished = (string) $this->meeting($this->owner, 'Mine, published', MeetingVisibilityEnum::COMPANY)->getId();
        $given = $this->meeting($colleague, 'Given');
        $this->shareWith($given, $this->owner);
        $given = (string) $given->getId();
        $published = (string) $this->meeting($colleague, 'Published', MeetingVisibilityEnum::COMPANY)->getId();
        $theirs = (string) $this->meeting($colleague, 'Theirs alone')->getId();
        $all = [$mine, $minePublished, $given, $published, $theirs];
        $slice = fn (string $scope): array => array_values(array_intersect($all, $this->listed($this->owner, $scope)));

        $this->assertSame([$mine, $minePublished], $slice('MINE'));
        $this->assertSame([$given], $slice('SHARED_WITH_ME'));
        $this->assertSame([$minePublished, $published], $slice('COMPANY'));
        $this->assertSame([$mine, $minePublished, $given, $published], $slice('ALL'));

        $owned = $this->ask($this->owner, 'query { meetings(first: 100, scope: ALL) { data { id is_owner } } }')
            ->assertSuccessful()
            ->json('data.meetings.data');
        $owned = collect($owned)->pluck('is_owner', 'id');
        $this->assertTrue($owned[$mine]);
        $this->assertFalse($owned[$given]);
        $this->assertFalse($owned[$published]);
    }

    public function testASharedUserReadsTheMeetingAndEveryWriteIsRefused(): void
    {
        $colleague = $this->colleague();
        $meeting = $this->recordedMeeting($this->owner);
        $id = $meeting->getId();
        $transcript = $meeting->latestTranscript;
        $speaker = $transcript->speakers()->firstOrFail();
        $item = $meeting->actionItems()->firstOrFail();

        $this->assertNotContains((string) $id, $this->listed($colleague, 'ALL'));

        $share = $this->share($meeting, ['user_id' => $colleague->getId()])->assertSuccessful()->json('data.shareMeeting');
        $this->assertSame((string) $colleague->getId(), $share['user']['id']);
        $this->assertSame((string) $this->owner->getId(), $share['shared_by']['id']);
        $this->assertFalse($share['is_guest']);
        $this->assertNull($share['token']);
        $this->assertSame(MeetingVisibilityEnum::SHARED, $meeting->refresh()->visibility);

        $read = $this->ask($colleague, '
            query($id: Mixed) {
                meetings(scope: SHARED_WITH_ME, where: { column: ID, operator: EQ, value: $id }) {
                    data {
                        title
                        visibility
                        is_owner
                        user { id }
                        recording { mime_type }
                        latest_transcript { version speakers { provider_label } segments { data { text } } }
                        notes { kind body }
                        insights { headline action_items { text is_done } }
                        deliveries { id }
                        shares { id }
                    }
                }
            }
        ', ['id' => $id])->assertSuccessful()->json('data.meetings.data.0');

        $this->assertSame('Client call', $read['title']);
        $this->assertSame('SHARED', $read['visibility']);
        $this->assertFalse($read['is_owner']);
        $this->assertSame((string) $this->owner->getId(), $read['user']['id']);
        $this->assertSame('audio/webm', $read['recording']['mime_type']);
        $this->assertCount(2, $read['latest_transcript']['speakers']);
        $this->assertSame('Welcome everybody.', $read['latest_transcript']['segments']['data'][0]['text']);
        $this->assertEqualsCanonicalizing(['MANUAL', 'ENHANCED'], array_column($read['notes'], 'kind'));
        $this->assertSame('Send the Quillbrook contract', $read['insights']['action_items'][0]['text']);
        $this->assertSame([], $read['deliveries'], 'Where it was delivered is the owner\'s to see');
        $this->assertSame([], $read['shares'], 'Who else it is shared with is the owner\'s to see');

        $segments = $this->ask($colleague, '
            query($id: ID!) { meetingTranscriptSegments(transcript_id: $id) { data { text } } }
        ', ['id' => $transcript->getId()])->assertSuccessful()->json('data.meetingTranscriptSegments.data');
        $this->assertCount(2, $segments);

        $ownerSees = $this->ask($this->owner, '
            query($id: Mixed) {
                meetings(where: { column: ID, operator: EQ, value: $id }) {
                    data { deliveries { id } shares { id token user { id } } }
                }
            }
        ', ['id' => $id])->assertSuccessful()->json('data.meetings.data.0');
        $this->assertCount(1, $ownerSees['deliveries']);
        $this->assertSame([['id' => $share['id'], 'token' => null, 'user' => ['id' => (string) $colleague->getId()]]], $ownerSees['shares']);

        $noMeeting = 'No meeting found with ID ' . $id;
        $noTranscript = 'No meeting transcript found with ID ' . $transcript->getId();
        $writes = [
            [$noMeeting, 'mutation($id: ID!) { updateMeeting(id: $id, input: { title: "Hijacked" }) { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { startMeetingRecordingUpload(meeting_id: $id, mime_type: "audio/webm") { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { createMeetingTranscript(meeting_id: $id, input: { provider: "gemini", model: "x" }) { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { saveMeetingNote(meeting_id: $id, input: { body: "Planted" }) { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { deliverMeeting(meeting_id: $id, input: { target: COMPANY_KNOWLEDGE }) { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { setMeetingVisibility(meeting_id: $id, visibility: COMPANY) { id } }', $id],
            [$noMeeting, 'mutation($id: ID!) { shareMeeting(meeting_id: $id, input: { email: "friend@example.com" }) { id token } }', $id],
            [$noMeeting, 'mutation($id: ID!) { unshareMeeting(meeting_id: $id, share_id: ' . $share['id'] . ') }', $id],
            [$noTranscript, 'mutation($id: ID!) { updateMeetingTranscriptStatus(id: $id, input: { status: FAILED }) { id } }', $transcript->getId()],
            [$noTranscript, 'mutation($id: ID!) { storeMeetingTranscriptSegments(id: $id, segments: [{ text: "Planted" }]) { id } }', $transcript->getId()],
            [
                'No meeting transcript speaker found with ID ' . $speaker->getId(),
                'mutation($id: ID!) { updateMeetingTranscriptSpeaker(id: $id, display_name: "Renamed") { id } }',
                $speaker->getId(),
            ],
            [
                'No meeting action item found with ID ' . $item->getId(),
                'mutation($id: ID!) { updateMeetingActionItem(id: $id, is_done: true) { id } }',
                $item->getId(),
            ],
        ];

        foreach ($writes as [$refusal, $mutation, $target]) {
            $this->ask($colleague, $mutation, ['id' => $target])->assertGraphQLErrorMessage($refusal);
        }

        $meeting->refresh();
        $this->assertSame('Client call', $meeting->title);
        $this->assertSame(MeetingVisibilityEnum::SHARED, $meeting->visibility);
        $this->assertSame(1, $meeting->shares()->count());
        $this->assertSame(1, $meeting->transcripts()->count());
        $this->assertSame(2, $transcript->segments()->count());
        $this->assertNull($speaker->refresh()->display_name);
        $this->assertFalse($item->refresh()->is_done);
        $this->assertSame('My own jottings', $meeting->notes()->where('kind', 'manual')->value('body'));
        $this->assertSame(1, $meeting->deliveries()->count());
    }

    public function testCompanyVisibilityIsForMembersOfThatCompanyAndNobodyElse(): void
    {
        $colleague = $this->colleague();
        $meeting = $this->meeting($this->owner, 'Town hall');
        $id = (string) $meeting->getId();

        $set = $this->setVisibility($meeting, 'COMPANY')->assertSuccessful()->json('data.setMeetingVisibility');
        $this->assertSame('COMPANY', $set['visibility']);

        $this->assertContains($id, $this->listed($colleague, 'COMPANY'));
        $this->assertContains($id, $this->listed($colleague, 'ALL'));
        $this->assertNotContains($id, $this->listed($colleague, 'SHARED_WITH_ME'));
        $this->assertNotContains($id, $this->listed($colleague), 'It is not theirs');

        $outsider = $this->createUser();
        $theirCompany = $outsider->getCurrentCompany();
        $this->assertNotSame($this->company->getId(), $theirCompany->getId());

        foreach (['COMPANY', 'ALL'] as $scope) {
            $this->assertNotContains($id, $this->listed($outsider, $scope, $theirCompany));
            // A location they are no member of is dropped, so this still runs in their own company.
            $this->assertNotContains($id, $this->listed($outsider, $scope, $this->company));
        }

        $this->assertFalse(
            Meeting::query()->visibleTo($outsider, $this->company, app(Apps::class))->whereKey($id)->exists(),
            'Naming the company is not enough: the reader must be one of its members'
        );

        // An app owner may act in every company of the app, and still is not a member of this one.
        $appOwner = $this->actingAsAppOwner();
        $this->assertNotContains($id, $this->listed($appOwner, 'ALL', $this->company));
        $this->assertNotContains($id, $this->listed($appOwner, 'COMPANY', $this->company));
    }

    public function testCompanyVisibilityStaysInsideItsCompanyAndItsApp(): void
    {
        $colleague = $this->colleague();
        $app = app(Apps::class);
        $otherCompany = Meeting::query()->create([
            'apps_id' => $app->getId(),
            'companies_id' => $this->company->getId() + 999999,
            'users_id' => $this->owner->getId(),
            'title' => 'Another company',
            'visibility' => MeetingVisibilityEnum::COMPANY->value,
        ]);
        $otherApp = Meeting::query()->create([
            'apps_id' => $app->getId() + 999999,
            'companies_id' => $this->company->getId(),
            'users_id' => $this->owner->getId(),
            'title' => 'Another app',
            'visibility' => MeetingVisibilityEnum::COMPANY->value,
        ]);
        $this->shareWithoutChecks($otherApp, $colleague);
        $this->shareWithoutChecks($otherCompany, $colleague);

        foreach (['ALL', 'COMPANY', 'SHARED_WITH_ME'] as $scope) {
            $ids = $this->listed($colleague, $scope);
            $this->assertNotContains((string) $otherCompany->getId(), $ids);
            $this->assertNotContains((string) $otherApp->getId(), $ids);
        }

        // An app key with no branch widens `fromCompany(model)` to every company: the id must not.
        $branch = app()->bound(CompaniesBranches::class) ? app(CompaniesBranches::class) : null;
        app()->instance(AppKey::class, new AppKey());
        app()->forgetInstance(CompaniesBranches::class);
        app()->offsetUnset(CompaniesBranches::class);

        try {
            $seen = Meeting::query()
                ->visibleTo($colleague, $this->company, $app)
                ->whereKey([$otherCompany->getId(), $otherApp->getId()])
                ->exists();
        } finally {
            app()->forgetInstance(AppKey::class);
            app()->offsetUnset(AppKey::class);

            if ($branch !== null) {
                app()->instance(CompaniesBranches::class, $branch);
            }
        }

        $this->assertFalse($seen);
    }

    private function shareWithoutChecks(Meeting $meeting, Users $user): MeetingShare
    {
        return MeetingShare::query()->create([
            'meetings_id' => $meeting->getId(),
            'users_id' => $user->getId(),
            'shared_by_users_id' => $meeting->users_id,
        ]);
    }

    public function testUnsharingOrGoingPrivateTakesTheAccessAway(): void
    {
        $colleague = $this->colleague();
        $meeting = $this->recordedMeeting($this->owner);
        $id = (string) $meeting->getId();
        $segments = 'query($id: ID!) { meetingTranscriptSegments(transcript_id: $id) { data { id } } }';
        $transcriptId = $meeting->latestTranscript->getId();

        $share = $this->share($meeting, ['user_id' => $colleague->getId()])->assertSuccessful()->json('data.shareMeeting');
        $again = $this->share($meeting, ['user_id' => $colleague->getId()])->assertSuccessful()->json('data.shareMeeting');
        $this->assertSame($share['id'], $again['id']);
        $this->assertContains($id, $this->listed($colleague, 'SHARED_WITH_ME'));

        $this->ask($this->owner, '
            mutation($id: ID!, $share: ID!) { unshareMeeting(meeting_id: $id, share_id: $share) }
        ', ['id' => $id, 'share' => $share['id']])->assertSuccessful()->assertJsonPath('data.unshareMeeting', true);

        $this->assertNotContains($id, $this->listed($colleague, 'ALL'));
        $this->ask($colleague, $segments, ['id' => $transcriptId])
            ->assertGraphQLErrorMessage('No meeting transcript found with ID ' . $transcriptId);
        $this->ask($this->owner, '
            mutation($id: ID!, $share: ID!) { unshareMeeting(meeting_id: $id, share_id: $share) }
        ', ['id' => $id, 'share' => $share['id']])->assertGraphQLErrorMessage('No meeting share found with ID ' . $share['id']);

        $this->share($meeting, ['user_id' => $colleague->getId()])->assertSuccessful();
        $this->share($meeting, ['email' => 'guest@example.com'])->assertSuccessful();
        $this->assertContains($id, $this->listed($colleague, 'ALL'));

        $private = $this->setVisibility($meeting, 'PRIVATE')->assertSuccessful()->json('data.setMeetingVisibility');
        $this->assertSame(['id' => $id, 'visibility' => 'PRIVATE', 'shares' => []], $private);
        $this->assertSame(0, MeetingShare::query()->where('meetings_id', $id)->count());
        $this->assertNotContains($id, $this->listed($colleague, 'ALL'));

        $this->setVisibility($meeting, 'COMPANY')->assertSuccessful();
        $this->ask($colleague, $segments, ['id' => $transcriptId])->assertSuccessful();
        $this->setVisibility($meeting, 'PRIVATE')->assertSuccessful();
        $this->assertNotContains($id, $this->listed($colleague, 'ALL'));
        $this->ask($colleague, $segments, ['id' => $transcriptId])
            ->assertGraphQLErrorMessage('No meeting transcript found with ID ' . $transcriptId);
    }

    public function testAShareThatExpiredOrSitsOnAPrivateMeetingOpensNothing(): void
    {
        $colleague = $this->colleague();
        $meeting = $this->meeting($this->owner);
        $id = (string) $meeting->getId();

        $this->share($meeting, ['user_id' => $colleague->getId(), 'expires_at' => now()->addDay()->toDateTimeString()])
            ->assertSuccessful();
        $this->assertContains($id, $this->listed($colleague, 'ALL'));

        Carbon::setTestNow(now()->addDays(2));

        try {
            $this->assertNotContains($id, $this->listed($colleague, 'ALL'));
        } finally {
            Carbon::setTestNow();
        }

        // Rows the action would have removed: the lookup must not count on that.
        Meeting::query()->whereKey($id)->update(['visibility' => MeetingVisibilityEnum::PRIVATE->value]);
        $this->assertNotContains($id, $this->listed($colleague, 'ALL'));
        $this->assertNotContains($id, $this->listed($colleague, 'SHARED_WITH_ME'));
    }

    public function testAMeetingIsSharedOnlyWithAMemberOfItsCompanyOrAGuest(): void
    {
        $colleague = $this->colleague();
        $outsider = $this->createUser();
        $meeting = $this->meeting($this->owner);

        $refused = $this->share($meeting, ['user_id' => $outsider->getId()]);
        $this->assertStringContainsString('This user cannot be given the meeting', (string) $refused->json('errors.0.message'));
        $own = $this->share($meeting, ['user_id' => $this->owner->getId()]);
        $this->assertStringContainsString('The meeting is already yours', (string) $own->json('errors.0.message'));
        $both = $this->share($meeting, ['user_id' => $colleague->getId(), 'email' => 'guest@example.com']);
        $this->assertStringContainsString('one of the two', (string) $both->json('errors.0.message'));
        $none = $this->share($meeting, []);
        $this->assertStringContainsString('one of the two', (string) $none->json('errors.0.message'));
        $past = $this->share($meeting, ['user_id' => $colleague->getId(), 'expires_at' => '2020-01-01 00:00:00']);
        $this->assertStringContainsString('cannot expire in the past', (string) $past->json('errors.0.message'));

        $this->assertSame(0, $meeting->shares()->count());
        $this->assertSame(MeetingVisibilityEnum::PRIVATE, $meeting->refresh()->visibility);

        $byEmail = $this->share($meeting, ['email' => strtoupper((string) $colleague->email)])
            ->assertSuccessful()
            ->json('data.shareMeeting');
        $this->assertSame((string) $colleague->getId(), $byEmail['user']['id'], 'A member\'s email is a share with the member');
        $this->assertNull($byEmail['email']);
        $this->assertNull($byEmail['token']);
        $this->assertFalse($byEmail['is_guest']);

        // Somebody with an account in another company is a guest here, like any outside address.
        $guest = $this->share($meeting, ['email' => (string) $outsider->email])->assertSuccessful()->json('data.shareMeeting');
        $this->assertTrue($guest['is_guest']);
        $this->assertNull($guest['user']);
        $this->assertNotNull($guest['token']);
        $this->assertNotContains((string) $meeting->getId(), $this->listed($outsider, 'ALL', $outsider->getCurrentCompany()));
    }

    public function testAGuestLinkOpensThatOneMeetingAndNothingElse(): void
    {
        $meeting = $this->recordedMeeting($this->owner);
        $other = $this->recordedMeeting($this->owner, 'Board prep');

        $share = $this->share($meeting, ['email' => 'Guest@Example.com'])->assertSuccessful()->json('data.shareMeeting');
        $token = (string) $share['token'];

        $this->assertTrue($share['is_guest']);
        $this->assertSame('guest@example.com', $share['email']);
        $this->assertNull($share['user']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $stored = MeetingShare::query()->findOrFail($share['id']);
        $this->assertSame(hash('sha256', $token), $stored->token_hash);
        $this->assertStringNotContainsString($token, json_encode($stored->getAttributes()));

        $listedBack = $this->ask($this->owner, '
            query($id: Mixed) {
                meetings(where: { column: ID, operator: EQ, value: $id }) { data { shares { email token } } }
            }
        ', ['id' => $meeting->getId()])->assertSuccessful()->json('data.meetings.data.0.shares');
        $this->assertSame([['email' => 'guest@example.com', 'token' => null]], $listedBack);

        $read = $this->guest($token)->assertSuccessful()->json('data.sharedMeeting');

        $this->assertSame($meeting->uuid, $read['uuid']);
        $this->assertSame('Client call', $read['title']);
        $this->assertSame(trim($this->owner->firstname . ' ' . $this->owner->lastname), $read['owner_name']);
        $this->assertSame('audio/webm', $read['recording']['mime_type']);
        $this->assertSame(
            ['Welcome everybody.', 'We still owe them the Quillbrook contract.'],
            array_column($read['transcript']['segments']['data'], 'text')
        );
        $this->assertSame('The written report', $read['note']['body'], 'The owner\'s manual note is not for a guest');
        $this->assertSame('Send the Quillbrook contract', $read['insights']['action_items'][0]['text']);

        $this->graphQL('query { meetings { data { id } } }')->assertGraphQLErrorMessage('Unauthenticated.');
        $this->graphQL('
            query($id: ID!) { meetingTranscriptSegments(transcript_id: $id) { data { id } } }
        ', ['id' => $other->latestTranscript->getId()])->assertGraphQLErrorMessage('Unauthenticated.');

        foreach (['storage_key', 'deliveries', 'shares', 'user', 'company', 'people', 'id'] as $field) {
            $refused = $this->graphQL(
                'query($token: String!) { sharedMeeting(token: $token) { ' . $field . ' } }',
                ['token' => $token]
            );
            $this->assertStringContainsString(
                'Cannot query field "' . $field . '" on type "SharedMeeting"',
                (string) $refused->json('errors.0.message')
            );
        }

        $this->guest(str_repeat('0', 64))->assertGraphQLErrorMessage('No shared meeting found');
        $this->guest(hash('sha256', $token))->assertGraphQLErrorMessage('No shared meeting found');
        $this->guest((string) $meeting->getId())->assertGraphQLErrorMessage('No shared meeting found');
    }

    /**
     * Nothing a guest can select leads to a type that holds another meeting, a user or the company.
     */
    public function testNoGuestTypeLeadsBackToTheMeetingOrItsPeople(): void
    {
        $open = ['SharedMeeting'];
        $seen = [];

        while ($open !== []) {
            $name = array_pop($open);
            $seen[] = $name;
            $fields = $this->graphQL('
                query($name: String!) {
                    __type(name: $name) {
                        fields { name type { name kind ofType { name kind ofType { name kind ofType { name kind } } } } }
                    }
                }
            ', ['name' => $name])->assertSuccessful()->json('data.__type.fields') ?? [];

            foreach ($fields as $field) {
                $type = $field['type'];

                while ($type['name'] === null) {
                    $type = $type['ofType'];
                }

                if ($type['kind'] === 'OBJECT' && ! in_array($type['name'], [...$seen, ...$open], true)) {
                    $open[] = $type['name'];
                }
            }
        }

        $this->assertContains('SharedMeetingTranscript', $seen);

        foreach (['Meeting', 'User', 'Company', 'People', 'MeetingDelivery', 'MeetingShare', 'MeetingTranscript', 'MeetingRecording'] as $closed) {
            $this->assertNotContains($closed, $seen);
        }
    }

    public function testAGuestLinkDiesWhenItIsRevokedReplacedExpiredOrTheMeetingGoesPrivate(): void
    {
        $meeting = $this->recordedMeeting($this->owner);
        $share = $this->share($meeting, ['email' => 'guest@example.com'])->assertSuccessful()->json('data.shareMeeting');
        $this->guest($share['token'])->assertSuccessful();

        $replaced = $this->share($meeting, ['email' => 'guest@example.com'])->assertSuccessful()->json('data.shareMeeting');
        $this->assertSame($share['id'], $replaced['id']);
        $this->assertNotSame($share['token'], $replaced['token']);
        $this->guest($share['token'])->assertGraphQLErrorMessage('No shared meeting found');
        $this->guest($replaced['token'])->assertSuccessful();

        $this->ask($this->owner, '
            mutation($id: ID!, $share: ID!) { unshareMeeting(meeting_id: $id, share_id: $share) }
        ', ['id' => $meeting->getId(), 'share' => $replaced['id']])->assertSuccessful();
        $this->guest($replaced['token'])->assertGraphQLErrorMessage('No shared meeting found');

        $timed = $this->share($meeting, ['email' => 'guest@example.com', 'expires_at' => now()->addDay()->toDateTimeString()])
            ->assertSuccessful()
            ->json('data.shareMeeting');
        $this->guest($timed['token'])->assertSuccessful();
        Carbon::setTestNow(now()->addDays(2));

        try {
            $this->guest($timed['token'])->assertGraphQLErrorMessage('No shared meeting found');
        } finally {
            Carbon::setTestNow();
        }

        $open = $this->share($meeting, ['email' => 'second@example.com'])->assertSuccessful()->json('data.shareMeeting');
        $this->guest($open['token'])->assertSuccessful();

        // The share row is left in place on purpose: a private meeting must not open on its own.
        Meeting::query()->whereKey($meeting->getId())->update(['visibility' => MeetingVisibilityEnum::PRIVATE->value]);
        $this->guest($open['token'])->assertGraphQLErrorMessage('No shared meeting found');

        Meeting::query()->whereKey($meeting->getId())->update([
            'visibility' => MeetingVisibilityEnum::SHARED->value,
            'apps_id' => app(Apps::class)->getId() + 999999,
        ]);
        $this->guest($open['token'])->assertGraphQLErrorMessage('No shared meeting found');
        $this->expectExceptionMessage('No shared meeting found');
        new GetMeetingByShareTokenAction(app(Apps::class), '')->execute();
    }

    public function testAgentToolsReadWhatThePersonCanSeeAndSayWhoseItIs(): void
    {
        $colleague = $this->colleague();
        $mine = $this->meeting($this->owner, 'Zorvath kickoff');
        $given = $this->recordedMeeting($colleague, 'Zorvath roadmap');
        $this->shareWith($given, $this->owner);
        $published = $this->meeting($colleague, 'Zorvath town hall', MeetingVisibilityEnum::COMPANY);
        $theirs = $this->meeting($colleague, 'Zorvath salaries');
        $expired = $this->meeting($colleague, 'Zorvath archive');
        $this->shareWith($expired, $this->owner)->update(['expires_at' => now()->subDay()]);
        $elsewhere = Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId() + 999999,
            'users_id' => $colleague->getId(),
            'title' => 'Zorvath abroad',
            'visibility' => MeetingVisibilityEnum::COMPANY->value,
        ]);
        $colleagueName = trim($colleague->firstname . ' ' . $colleague->lastname);
        $search = fn (Users $asking): array => new SearchMeetingsTool()
            ->withContext(app(Apps::class), $this->company, $this->owner)
            ->forConversationHuman($asking)
            ->__invoke('zorvath');
        $read = fn (Users $asking, Meeting $meeting): array => new GetMeetingTool()
            ->withContext(app(Apps::class), $this->company, $this->owner)
            ->forConversationHuman($asking)
            ->__invoke($meeting->getId(), true);

        $found = collect($search($this->owner)['meetings'])->keyBy('meeting_id');

        $this->assertEqualsCanonicalizing(
            [$mine->getId(), $given->getId(), $published->getId()],
            $found->keys()->all()
        );
        $this->assertTrue($found[$mine->getId()]['owned']);
        $this->assertArrayNotHasKey('owner', $found[$mine->getId()]);
        $this->assertFalse($found[$given->getId()]['owned']);
        $this->assertSame($colleagueName, $found[$given->getId()]['owner']);
        $this->assertFalse($found[$published->getId()]['owned']);

        $shared = $read($this->owner, $given);
        $this->assertSame('ok', $shared['outcome']);
        $this->assertFalse($shared['meeting']['owned']);
        $this->assertSame($colleagueName, $shared['meeting']['owner']);
        $this->assertSame('Quillbrook review', $shared['report']['headline']);
        $this->assertSame('My own jottings', $shared['owner_notes']);
        $this->assertCount(2, $shared['transcript']['fragments']);
        $this->assertTrue($read($this->owner, $mine)['meeting']['owned']);

        foreach ([$theirs, $expired, $elsewhere] as $closed) {
            $refused = $read($this->owner, $closed);
            $this->assertSame('not_found', $refused['outcome'], $closed->title);
            $this->assertStringNotContainsString($closed->title, json_encode($refused));
        }

        $outsider = $this->createUser();
        $this->assertSame('not_found', $search($outsider)['outcome'], 'Not a member: nothing of the company');
        $this->assertSame('not_found', $read($outsider, $published)['outcome']);
    }
}
