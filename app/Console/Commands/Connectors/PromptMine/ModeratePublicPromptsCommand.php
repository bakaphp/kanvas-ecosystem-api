<?php

declare(strict_types=1);

namespace App\Console\Commands\Connectors\PromptMine;

use Baka\Http\SafeUrlFetcher;
use Baka\Support\Str;
use Baka\Traits\KanvasJobsTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Kanvas\Apps\Models\Apps;
use Kanvas\Connectors\PromptMine\Enums\ModerationVerdictEnum;
use Kanvas\Connectors\PromptMine\Services\GeneratedContentModerationService;
use Kanvas\Filesystem\Enums\MediaTypeEnum;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Filesystem\Models\FilesystemEntities;
use Kanvas\Social\Messages\Models\Message;
use Throwable;

/**
 * Retroactive pass for content published before generation was moderated. Dry run by default:
 * nothing changes without --apply.
 */
class ModeratePublicPromptsCommand extends Command
{
    use KanvasJobsTrait;

    private const string IMAGE_EXTENSIONS = 'png|jpe?g|webp|gif|heic|heif|avif|tiff?|svg';
    private const string VIDEO_EXTENSIONS = 'mp4|mov|webm|avi|m4v|wmv|mkv|flv|3gp|mpe?g';
    private const string MEDIA_URL_PATTERN = '/^https?:\/\/\S+\.(' . self::IMAGE_EXTENSIONS . '|' . self::VIDEO_EXTENSIONS . ')([?#]\S*)?$/i';
    private const string VIDEO_URL_PATTERN = '/\.(' . self::VIDEO_EXTENSIONS . ')([?#]\S*)?$/i';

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

        // A private or deleted root can still have public replies, so postsIn() is what looks at each message.
        $query = Message::withTrashed()->fromApp($app);
        $query = $ids !== []
            ? $query->whereIn('id', $ids)
            : $query->where(fn ($root) => $root->whereNull('parent_id')->orWhere('parent_id', 0))
                ->where('created_at', '>=', Carbon::parse($since)->startOfDay());

        $query->orderBy('id')->chunkById(100, function ($messages) use ($moderation, $apply, &$flagged, &$unavailable) {
            foreach ($messages as $root) {
                $thread = $this->threadOf($root);

                foreach ($this->postsIn($thread) as $post) {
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

                if ($apply) {
                    $this->renewParentsOfHiddenReplies($thread);
                }
            }
        });

        $this->info(($apply ? 'Made private: ' : 'Would make private: ') . $flagged . ", unavailable: {$unavailable}");

        return self::SUCCESS;
    }

    /**
     * Walked by parent, because an old message can have no tree path. Deleted messages are part of the walk:
     * the remix another author made of one stays public.
     *
     * @return Collection<int, Message>
     */
    private function threadOf(Message $root): Collection
    {
        $level = new Collection([$root]);
        $messages = new Collection();

        while ($level->isNotEmpty()) {
            $messages = $messages->concat($level);
            $level = Message::withTrashed()
                ->where('apps_id', $root->apps_id)
                ->whereIn('parent_id', $level->modelKeys())
                ->whereNotIn('id', $messages->modelKeys())
                ->get();
        }

        return $messages;
    }

    /**
     * A remix sits under the prompt it copies, whoever made it. Each author's messages are one post, so a
     * bad remix never hides the original.
     *
     * @param Collection<int, Message> $thread
     *
     * @return Collection<int, Collection<int, Message>>
     */
    private function postsIn(Collection $thread): Collection
    {
        return $thread->where('is_deleted', false)
            ->groupBy('users_id')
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
        $linkedMedia = [];
        $attachedMedia = [];

        foreach ($post as $message) {
            $data = $this->messageData($message);
            $texts = [...$texts, ...$this->collectTexts($data)];
            $linkedMedia += $this->linkedMedia($data);
            $attachedMedia += $this->attachedMedia($message);
        }

        $media = $attachedMedia + $linkedMedia;

        return $moderation->firstBlockingVerdict([
            ...array_map(fn (string $text) => fn () => $moderation->checkText($text), array_unique($texts)),
            ...array_map(
                fn (string $url, bool $isVideo) => fn () => $isVideo
                    ? $this->moderateVideoUrl($url, $moderation)
                    : $moderation->checkImageUrl($url),
                array_keys($media),
                $media
            ),
        ]);
    }

