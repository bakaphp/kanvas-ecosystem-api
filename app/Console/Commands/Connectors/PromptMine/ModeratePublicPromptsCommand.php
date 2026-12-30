<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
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

        // A private root can still have public replies, so postsIn() is what looks at is_public.
        $query = Message::fromApp($app)->where('is_deleted', 0);
        $query = $ids !== []
            ? $query->whereIn('id', $ids)
            : $query->where(fn ($root) => $root->whereNull('parent_id')->orWhere('parent_id', 0))
                ->where('created_at', '>=', Carbon::parse($since)->startOfDay());

        $query->orderBy('id')->chunkById(100, function ($messages) use ($moderation, $apply, &$flagged, &$unavailable) {
            foreach ($messages->flatMap($this->postsIn(...)) as $post) {
                $ids = $post->implode('id', ', ');
                $verdict = $this->moderatePost($post, $moderation);

                if ($verdict === ModerationVerdictEnum::UNAVAILABLE) {
                    $unavailable++;
                    $this->warn("{$ids}: moderation unavailable, left as is");

                    continue;
                }

                if (! $verdict->isBlocked()) {
                    continue;
                }

                $flagged++;

                if ($apply) {
                    $this->takeDown($post);
                }

                $this->line("{$ids}: flagged" . ($apply ? ', made private' : ''));
            }
        });

        $this->info(($apply ? 'Made private: ' : 'Would make private: ') . $flagged . ", unavailable: {$unavailable}");

        return self::SUCCESS;
    }

    /**
     * A remix sits under the prompt it copies, whoever made it. Each author's messages are one post, so a
     * bad remix never hides the original. Walked by parent, because an old message can have no tree path.
     *
     * @return Collection<int, Collection<int, Message>>
     */
    private function postsIn(Message $root): Collection
    {
        $level = new Collection([$root]);
        $messages = new Collection();

        while ($level->isNotEmpty()) {
            $messages = $messages->concat($level);
            $level = Message::where('apps_id', $root->apps_id)
                ->whereIn('parent_id', $level->modelKeys())
                ->whereNotIn('id', $messages->modelKeys())
                ->get();
        }

        return $messages->groupBy('users_id')
            ->filter(fn (Collection $post): bool => $post->contains('is_public', 1))
            ->values();
    }

    /**
     * @param Collection<int, Message> $post
     */
    private function moderatePost(
        Collection $post,
        GeneratedContentModerationService $moderation
    ): ModerationVerdictEnum {
        $texts = [];
        $mediaUrls = [];

        foreach ($post as $message) {
            $data = $this->messageData($message);
            $texts = [...$texts, ...$this->collectTexts($data)];
            $mediaUrls = [...$mediaUrls, ...$this->collectMediaUrls($data)];
        }

        return $moderation->firstBlockingVerdict([
            ...array_map(fn (string $text) => fn () => $moderation->checkText($text), array_unique($texts)),
            ...array_map(fn (string $url) => fn () => $this->moderateUrl($url, $moderation), array_unique($mediaUrls)),
        ]);
    }

    /**
     * All or nothing: a reply left public still shows what was flagged.
     *
     * @param Collection<int, Message> $post
     */
    private function takeDown(Collection $post): void
    {
        $post->first()->getConnection()->transaction(fn () => $post->each($this->makePrivate(...)));

        // The search record of a prompt holds a copy of its replies, and saving a reply does not renew it.
        Message::whereIn('id', $post->pluck('parent_id')->filter()->diff($post->modelKeys()))
            ->get()
            ->filter(fn (Message $parent): bool => $parent->shouldBeSearchable())
            ->each(fn (Message $parent) => $parent->searchable());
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
     * @return array<string>
     */
    private function collectTexts(array $data): array
    {
        $texts = [$data['prompt'] ?? null, $data['nugget'] ?? null, $data['title'] ?? null];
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
