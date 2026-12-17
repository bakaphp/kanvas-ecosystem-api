<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Common;

use Baka\Support\Str;
use Baka\Support\Url;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Granted per agent from the catalog, never on a baseline list: an agent that shortens every URL it
 * sends would also wrap links the customer has to recognise, such as the company's own homepage.
 * short.io stores the URL and never fetches it, so no SSRF guard applies here.
 */
#[AgentTool(name: 'Shorten Link', category: 'common')]
class ShortenLinkTool extends Tool
{
    use HasKanvasContext;

    protected string $name = 'shorten_link';

    protected ?string $description = 'Shorten a long http or https link before you send it to someone, through the '
        . 'company\'s short link service. Send the returned `url` exactly as given. When `shortened` is false the '
        . 'service is not set up or did not answer: send the original link, never a made-up short one. Links that '
        . 'other tools already return short (get_lead_ref `links`) do not need this.';

    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'url',
                type: PropertyType::STRING,
                description: 'The full link to shorten, starting with http:// or https://.',
                required: true,
            ),
        ];
    }

    public function __invoke(?string $url = null): array
    {
        if (! $this->hasTenantContext()) {
            return ['status' => 'error', ...$this->tenantContextMissingError('link')];
        }

        $url = Str::trimToNull($url);
        $isWebLink = $url !== null
            && preg_match('#^https?://#i', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false;

        if (! $isWebLink) {
            return [
                'status' => 'error',
                'message' => 'Pass one full link that starts with http:// or https://.',
            ];
        }

        $short = Url::getShortUrl($url, $this->app, company: $this->company);

        return [
            'status' => 'success',
            'url' => $short,
            'shortened' => $short !== $url,
        ];
    }
}
