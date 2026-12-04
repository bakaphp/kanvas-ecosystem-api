<?php

declare(strict_types=1);

namespace Kanvas\Connectors\Intras\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Kanvas\Connectors\Intras\Client;
use Kanvas\Connectors\Intras\Enums\CustomFieldEnum;
use Kanvas\Guild\Customers\Models\People;

/**
 * A participant's photo in SIPGO is its newest live `files` row of subject 5 or 6, the same rule as
 * the legacy `Participants::getImageOfParticipant()`. The objects are uploaded `public-read`, so the
 * URL is linked as the People `photo` and never copied.
 */
class ParticipantPhotos
{
    public const array FILE_SUBJECTS = [5, 6];

    /**
     * @param list<int> $participantIds
     *
     * @return array<int, string> participants.id => file_url
     */
    public static function load(Client $client, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        $photos = [];

        $rows = $client->table('files')
            ->whereIn('participants_id', $participantIds)
            ->whereIn('files_subjects_id', self::FILE_SUBJECTS)
            ->where('is_deleted', 0)
            ->orderByDesc('id')
            ->get(['participants_id', 'file_url']);

        foreach ($rows as $row) {
            $url = self::encoded(trim((string) $row->file_url));

            if (isset($photos[(int) $row->participants_id]) || ! self::isLinkable($url)) {
                continue;
            }

            $photos[(int) $row->participants_id] = $url;
        }

        return $photos;
    }

    /**
     * Participants who got a photo since `$since`: uploading one does not touch `participants.updated_at`.
     */
    public static function participantsChangedSince(QueryBuilder $query, string $since): void
    {
        $query->select('participants_id')
            ->from('files')
            ->whereIn('files_subjects_id', self::FILE_SUBJECTS)
            ->whereNotNull('participants_id')
            ->where('created_at', '>=', $since);
    }

    /**
     * A photo set in Kanvas wins: only a photo this importer linked, recorded in INTRAS_PHOTO_URL, is
     * ever replaced.
     */
    public static function attach(People $people, string $url): bool
    {
        $current = $people->getFileByName('photo')?->filesystem?->url;

        if ($current === $url) {
            return false;
        }

        if ($current !== null && $current !== $people->get(CustomFieldEnum::INTRAS_PHOTO_URL->value)) {
            return false;
        }

        $people->addFileFromUrl($url, 'photo', $people->app);
        $people->set(CustomFieldEnum::INTRAS_PHOTO_URL->value, $url);

        return true;
    }

    /**
     * Legacy keys were built from the uploaded file name, so some carry spaces or accents. Only those
     * characters are escaped: an existing `%xx` stays as it is.
     */
    private static function encoded(string $url): string
    {
        return (string) preg_replace_callback(
            '/[^\x21-\x7E]/u',
            fn (array $match): string => rawurlencode($match[0]),
            $url
        );
    }

    private static function isLinkable(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return in_array($scheme, ['http', 'https'], true) && parse_url($url, PHP_URL_HOST) !== null;
    }
}
