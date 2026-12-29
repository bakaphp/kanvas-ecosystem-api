<?php

declare(strict_types=1);

namespace Tests\Intelligence\Integration\Harness;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\Agents\Neuron\Tools\Harness\SetUpHarnessCodingRepositoryTool;
use PHPUnit\Framework\Attributes\Group;
use Tests\Intelligence\Integration\Harness\Concerns\DispatchesCodingJobs;
use Tests\TestCase;

/**
 * Serial because it writes app and company settings, which every paratest process shares.
 */
#[Group('serial')]
class SetUpExistingRecipeTest extends TestCase
{
    use DatabaseTransactions;
    use DispatchesCodingJobs;

    protected $connectionsToTransact = ['mysql', 'ecosystem', 'intelligence', 'social'];

    public function testARepositoryThatHasARecipeIsNotSetUpAgain(): void
    {
        $this->fakeGitHub(hasRecipe: true);

        $result = new SetUpHarnessCodingRepositoryTool($this->agent)('acme/api');

        $this->assertSame('noop', $result['outcome']);
        $this->assertStringContainsString('dispatch_self_hosted_coding_task', $result['note']);
        $this->assertFalse(AgentTaskSession::query()->where('agent_id', $this->agent->getId())->exists());
        Http::assertSent(static fn ($request): bool => str_ends_with(
            $request->url(),
            '/contents/.kanvas-setup/setup.sh?ref=development'
        ));
    }

    public function testABrokenRecipeIsRepaired(): void
    {
        $this->fakeGitHub(hasRecipe: true);

        $session = $this->sessionOf(new SetUpHarnessCodingRepositoryTool($this->agent)(
            'acme/api',
            broken: 'MySQL never becomes healthy',
        ));

        $this->assertTrue($session->isSetup());
        $this->assertStringContainsString(
            'What is broken: MySQL never becomes healthy',
            SetUpHarnessCodingRepositoryTool::brief(7, 'acme/api', null, 'MySQL never becomes healthy')
        );
    }

    public function testARepositoryWithoutARecipeIsSetUp(): void
    {
        $this->fakeGitHub(hasRecipe: false);

        $session = $this->sessionOf(new SetUpHarnessCodingRepositoryTool($this->agent)('acme/api'));

        $this->assertTrue($session->isSetup());
    }

    private function fakeGitHub(bool $hasRecipe): void
    {
        Http::fake([
            'api.github.com/repos/acme/api/contents/*' => $hasRecipe
                ? Http::response(['type' => 'file', 'content' => base64_encode('#!/bin/sh')])
                : Http::response(['message' => 'Not Found'], 404),
            'github.com/acme/api.git/info/refs*' => Http::response(''),
        ]);
    }
}
