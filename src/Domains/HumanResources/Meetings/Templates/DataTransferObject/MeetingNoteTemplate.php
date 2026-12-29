<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Templates\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Templates\Enums\BuiltInMeetingNoteTemplateEnum;
use Kanvas\HumanResources\Meetings\Templates\Models\MeetingNoteTemplate as MeetingNoteTemplateModel;
use Spatie\LaravelData\Data;

class MeetingNoteTemplate extends Data
{
    private const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    public function __construct(
        public readonly AppInterface $app,
        public readonly CompanyInterface $company,
        public readonly UserInterface $user,
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $guidance = null,
        public readonly bool $isDefault = false,
    ) {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new ValidationException(
                'A template slug is lowercase letters, digits, "-" and "_", at most 64 characters'
            );
        }

        if (Str::trimToNull($name) === null) {
            throw new ValidationException('A template needs a name');
        }

        if ($guidance !== null && mb_strlen($guidance) > MeetingNoteTemplateModel::GUIDANCE_MAX_LENGTH) {
            throw new ValidationException(
                'Template guidance is at most ' . MeetingNoteTemplateModel::GUIDANCE_MAX_LENGTH . ' characters'
            );
        }

        // A row on a built-in slug may leave the text out and keep the built-in's; the company's own is its text.
        if ($guidance === null && BuiltInMeetingNoteTemplateEnum::tryFrom($slug) === null) {
            throw new ValidationException('A template needs its guidance text');
        }
    }

    public static function fromMultiple(
        AppInterface $app,
        UserInterface $user,
        CompanyInterface $company,
        array $data,
    ): self {
        $name = trim((string) ($data['name'] ?? ''));

        return new self(
            app: $app,
            company: $company,
            user: $user,
            slug: (string) (Str::trimToNull($data['slug'] ?? null) ?? Str::slug($name)),
            name: $name,
            guidance: Str::trimToNull($data['guidance'] ?? null),
            isDefault: (bool) ($data['is_default'] ?? false),
        );
    }

    /**
     * The slug is what meetings point at, so it does not change.
     */
    public static function forUpdate(MeetingNoteTemplateModel $template, UserInterface $user, array $data): self
    {
        return new self(
            app: $template->app,
            company: $template->company,
            user: $user,
            slug: $template->slug,
            name: trim((string) ($data['name'] ?? $template->name)),
            guidance: array_key_exists('guidance', $data) ? Str::trimToNull($data['guidance']) : $template->guidance,
            isDefault: (bool) ($data['is_default'] ?? $template->is_default),
        );
    }
}
