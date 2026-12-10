<?php

declare(strict_types=1);

namespace Kanvas\Guild\Customers\Actions;

use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Social\Follows\Actions\FollowAction;
use Kanvas\Social\Follows\Models\UsersFollows;
use Kanvas\Social\Follows\Repositories\UsersFollowsRepository;
use Kanvas\Users\Models\Users;
use Throwable;

class FollowPeopleOnMessageAction
{
    public function __construct(
        protected People $people,
        protected Users $sender,
    ) {
    }

    /**
     * Best effort: it runs after the message already left, so nothing here may fail the send.
     */
    public function execute(): ?UsersFollows
    {
        if ((int) $this->sender->getId() === (int) $this->people->users_id) {
            return null;
        }

        try {
            return UsersFollowsRepository::getByUserAndEntity($this->sender, $this->people, $this->people->app)
                ?? new FollowAction($this->sender, $this->people, app: $this->people->app)->execute();
        } catch (ModelNotFoundException) {
            // The sender is no member of the person's company (old data can file a person under another one).
            return null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
