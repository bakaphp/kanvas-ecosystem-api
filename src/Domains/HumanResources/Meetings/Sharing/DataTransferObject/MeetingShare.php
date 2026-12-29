<?php

declare(strict_types=1);

namespace Kanvas\HumanResources\Meetings\Sharing\DataTransferObject;

use Baka\Support\Str;
use Illuminate\Support\Carbon;
use Kanvas\Exceptions\ValidationException;
use Kanvas\HumanResources\Meetings\Models\Meeting;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;
use Spatie\LaravelData\Data;

class MeetingShare extends Data
{
    private const string ONE_RECIPIENT = 'Share the meeting with a user or with an email, one of the two';

    /**
     * @param Users|null $user a member of the meeting's company; null for a guest
     * @param string|null $email the guest's address; null when a user is named
     */
    public function __construct(
        public readonly Meeting $meeting,
        public readonly ?Users $user = null,
        public readonly ?string $email = null,
        public readonly ?Carbon $expiresAt = null,
    ) {
        if (($user === null) === ($email === null)) {
            throw new ValidationException(self::ONE_RECIPIENT);
        }

        if ($user !== null && $meeting->isOwnedBy($user)) {
            throw new ValidationException('The meeting is already yours');
        }

        if ($expiresAt !== null && $expiresAt->isPast()) {
            throw new ValidationException('A share cannot expire in the past');
        }
    }

    /**
     * An email that belongs to a member of the meeting's company is a share with that user, so the
     * meeting shows among theirs; any other address is a guest who reads through a link.
     */
    public static function fromMultiple(Meeting $meeting, array $data): self
    {
        $userId = $data['user_id'] ?? null;
        $email = Str::trimToNull(mb_strtolower((string) ($data['email'] ?? '')));

        if (($userId === null) === ($email === null)) {
            throw new ValidationException(self::ONE_RECIPIENT);
        }

        $user = $userId !== null
            ? self::member($meeting, 'id', (int) $userId)
                ?? throw new ValidationException('This user cannot be given the meeting')
            : self::member($meeting, 'email', $email);

        return new self(
            meeting: $meeting,
            user: $user,
            email: $user === null ? $email : null,
            expiresAt: isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null,
        );
    }

    /**
     * Active in the meeting's company in its app, and a member the read path will let in
     * (`Meeting::scopeVisibleTo` asks `isMemberOf`): chosen on one and not the other, the share
     * would be a row that opens nothing.
     */
    protected static function member(Meeting $meeting, string $column, int|string $value): ?Users
    {
        $user = UsersRepository::getActiveCompanyAppUsers($meeting->company, $meeting->app)
            ->where($column, $value)
            ->first();

        return $user instanceof Users && $user->isMemberOf($meeting->company) ? $user : null;
    }
}
