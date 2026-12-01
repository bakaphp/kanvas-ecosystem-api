<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents\Chat;

use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Actions\Chat\RunNeuronChatAction;
use Kanvas\Intelligence\Agents\Exceptions\AgentReplyCutOffException;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\Models\AgentType;
use Tests\Stubs\Intelligence\CutOffNeuronAgentStub;
use Tests\TestCase;

/**
 * Bedrock stops Claude at its output limit with thinking counted in, so a long answer can end before
 * its first word. Saved as a reply, that turn is an empty message the chat cannot show.
 */
final class RunNeuronChatCutOffReplyTest extends TestCase
{
    public function testATurnCutOffBeforeAnyTextTellsThePersonInsteadOfReplyingWithNothing(): void
    {
        $this->assertSame(RunNeuronChatAction::CUT_OFF_FALLBACK, $this->runTurn(reply: ''));
    }

    public function testACallerThatAsksForTheFailureGetsItInsteadOfAnEmptyReply(): void
    {
        $this->expectException(AgentReplyCutOffException::class);

        $this->runTurn(reply: '', fallbackOnFailure: false);
    }

    public function testEveryProvidersNameForTheLimitIsRecognised(): void
    {
        foreach (['max_tokens', 'MAX_TOKENS', 'length'] as $stopReason) {
            $this->assertSame(
                RunNeuronChatAction::CUT_OFF_FALLBACK,
                $this->runTurn(reply: '', stopReason: $stopReason),
                $stopReason,
            );
        }
    }

    public function testAReplyTheModelFinishedIsLeftAsItIs(): void
    {
        $this->assertSame('Listo.', $this->runTurn(reply: 'Listo.', stopReason: 'end_turn'));
        $this->assertSame('| Ana |', $this->runTurn(reply: '| Ana |'), 'A cut-off reply with text is still a reply');
        $this->assertSame('', $this->runTurn(reply: '', stopReason: 'end_turn'), 'Saying nothing is not being cut off');
    }

    private function runTurn(string $reply, string $stopReason = 'max_tokens', bool $fallbackOnFailure = true): string
    {
        CutOffNeuronAgentStub::$reply = $reply;
        CutOffNeuronAgentStub::$stopReason = $stopReason;

        $app = app(Apps::class);
        $user = auth()->user();
        $type = AgentType::factory()->withAppId($app->getId())->create([
            'provider' => 'neuron',
            'handler' => CutOffNeuronAgentStub::class,
        ]);
        $agent = Agent::factory()
            ->withAppId($app->getId())
            ->withCompanyId($user->getCurrentCompany()->getId())
            ->create(['agent_type_id' => $type->getId()]);
        $handler = new CutOffNeuronAgentStub();
        $handler->setConfiguration(agent: $agent, user: $user);

        return new RunNeuronChatAction(
            agent: $agent,
            session: null,
            message: 'lista los correos de estas 69 personas',
            app: $app,
            user: $user,
            handler: $handler,
            fallbackOnFailure: $fallbackOnFailure,
        )->execute();
    }
}
