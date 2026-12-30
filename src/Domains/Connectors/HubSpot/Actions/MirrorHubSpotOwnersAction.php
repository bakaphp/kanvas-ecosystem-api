<?php

declare(strict_types=1);

namespace Kanvas\Connectors\HubSpot\Actions;

use Baka\Support\Str;
use Kanvas\Companies\Repositories\CompaniesRepository;
use Kanvas\Connectors\HubSpot\Enums\ConfigurationEnum;
use Kanvas\Connectors\HubSpot\Support\HubSpotClient;
use Kanvas\Connectors\HubSpot\Support\HubSpotOwners;
use Kanvas\Users\Models\Users;
use Throwable;

/**
 * HubSpot owners matched to the company's users by email. An owner with no user in the company stays
 * unmapped: the sync never creates users or owners.
 */
final class MirrorHubSpotOwnersAction
{
    private int $matched = 0;

    /** @var list<string> */
    private array $unmatched = [];

    public function __construct(
        private readonly HubSpotClient $client,
    ) {
    }

    /**
     * @return array<string, int> owner id => user id
     */
    public function execute(): array
    {
        $map = [];

        foreach ($this->client->all('/crm/v3/owners') as $owner) {
            $email = Str::trimToNull(strtolower((string) ($owner['email'] ?? '')));
            $user = $email === null ? null : Users::query()->where('email', $email)->first();

            if ($user instanceof Users && $this->belongsToCompany($user)) {
                $map[(string) $owner['id']] = $user->getId();
                $this->matched++;
            } elseif (HubSpotOwners::pinnedUser($this->client->company, (string) $owner['id']) !== null) {
                $this->matched++;
            } else {
                $this->unmatched[] = $email ?? (string) $owner['id'];
            }
        }

        $this->client->company->set(ConfigurationEnum::OWNERS->value, $map);

        return $map;
    }

    /**
     * Owners the last run matched to a user of the company, by email or by a pin.
     */
    public function matched(): int
    {
        return $this->matched;
    }

    /**
     * The owners the last run matched to no user of the company, by email (or id when they have none).
     *
     * @return list<string>
     */
    public function unmatched(): array
    {
        return $this->unmatched;
    }

    private function belongsToCompany(Users $user): bool
    {
        try {
            CompaniesRepository::userMemberOfCompany($this->client->company, $user);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
