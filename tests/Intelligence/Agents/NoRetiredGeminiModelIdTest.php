<?php

declare(strict_types=1);

namespace Tests\Intelligence\Agents;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCaseUnit;

/**
 * Google retires a Gemini id by rerouting it to a smaller model or shutting it down, and nothing fails
 * loudly. A call takes the app's model (AgentProviderService::llmForApp()) or names
 * AgentProviderService::LIGHT_GEMINI_MODEL; when Google retires another id, add it to RETIRED and this
 * lists every file still naming it.
 */
final class NoRetiredGeminiModelIdTest extends TestCaseUnit
{
    private const array RETIRED = [
        'gemini-2.0-flash',
        'gemini-2.5-flash',
        'gemini-2.5-pro',
        'gemini-3.1-flash-lite-preview',
        'gemini-3.1-flash-image-preview',
        'gemini-3.5-flash',
    ];

    /**
     * @var array<string, string> file => why it may still name a retired id
     */
    private const array ALLOWED = [
        'src/Domains/Connectors/PromptMine/Client.php' =>
            'Sent to PromptMine\'s own API, which keeps its own model list.',
        'src/Domains/Connectors/PromptMine/Workflows/Activities/LLMMessageResponseActivity.php' =>
            'The default `ai_model` of that same PromptMine API.',
        'src/Domains/Intelligence/AgentRuntime/Services/BaseDockerComposeBuilderService.php' =>
            'Container ids must be ones the pinned runtime\'s catalogue knows; they change with the pin.',
        'app/Console/Commands/Connectors/PromptMine/ResetFreeImageCreditsCommand.php' =>
            'A key of PromptMine\'s stored credit records, not a call.',
        'src/Domains/Intelligence/Agents/Laravel/Concerns/SetsGeminiThinkingLevel.php' =>
            'A comment about that model\'s pricing.',
    ];

    public function testNoCodeNamesARetiredGeminiModel(): void
    {
        $pattern = $this->pattern();
        $base = base_path();
        $offenders = [];

        foreach (['src', 'app', 'config'] as $dir) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base . '/' . $dir, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $relativePath = ltrim(str_replace($base, '', $file->getPathname()), '/');

                if (isset(self::ALLOWED[$relativePath])) {
                    continue;
                }

                if (preg_match($pattern, (string) file_get_contents($file->getPathname()), $match) === 1) {
                    $offenders[] = "{$relativePath} ({$match[0]})";
                }
            }
        }

        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            'A retired Gemini model id is hardcoded. Take the app\'s model with AgentProviderService::llmForApp(), or '
            . "name AgentProviderService::LIGHT_GEMINI_MODEL:\n - " . implode("\n - ", $offenders)
        );
    }

    /**
     * An allow-list entry that no longer names a retired id is stale and hides the next one.
     */
    public function testEveryAllowedFileStillNamesARetiredId(): void
    {
        $pattern = $this->pattern();
        $stale = [];

        foreach (array_keys(self::ALLOWED) as $relativePath) {
            $path = base_path($relativePath);

            if (! is_file($path) || preg_match($pattern, (string) file_get_contents($path)) !== 1) {
                $stale[] = $relativePath;
            }
        }

        $this->assertSame([], $stale, 'Remove these from ALLOWED: they no longer name a retired id.');
    }

    private function pattern(): string
    {
        return '/(?<![\w.-])(?:' . implode('|', array_map(preg_quote(...), self::RETIRED)) . ')(?![\w.-])/';
    }
}
