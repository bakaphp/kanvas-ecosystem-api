<?php

declare(strict_types=1);

namespace Tests\GraphQL\HumanResources\Meetings;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Enums\AppEnums;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\HumanResources\Meetings\Notes\Actions\SaveMeetingInsightsAction;
use Kanvas\HumanResources\Meetings\Recordings\Actions\AttachMeetingRecordingAction;
use Kanvas\HumanResources\Meetings\Recordings\DataTransferObject\MeetingRecording as MeetingRecordingData;
use Kanvas\HumanResources\Meetings\Search\MeetingSearchCriteria;
use Kanvas\HumanResources\Meetings\Search\MeetingSearchService;
use Kanvas\HumanResources\Meetings\Sharing\Actions\ShareMeetingAction;
use Kanvas\HumanResources\Meetings\Sharing\DataTransferObject\MeetingShare as MeetingShareData;
use Kanvas\HumanResources\Meetings\Sharing\Enums\MeetingVisibilityEnum;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\CreateMeetingTranscriptAction;
use Kanvas\HumanResources\Meetings\Transcripts\Actions\StoreMeetingTranscriptSegmentsAction;
use Kanvas\HumanResources\Meetings\Transcripts\DataTransferObject\MeetingTranscript as MeetingTranscriptData;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

/**
 * Every fixture is about "Zephyrion", a word nothing else in the database has, so a search for it
 * lists exactly the meetings a test made and the viewer may read.
 */
class MeetingSearchQueryTest extends TestCase
{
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

    private function ask(Users $as, string $query, array $variables = []): TestResponse
    {
        $this->actingAs($as, 'api');

        return $this->graphQL($query, $variables, [], [
            AppEnums::KANVAS_APP_BRANCH_HEADER->getValue() => $this->company->branch->uuid,
        ]);
    }

    /**
     * @return list<int> the ids found, newest first
     */
    private function found(
        string $search,
        ?string $scope = null,
        ?Users $as = null,
        string $more = ''
    ): array {
        $rows = $this->ask(
            $as ?? $this->owner,
            'query($search: String) { meetings(first: 100, search: $search, '
                . ($scope !== null ? 'scope: ' . $scope . ', ' : '') . $more
                . 'orderBy: [{ column: ID, order: DESC }]) { data { id } } }',
            ['search' => $search],
        )->assertGraphQLErrorFree()->json('data.meetings.data.*.id');

        return array_map('intval', $rows);
    }