    /**
     * All or nothing: a reply left public still shows what was flagged. The check takes a while, so each message is
     * read again under a lock, to keep what its author saved in the meantime.
     *
     * @param Collection<int, Message> $post
     */
    private function takeDown(Collection $post): void
    {
        $post->first()->getConnection()->transaction(function () use ($post): void {
            Message::withTrashed()->whereKey($post->modelKeys())->lockForUpdate()->pluck('id');
            $post->each(fn (Message $message) => $this->makePrivate($message->refresh()));
        });
    }

    /**
     * The search record of a prompt holds a copy of its replies, and saving a reply does not renew it. Replies
     * hidden by an earlier run count too, so a run that stopped before this step is completed by the next one.
     *
     * @param Collection<int, Message> $thread
     */
    private function renewParentsOfHiddenReplies(Collection $thread): void
    {
        $hiddenReplies = $thread->filter($this->isHiddenReply(...));

        Message::whereIn('id', $hiddenReplies->pluck('parent_id')->filter()->unique())
            ->get()
            ->filter(fn (Message $parent): bool => $parent->shouldBeSearchable())
            ->each(fn (Message $parent) => $parent->searchable());
    }

    private function makePrivate(Message $message): void
    {
        $body = $this->messageBody($message);
        $message->is_public = 0;

        // A plain text has no place for the flag, and it must not be lost.
        if (is_array($body)) {
            $message->message = [...$body, 'nsfw_flag' => true];
        }

        $message->saveOrFail();
    }

    private function isHiddenReply(Message $message): bool
    {
        $body = $this->messageBody($message);

        return (int) $message->is_public === 0 && (! is_array($body) || ($body['nsfw_flag'] ?? false) === true);
    }

    private function moderateVideoUrl(string $url, GeneratedContentModerationService $moderation): ModerationVerdictEnum
    {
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
     * @return array<string, bool> each URL, and whether it is a video
     */
    private function linkedMedia(array $data): array
    {
        $media = [];

        array_walk_recursive($data, function (mixed $value) use (&$media): void {
            if (is_string($value) && preg_match(self::MEDIA_URL_PATTERN, $value) === 1) {
                $media[$value] = preg_match(self::VIDEO_URL_PATTERN, $value) === 1;
            }
        });

        return $media;
    }

    /**
     * Reads the type saved with the file, because its URL does not have to end in one. A file of an unknown type is
     * checked as a picture, so one that is not a picture is reported as unavailable instead of skipped.
     *
     * @return array<string, bool> each URL, and whether it is a video
     */
    private function attachedMedia(Message $message): array
    {
        return $message->getFiles()
            // A file can keep the name its owner gave it, with spaces.
            ->keyBy(fn (FilesystemEntities $file): string => str_replace(' ', '%20', $file->url))
            ->map(fn (FilesystemEntities $file): MediaTypeEnum => MediaTypeEnum::fromFilesystem(
                new Filesystem($file->only(['url', 'name', 'file_type']))
            ))
            ->reject(fn (MediaTypeEnum $type): bool => $type->isDocument() || $type->isAudio())
            ->map(fn (MediaTypeEnum $type): bool => $type->isVideo())
            ->all();
    }

    private function messageData(Message $message): array
    {
        $body = $this->messageBody($message);

        return is_array($body) ? $body : ['prompt' => $body];
    }

    /**
     * Some old messages hold their JSON encoded twice, and the cast decodes it once.
     */
    private function messageBody(Message $message): mixed
    {
        return Str::jsonToArray($message->message);
    }
}
