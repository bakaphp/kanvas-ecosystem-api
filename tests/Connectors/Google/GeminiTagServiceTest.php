<?php

declare(strict_types=1);

namespace Tests\Connectors\Google;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Kanvas\Connectors\Google\Services\GeminiTagService;
use Tests\TestCase;

final class GeminiTagServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.providers.gemini.key' => 'test-key']);
    }

    public function testTextGeminiRefusesAsSensitiveIsTaggedNsfw(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['message' => 'Input blocked: The prompt contains sensitive words.'],
        ], 400)]);

        $this->assertSame(['NSFW'], new GeminiTagService()->generateTags('some text', ['travel', 'food']));
    }

    public function testAnyOtherGeminiErrorStillThrows(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['message' => 'Invalid argument.'],
        ], 400)]);

        $this->expectException(RequestException::class);

        new GeminiTagService()->generateTags('some text', ['travel', 'food']);
    }
}
