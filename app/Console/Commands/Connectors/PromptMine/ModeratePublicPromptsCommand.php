<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Services\GeneratedContentModerationService;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * Retroactive pass for content published before generation was moderated. Dry run by default:
 * nothing changes without --apply.
 */
class ModeratePublicPromptsCommand extends Command
{
    use KanvasJobsTrait;

    private const string MEDIA_URL_PATTERN = '/^https?:\/\/\S+\.(png|jpe?g|webp|gif|mp4|mov|webm)(\?\S*)?$/i';
    private const string VIDEO_URL_PATTERN = '/\.(mp4|mov|webm)(\?\S*)?$/i';

    protected $signature = 'kanvas:prompt-moderate-public-content
        {app_id}
        {--ids= : Comma-separated message ids to check}
        {--since= : Check public root prompts created on or after this date (Y-m-d)}
        {--apply : Make flagged prompts private; without it the command only reports}';

    protected $description = 'Scan public PromptMine prompts for sexual content and make flagged ones private';

    public function handle(): int
    {
        $app = Apps::getById((int) $this->argument('app_id'));
        $this->overwriteAppService($app);

        $ids = array_filter(array_map('intval', explode(',', (string) $this->option('ids'))));
        $since = $this->option('since');

        if ($ids === [] && empty($since)) {
            $this->error('Pass --ids or --since to bound the scan.');

            return self::FAILURE;
        }

        $moderation = new GeneratedContentModerationService($app);
        $apply = (bool) $this->option('apply');
        $flagged = 0;
        $unavailable = 0;

        $query = Message::fromApp($app)->where('is_public', 1)->where('is_deleted', 0);
        $query = $ids !== []
            ? $query->whereIn('id', $ids)
            : $query->where(fn ($root) => $root->whereNull('parent_id')->orWhere('parent_id', 0))
                ->where('created_at', '>=', Carbon::parse($since)->startOfDay());

        $query->orderBy('id')->chunkById(100, function ($messages) use ($moderation, $apply, &$flagged, &$unavailable) {
            foreach ($messages as $message) {
                $verdict = $this->moderateMessage($message, $moderation);

                if ($verdict === ModerationVerdictEnum::UNAVAILABLE) {
                    $unavailable++;
                    $this->warn("{$message->getId()}: moderation unavailable, left as is");

                    continue;
                }

                if (! $verdict->isBlocked()) {
                    continue;
                }

                $flagged++;
                $childIds = $apply ? $this->takeDown($message) : [];
                $childSummary = $childIds === [] ? '' : ' (children: ' . implode(', ', $childIds) . ')';
                $this->line("{$message->getId()}: flagged" . ($apply ? ', made private' . $childSummary : ''));
            }
        });

        $this->info(($apply ? 'Made private: ' : 'Would make private: ') . $flagged . ", unavailable: {$unavailable}");

        return self::SUCCESS;
    }

    private function moderateMessage(
        Message $message,
        GeneratedContentModerationService $moderation
    ): ModerationVerdictEnum {
        $data = $this->messageData($message);
        $texts = $this->collectTexts($data, ['prompt', 'nugget', 'title']);
        $mediaUrls = $this->collectMediaUrls($data);

        foreach ($message->children()->get() as $child) {
            $childData = $this->messageData($child);
            $texts = [...$texts, ...$this->collectTexts($childData, ['nugget', 'title'])];
            $mediaUrls = [...$mediaUrls, ...$this->collectMediaUrls($childData)];
        }

        return $moderation->firstBlockingVerdict([
            ...array_map(fn (string $text) => fn () => $moderation->checkText($text), array_unique($texts)),
            ...array_map(fn (string $url) => fn () => $this->moderateUrl($url, $moderation), array_unique($mediaUrls)),
        ]);
    }

    /**
     * @return array<int>
     */
    private function takeDown(Message $message): array
    {
        $this->makePrivate($message);
        $childIds = [];

        foreach ($message->children()->get() as $child) {
            $this->makePrivate($child);
            $childIds[] = $child->getId();
        }

        return $childIds;
    }

    private function makePrivate(Message $message): void
    {
        $message->is_public = 0;
        $message->message = [...$this->messageData($message), 'nsfw_flag' => true];
        $message->saveOrFail();
    }

    private function moderateUrl(string $url, GeneratedContentModerationService $moderation): ModerationVerdictEnum
    {
        if (preg_match(self::VIDEO_URL_PATTERN, $url) !== 1) {
            return $moderation->checkImageUrl($url);
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'moderate_video_');

        try {
            file_put_contents($tempFile, SafeUrlFetcher::fetch($url));

            return $moderation->checkVideoFile($tempFile);
        } catch (Throwable $e) {
            report($e);

            return ModerationVerdictEnum::UNAVAILABLE;
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * @param array<string> $fields
     * @return array<string>
     */
    private function collectTexts(array $data, array $fields): array
    {
        $texts = array_map(fn (string $field): mixed => $data[$field] ?? null, $fields);
        $chatHistory = is_array($data['chat_history'] ?? null) ? $data['chat_history'] : [];

        foreach ($chatHistory as $entry) {
            if (is_array($entry) && ($entry['role'] ?? null) === 'assistant') {
                $texts[] = $entry['content'] ?? null;
            }
        }

        return array_values(array_filter(
            $texts,
            fn (mixed $text): bool => is_string($text)
                && trim($text) !== ''
                && preg_match(self::MEDIA_URL_PATTERN, $text) !== 1
        ));
    }

    /**
     * @return array<string>
     */
    private function collectMediaUrls(array $data): array
    {
        $urls = [];

        array_walk_recursive($data, function (mixed $value) use (&$urls): void {
            if (is_string($value) && preg_match(self::MEDIA_URL_PATTERN, $value) === 1) {
                $urls[] = $value;
            }
        });

        return $urls;
    }

    private function messageData(Message $message): array
    {
        return is_array($message->message) ? $message->message : [];
    }
}
