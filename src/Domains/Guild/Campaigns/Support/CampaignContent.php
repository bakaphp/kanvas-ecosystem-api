<?php

declare(strict_types=1);

namespace Kanvas\Guild\Campaigns\Support;

use Kanvas\Exceptions\ValidationException;
use Kanvas\Guild\Campaigns\Models\Campaign;
use Kanvas\Templates\Models\Templates;
use Kanvas\Templates\Repositories\TemplatesRepository;

final readonly class CampaignContent
{
    public const string UNSUBSCRIBE_VARIABLE = 'unsubscribe_url';

    public function __construct(
        public Templates $body,
        public ?Templates $parent,
    ) {
    }

    public static function load(Campaign $campaign): self
    {
        $body = TemplatesRepository::getByName(
            (string) $campaign->template_name,
            $campaign->app,
            $campaign->company
        );

        return new self(
            $body,
            $body->hasParentTemplate() ? $body->parentTemplate()->firstOrFail() : null
        );
    }

    public function hash(): string
    {
        return hash('sha256', json_encode([
            'body' => self::fingerprint($this->body),
            'parent' => $this->parent === null ? null : self::fingerprint($this->parent),
        ], JSON_THROW_ON_ERROR));
    }

    public function hasUnsubscribeFooter(): bool
    {
        return str_contains((string) $this->body->template, self::UNSUBSCRIBE_VARIABLE)
            || str_contains((string) $this->parent?->template, self::UNSUBSCRIBE_VARIABLE);
    }

    public function assertHasUnsubscribeFooter(): void
    {
        if (! $this->hasUnsubscribeFooter()) {
            throw new ValidationException(
                'The template and its layout must carry the unsubscribe link ({{ '
                . self::UNSUBSCRIBE_VARIABLE . ' }}) before it can go to the app users.'
            );
        }
    }

    public function matches(Campaign $campaign): bool
    {
        return $campaign->content_hash !== null && hash_equals($campaign->content_hash, $this->hash());
    }

    private static function fingerprint(Templates $template): array
    {
        return [
            'engine' => $template->engine->value,
            'template' => $template->template,
        ];
    }
}
