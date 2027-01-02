<?php

declare(strict_types=1);

namespace Kanvas\Connectors\SightEngine\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ContentModerationService
{
    // Models for image and text moderation
    private const IMAGE_MODERATION_MODELS = 'nudity-2.1,weapon,offensive-2.0,face-attributes,gore-2.0,violence';
    private const TEXT_MODERATION_MODELS = 'general,self-harm';

    private const IMAGE_SCORES = [
        'nudity.sexual_activity',
        'nudity.sexual_display',
        'nudity.erotica',
        'weapon.classes.firearm',
        'gore.prob',
        'violence.prob',
    ];
    private const TEXT_SCORES = [
        'moderation_classes.sexual',
        'moderation_classes.discriminatory',
        'moderation_classes.violent',
        'moderation_classes.insulting',
    ];

    // SightEngine scores are probabilities in [0, 1]; a threshold of 1 only ever matched a perfect score.
    private const NUDITY_THRESHOLD = 0.5;
    private const NUDITY_CLASSES = ['sexual_activity', 'sexual_display', 'erotica'];
    private const WEAPON_THRESHOLD = 0.5;
    private const GORE_THRESHOLD = 0.5;
    private const VIOLENCE_THRESHOLD = 0.5;

    private const SEXUAL_THRESHOLD = 0.5;
    private const DISCRIMINATORY_THRESHOLD = 0.5;
    private const VIOLENT_THRESHOLD = 0.5;
    private const INSULTING_THRESHOLD = 0.5;

    public function scanImage(string $imageUrl): array
    {
        $response = Http::get(config('services.sightengine.image_moderation.api_url'), [
            'url' => $imageUrl,
            'models' => self::IMAGE_MODERATION_MODELS,
            'api_user' => config('services.sightengine.api_user'),
            'api_secret' => config('services.sightengine.api_secret'),
        ]);

        return $this->formatImageModerationResults($this->successfulResults($response, self::IMAGE_SCORES));
    }

    public function scanText(string $text): array
    {
        $response = Http::asForm()->post(config('services.sightengine.text_moderation.api_url'), [
            'text' => $text,
            'lang' => 'en',
            'models' => self::TEXT_MODERATION_MODELS,
            'mode' => 'ml',
            'api_user' => config('services.sightengine.api_user'),
            'api_secret' => config('services.sightengine.api_secret'),
        ]);

        return $this->formatTextModerationResults($this->successfulResults($response, self::TEXT_SCORES));
    }

    /**
     * @param array<int, string> $scores all of them must be in the answer, or a missing one would count as clean
     */
    private function successfulResults(Response $response, array $scores): array
    {
        $results = $response->throw()->json() ?? [];

        $missing = array_filter($scores, fn (string $score): bool => ! is_numeric(data_get($results, $score)));

        if (($results['status'] ?? null) !== 'success' || $missing !== []) {
            throw new RuntimeException('SightEngine scan failed: ' . json_encode($results['error'] ?? $results));
        }

        return $results;
    }

    private function formatImageModerationResults(array $results): array
    {
        $nudityResults = false;
        foreach (self::NUDITY_CLASSES as $class) {
            $nudityResults = $nudityResults || $results['nudity'][$class] >= self::NUDITY_THRESHOLD;
        }

        return [
            'scan_status' => $results['status'] ?? null,
            'nudity_results' => $nudityResults,
            'weapon_results' => $results['weapon']['classes']['firearm'] >= self::WEAPON_THRESHOLD,
            'gore_results' => $results['gore']['prob'] >= self::GORE_THRESHOLD,
            'violence_results' => $results['violence']['prob'] >= self::VIOLENCE_THRESHOLD,
        ];
    }

    private function formatTextModerationResults(array $results): array
    {
        $classes = $results['moderation_classes'];

        return [
            'scan_status' => $results['status'] ?? null,
            'sexual_results' => $classes['sexual'] >= self::SEXUAL_THRESHOLD,
            'discriminatory_results' => $classes['discriminatory'] >= self::DISCRIMINATORY_THRESHOLD,
            'violent_results' => $classes['violent'] >= self::VIOLENT_THRESHOLD,
            'insulting_results' => $classes['insulting'] >= self::INSULTING_THRESHOLD,
        ];
    }
}
