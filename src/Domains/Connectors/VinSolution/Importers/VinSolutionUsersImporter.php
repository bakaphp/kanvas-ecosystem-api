<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Importers;

use Baka\Support\Str;
use Kanvas\Connectors\VinSolution\Actions\LinkDealerUserAction;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Notifications\Templates\UserCredentials;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Override;

/**
 * The dealer's VinSolutions users, linked to Kanvas users by email. With `create_missing`, a user
 * with no Kanvas account is created with their own password and gets it by email, unless
 * `skip_credentials_email` is on.
 */
class VinSolutionUsersImporter extends VinSolutionImporter
{
    #[Override]
    public function prepare(array $options): array
    {
        $options = parent::prepare($options);

        if ($this->emailsCredentials($options)) {
            UserCredentials::ensureTemplate();
        }

        return $options;
    }

    /**
     * `User` holds scalars only, so it survives the cache between chunks.
     */
    #[Override]
    public function list(array $options): array
    {
        return array_values($this->vinUsers());
    }

    #[Override]
    public function importOne(mixed $item, array $options): ImportOutcomeEnum
    {
        /** @var User $item */
        if (Str::trimToNull($item->email) === null) {
            return ImportOutcomeEnum::SKIPPED;
        }

        $user = new LinkDealerUserAction($this->app(), $this->company(), $item)->execute(
            passwordForNewUser: ! empty($options['create_missing']) ? Str::password(12) : null,
            notify: $this->emailsCredentials($options),
        );

        return match (true) {
            $user === null => ImportOutcomeEnum::SKIPPED,
            $user->wasRecentlyCreated => ImportOutcomeEnum::CREATED,
            default => ImportOutcomeEnum::UPDATED,
        };
    }

    #[Override]
    public function itemId(mixed $item): string
    {
        return $item instanceof User ? ($item->email ?: (string) $item->id) : '';
    }

    private function emailsCredentials(array $options): bool
    {
        return ! empty($options['create_missing']) && empty($options['skip_credentials_email']);
    }

    /**
     * @return list<User>
     */
    protected function vinUsers(): array
    {
        return Dealer::getUsers($this->dealer(), $this->app());
    }
}