    private function colleague(): Users
    {
        $user = $this->createUser();
        $this->company->associateUser($user, 1, $this->company->branch);
        $this->company->associateUserApp($user, app(Apps::class), 1);

        return $user;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function meeting(string $title, ?Users $of = null, array $attributes = []): Meeting
    {
        return Meeting::query()->create([
            'apps_id' => app(Apps::class)->getId(),
            'companies_id' => $this->company->getId(),
            'users_id' => ($of ?? $this->owner)->getId(),
            'title' => $title,
            'started_at' => '2026-11-14 10:00:00',
            ...$attributes,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $segments
     * @param array<string, mixed> $insights
     */
    private function said(Meeting $meeting, array $segments, array $insights = []): Meeting
    {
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
            $segments,
        )->execute();

        new SaveMeetingInsightsAction($transcript, [
            'headline' => 'Weekly review',
            'overview' => 'The team went over the week.',
            'key_points' => [],
            'decisions' => [],
            'key_questions' => [],
            'chapters' => [],
            'action_items' => [],
            'sentiment' => 'positive',
            'score' => 80,
            ...$insights,
        ])->execute();

        return $meeting;
    }

    public function testAMeetingIsFoundByItsTitleWhatWasSaidWhatWasNotedAndWhoWasInIt(): void
    {
        $byTitle = $this->meeting('Zephyrion kickoff');
        $bySpeech = $this->said($this->meeting('Client call'), [
            ['text' => 'We still owe them the signed Zephyrion contract.', 'speaker_label' => 'spk:0'],
        ]);
        $byDecision = $this->said(
            $this->meeting('Licences'),
            [['text' => 'Nothing to add.', 'speaker_label' => 'spk:0']],
            ['decisions' => ['Renew the ZEPHYRION licence for one year']],
        );
        $byActionItem = $this->said(
            $this->meeting('Planning'),
            [['text' => 'Nothing to add.', 'speaker_label' => 'spk:0']],
            ['action_items' => [['text' => 'Call the Zephyrion buyer', 'owner' => null, 'due_at' => null, 'at_ms' => null]]],
        );
        $bySpeaker = $this->said($this->meeting('Standup'), [
            ['text' => 'Good morning.', 'speaker_label' => 'spk:0', 'display_name' => 'Marta Zephyrionova'],
        ]);
        $person = People::factory()
            ->withAppId(app(Apps::class)->getId())
            ->withCompanyId($this->company->getId())
            ->withUserId($this->owner->getId())
            ->create(['firstname' => 'Oswin', 'lastname' => 'Zephyrionsen', 'name' => 'Oswin Zephyrionsen']);
        $byPerson = $this->meeting('Intro call', attributes: ['people_id' => $person->getId()]);
        $unrelated = $this->said($this->meeting('Budget'), [['text' => 'About the budget.', 'speaker_label' => 'spk:0']]);

        $this->assertSame(
            [
                $byPerson->getId(),
                $bySpeaker->getId(),
                $byActionItem->getId(),
                $byDecision->getId(),
                $bySpeech->getId(),
                $byTitle->getId(),
            ],
            $this->found('zephyrion')
        );
        $this->assertNotContains($unrelated->getId(), $this->found('Zephyrion'));

        $this->assertSame([$bySpeech->getId()], $this->found('zephyrion signed contract'), 'Every word must be there');
        $this->assertSame(
            [$bySpeaker->getId()],
            $this->found('marta morning zephyrion'),
            'A name and something said count together'
        );
        $this->assertSame([$byPerson->getId()], $this->found('Oswin Zephyrionsen'));
        $this->assertSame([], $this->found('zephyrion nonexistentword'));
    }

    public function testSearchNarrowsTheScopeAskedForAndTheOtherFilters(): void
    {
        $colleague = $this->colleague();
        $mine = $this->meeting('Zephyrion mine');
        $minePublished = $this->meeting('Zephyrion town hall', attributes: ['visibility' => MeetingVisibilityEnum::COMPANY->value]);
        $published = $this->meeting('Zephyrion all hands', $colleague, ['visibility' => MeetingVisibilityEnum::COMPANY->value]);
        $given = $this->meeting('Zephyrion handover', $colleague);
        new ShareMeetingAction(MeetingShareData::from($given, ['user_id' => $this->owner->getId()]))->execute();
        $private = $this->meeting('Zephyrion private', $colleague);
        $this->meeting('Budget all hands', $colleague, ['visibility' => MeetingVisibilityEnum::COMPANY->value]);

        $this->assertSame([$minePublished->getId(), $mine->getId()], $this->found('zephyrion'), 'MINE is the default');
        $this->assertSame([$minePublished->getId(), $mine->getId()], $this->found('zephyrion', 'MINE'));
        $this->assertSame([$given->getId()], $this->found('zephyrion', 'SHARED_WITH_ME'));
        $this->assertSame([$published->getId(), $minePublished->getId()], $this->found('zephyrion', 'COMPANY'));
        $this->assertSame(
            [$given->getId(), $published->getId(), $minePublished->getId(), $mine->getId()],
            $this->found('zephyrion', 'ALL')
        );
        $this->assertNotContains($private->getId(), $this->found('zephyrion', 'ALL'));

        $this->assertSame(
            [$published->getId()],
            $this->found('zephyrion', 'ALL', more: 'where: { column: TITLE, operator: LIKE, value: "%hands%" }, ')
        );
    }

    public function testSearchNeverFindsAMeetingTheViewerMayNotRead(): void
    {
        $colleague = $this->colleague();
        $app = app(Apps::class);
        $private = $this->said($this->meeting('Zephyrion private', $colleague), [
            ['text' => 'Zephyrion secrets.', 'speaker_label' => 'spk:0', 'display_name' => 'Zephyrion Speaker'],
        ]);
        $otherCompany = $this->meeting('Zephyrion elsewhere', attributes: [
            'companies_id' => $this->company->getId() + 999999,
            'visibility' => MeetingVisibilityEnum::COMPANY->value,
        ]);
        $otherApp = $this->meeting('Zephyrion other app', attributes: [
            'apps_id' => $app->getId() + 999999,
            'visibility' => MeetingVisibilityEnum::COMPANY->value,
        ]);
        $mine = $this->meeting('Zephyrion mine');

        foreach ([null, 'MINE', 'SHARED_WITH_ME', 'COMPANY', 'ALL'] as $scope) {
            $found = $this->found('zephyrion', $scope);

            $this->assertNotContains($private->getId(), $found, (string) $scope);
            $this->assertNotContains($otherCompany->getId(), $found, (string) $scope);
            $this->assertNotContains($otherApp->getId(), $found, (string) $scope);
        }

        $this->assertSame([$mine->getId()], $this->found('zephyrion', 'ALL'));
        $this->assertSame([$private->getId()], $this->found('zephyrion', 'ALL', $colleague), 'Its owner does find it');
    }

    public function testABlankTermIsNoFilterAndOneThatIsTooLongOrHasNoWordIsHandled(): void
    {
        $mine = $this->meeting('Zephyrion mine');

        $this->assertContains($mine->getId(), $this->found(''));
        $this->assertContains($mine->getId(), $this->found('   '));
        $this->assertSame($this->found(''), $this->found("  \n "));
        $this->assertSame([], $this->found('?!…'), 'A term with no word in it finds nothing');
        $this->assertSame([$mine->getId()], $this->found('ZEPHYRION %_'), 'Wildcards are dropped, never a pattern');

        $this->ask($this->owner, 'query($search: String) { meetings(search: $search) { data { id } } }', [
            'search' => str_repeat('z', MeetingSearchService::MAX_TERM_LENGTH + 1),
        ])->assertGraphQLValidationKeys(['search']);
        $this->assertSame([], $this->found(str_repeat('z', MeetingSearchService::MAX_TERM_LENGTH)));
    }

    public function testTheAgentToolAndTheQuerySearchThroughTheSameMethod(): void
    {
        $bySpeaker = $this->said($this->meeting('Standup'), [
            ['text' => 'Good morning.', 'speaker_label' => 'spk:0', 'display_name' => 'Marta Zephyrionova'],
        ]);
        $byTitle = $this->meeting('Zephyrion kickoff');
        $service = new MeetingSearchService($this->owner, $this->company, app(Apps::class));
        $ids = fn ($meetings): array => $meetings->pluck('id')->sort()->values()->all();

        // The tool keeps words and participant apart: a word is not a name there.
        $this->assertSame(
            [$byTitle->getId()],
            $ids($service->search(new MeetingSearchCriteria(words: ['zephyrion'])))
        );
        $this->assertSame(
            [$bySpeaker->getId()],
            $ids($service->search(new MeetingSearchCriteria(participant: 'zephyrionova')))
        );
        $this->assertSame(
            $ids($service->search(new MeetingSearchCriteria(words: ['zephyrion'], wordsNameParticipants: true))),
            $ids($service->applyTerm(Meeting::query()->fromOwner($this->owner, $this->company, app(Apps::class)), 'zephyrion')->get())
        );
        $this->assertEqualsCanonicalizing([$bySpeaker->getId(), $byTitle->getId()], $this->found('zephyrion'));
    }
}
