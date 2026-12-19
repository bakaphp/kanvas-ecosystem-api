<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Tools;

use Baka\Http\SafeUrlFetcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Intelligence\AgentRuntime\Enums\AgentChannelTokenEnum;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Neuron\Tools\System\SendSlackFileTool;
use Kanvas\Intelligence\Sessions\Models\Session;
use Kanvas\Users\Models\Users;
use Tests\TestCase;
use Tests\Traits\MakesFilesystemRows;

/**
 * A Slack agent could only answer in text, so a teammate who asked for a file on Slack got it by
 * email. The file goes where the conversation is, or to a teammate's DM, and nowhere the model names.
 */
final class SendSlackFileToolTest extends TestCase
{
    use MakesFilesystemRows;

    private const string FILE_BYTES = "# Meeting notes\n\nThe agreed next steps.";

    private Apps $kanvasApp;
    private Companies $company;
    private Users $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kanvasApp = app(Apps::class);
        $this->user = auth()->user();
        $this->company = $this->user->getCurrentCompany();

        SafeUrlFetcher::fake(fn (string $url): string => self::FILE_BYTES);
    }

    public function testFilesGoIntoTheThreadTheConversationIsIn(): void
    {
        $this->fakeSlack();
        $notes = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');
        $deck = $this->makeFilesystemRowForCurrentCompany('deck.pdf');

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: [$notes->getId(), $deck->getId()],
            message: 'The **notes** and the deck.',
        );

        $this->assertSame('success', $result['status'], json_encode($result));
        $this->assertSame('this Slack conversation', $result['sent_to']);
        $this->assertSame(['meeting-notes.md', 'deck.pdf'], array_column($result['files'], 'file_name'));

        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.getUploadURLExternal')
                && $request['filename'] === 'meeting-notes.md'
                && $request['length'] === (string) strlen(self::FILE_BYTES)
        );
        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.slack.com/upload')
                && $request->body() === self::FILE_BYTES
        );
        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.completeUploadExternal')
                && $request['channel_id'] === 'C0BKWG1JJ2X'
                && $request['thread_ts'] === '1700000000.000100'
                && $request['initial_comment'] === 'The *notes* and the deck.'
                && array_column(json_decode($request['files'], true), 'title') === ['meeting-notes.md', 'deck.pdf']
        );
        Http::assertSentCount(5);
    }

    public function testARecipientGetsTheFileAsADirectMessage(): void
    {
        $this->fakeSlack();
        $notes = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: $notes->getId(),
            recipient_email: $this->user->email,
        );

        $this->assertSame('success', $result['status'], json_encode($result));
        $this->assertSame($this->user->email, $result['sent_to']);

        Http::assertSent(
            fn (Request $request): bool => str_contains($request->url(), 'files.completeUploadExternal')
                && $request['channel_id'] === 'D123'
                && ! isset($request['thread_ts'])
        );
    }

    public function testAConversationThatIsNotOnSlackNeedsARecipient(): void
    {
        $this->fakeSlack();
        $notes = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');
        $session = new Session();
        $session->canal_id = 'ai-assist-' . $this->user->getId();

        $result = new SendSlackFileTool($this->connectedAgent(), $session)->__invoke(
            filesystem_ids: [$notes->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('recipient_email', $result['message']);
        Http::assertNothingSent();
    }

    public function testAFileOfAnotherCompanyRefusesTheWholeSend(): void
    {
        $this->fakeSlack();
        $own = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');
        $foreign = $this->makeFilesystemRow(Companies::factory()->create()->getId(), 'payroll.pdf');

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: [$own->getId(), $foreign->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('Nothing was sent', $result['message']);
        $this->assertStringContainsString((string) $foreign->getId(), $result['message']);
        Http::assertNothingSent();
    }

    public function testFilesTooLargeTogetherAreRefused(): void
    {
        $this->fakeSlack();
        $video = $this->makeFilesystemRowForCurrentCompany('walkthrough.mp4');
        $video->size = (string) (26 * 1024 * 1024);
        $video->saveOrFail();

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: [$video->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('a Slack message carries at most 25 MB', $result['message']);
        Http::assertNothingSent();
    }

    public function testRejectsARecipientWhoIsNotATeammate(): void
    {
        $this->fakeSlack();
        $notes = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: [$notes->getId()],
            recipient_email: 'stranger-' . uniqid() . '@example.com',
        );

        $this->assertSame('error', $result['status']);
        Http::assertNothingSent();
    }

    public function testASlackAppWithoutTheUploadScopeSaysSoInsteadOfRetrying(): void
    {
        Http::fake([
            'slack.com/api/files.getUploadURLExternal' => Http::response(['ok' => false, 'error' => 'missing_scope']),
        ]);
        $notes = $this->makeFilesystemRowForCurrentCompany('meeting-notes.md');

        $result = new SendSlackFileTool($this->connectedAgent(), $this->slackSession())->__invoke(
            filesystem_ids: [$notes->getId()],
        );

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('files:write', $result['message']);
        $this->assertStringContainsString('Do not retry', $result['message']);
    }

    private function slackSession(): Session
    {
        $session = new Session();
        $session->canal_id = 'slack:T0BC3HTQYAC:C0BKWG1JJ2X:1700000000.000100';

        return $session;
    }

    private function connectedAgent(): Agent
    {
        $agent = Agent::factory()
            ->withAppId($this->kanvasApp->getId())
            ->withCompanyId($this->company->getId())
            ->create(['name' => 'Sofia', 'user_id' => $this->user->getId()]);

        $agent->set(AgentChannelTokenEnum::SLACK_BOT_TOKEN->value, 'xoxb-real-token');

        return $agent;
    }

    private function fakeSlack(): void
    {
        Http::fake([
            'slack.com/api/users.lookupByEmail' => Http::response(['ok' => true, 'user' => ['id' => 'U123']]),
            'slack.com/api/conversations.open' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']]),
            'slack.com/api/files.getUploadURLExternal' => Http::sequence()
                ->push(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/one', 'file_id' => 'F1'])
                ->push(['ok' => true, 'upload_url' => 'https://files.slack.com/upload/v1/two', 'file_id' => 'F2']),
            'files.slack.com/upload/*' => Http::response('OK'),
            'slack.com/api/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => []]),
        ]);
    }
}
