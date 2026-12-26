<?php

declare(strict_types=1);

namespace Tests\Intelligence\Unit\Harness;

use Kanvas\Intelligence\AgentRuntime\Harness\Models\AgentTaskSession;
use Kanvas\Intelligence\AgentRuntime\Harness\Support\PullRequestDescription;
use Tests\TestCase;

class PullRequestDescriptionTest extends TestCase
{
    public function testTheHandoffReadsAsSentencesAndEmptyPartsAreLeftOut(): void
    {
        $description = $this->describe((string) json_encode([
            'title' => 'Add a checker',
            'why' => 'Missing translations reached the site unnoticed. Now a command finds them.',
            'done' => ['**Checker.** Added `check.mjs`.', '', ['not a string']],
            'remaining' => [],
            'decisions' => [['what' => 'Used node:test.', 'why' => 'No new dependency.'], 'Kept it small.'],
            'gotchas' => ['Run it from the root.'],
            'tests' => ['command' => 'npm test', 'passed' => true, 'summary' => '4 passed', 'output' => "# pass 4\n# fail 0"],
        ]));

        $this->assertSame(<<<'MD'
            ## Summary

            Missing translations reached the site unnoticed. Now a command finds them.

            - **Checker.** Added `check.mjs`.

            ## Testing

            🧪 Tests passed: 4 passed (`npm test`)

            ``````
            # pass 4
            # fail 0
            ``````

            ## Notes

            - Used node:test. No new dependency.
            - Kept it small.
            - Run it from the root.

            ---
            _Opened by Kanvas for coding job #286. Written by an agent: review before merging._
            MD, $description);
    }

    public function testItNotifiesNobodyAndClosesNothing(): void
    {
        $description = $this->describe((string) json_encode([
            'done' => ['Fixes #12 for @someone in <Card>, see `@types/node`.'],
        ]));

        $this->assertStringNotContainsString('#12', $description);
        $this->assertStringNotContainsString('@someone', $description);
        $this->assertStringContainsString('&lt;Card>', $description);
        $this->assertStringContainsString('`@types/node`', $description);
    }

    public function testAHandoffThatIsNotJsonIsKeptAsText(): void
    {
        $this->assertStringContainsString(
            "## Summary\n\nI changed the footer.",
            $this->describe('I changed the footer.')
        );
        $this->assertStringNotContainsString('##', $this->describe(null));
    }

    public function testAHandoffWrappedInProseIsStillReadAsOne(): void
    {
        $description = $this->describe("Here is the report:\n```json\n{\"done\":[\"Changed the footer.\"]}\n```");

        $this->assertStringContainsString("## Summary\n\n- Changed the footer.", $description);
        $this->assertStringNotContainsString('{', $description);
    }

    private function describe(?string $handoff): string
    {
        $session = new AgentTaskSession();
        $session->task_id = 286;
        $session->handoff = $handoff;

        return PullRequestDescription::for($session);
    }
}
