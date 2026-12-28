<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Support;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Baka\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\MatchesNameTerms;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * The active members of one company in one app (UsersRepository::getActiveCompanyAppUsers(), the
 * membership the staff caller check uses): found by name for `find_team_member`, resolved by id for
 * `request_call(user_id)`, and recognized on contact search results by email or phone. Members'
 * contacts are loaded once, on first use, so one instance serves a whole search.
 */
final class CompanyTeam
{
    use MatchesNameTerms;

    public const int MAX_MATCHES = 5;

    /**
     * @var array{emails: array<string, true>, phones: array<string, true>}|null
     */
    private ?array $contacts = null;

    public function __construct(
        private readonly AppInterface $app,
        private readonly CompanyInterface $company,
    ) {
    }

    /**
     * Members whose first name, last name or display name holds every word of `$name`
     * ("max castro", "Castro"), as the other name searches match, at most `$max`.
     *
     * @return list<Users>
     */
    public function findByName(string $name, int $max = self::MAX_MATCHES): array
    {
        if ($this->nameTerms($name) === []) {
            return [];
        }

        return $this->scopeToNameMatch($this->members(), ['firstname', 'lastname', 'displayname'], $name)
            ->orderBy('firstname')
            ->orderBy('lastname')
            ->limit(max(1, $max))
            ->get()
            ->all();
    }

    /**
     * The member with this user id, or null when they aren't an active member of this company in
     * this app.
     */
    public function member(int $userId): ?Users
    {
        return $this->members()->whereKey($userId)->first();
    }

    /**
     * The phone on a member's profile: their cell phone, else their phone, else null.
     */
    public static function phoneOf(Users $member): ?string
    {
        return Str::trimToNull($member->cell_phone_number) ?? Str::trimToNull($member->phone_number);
    }

    /**
     * Whether one of the contact's emails or phones (its loaded contacts) is a member's: emails
     * case ignored, phones on digits with or without the leading 1.
     */
    public function hasContactOf(People $person): bool
    {
        $team = $this->contacts();

        foreach ($person->contacts as $contact) {
            $value = trim((string) $contact->value);
            if (str_contains($value, '@')) {
                if (isset($team['emails'][mb_strtolower($value)])) {
                    return true;
                }

                continue;
            }
            foreach ($this->phoneKeys($value) as $digits) {
                if (isset($team['phones'][$digits])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function members(): Builder
    {
        return UsersRepository::getActiveCompanyAppUsers($this->company, $this->app);
    }

    /**
     * @return array{emails: array<string, true>, phones: array<string, true>}
     */
    private function contacts(): array
    {
        if ($this->contacts !== null) {
            return $this->contacts;
        }

        $emails = [];
        $phones = [];
        $members = $this->members()->get(['id', 'email', 'cell_phone_number', 'phone_number']);
        foreach ($members as $member) {
            $email = Str::trimToNull($member->email);
            if ($email !== null) {
                $emails[mb_strtolower($email)] = true;
            }
            foreach ([$member->cell_phone_number, $member->phone_number] as $phone) {
                foreach ($this->phoneKeys($phone) as $digits) {
                    $phones[$digits] = true;
                }
            }
        }

        return $this->contacts = ['emails' => $emails, 'phones' => $phones];
    }

    /**
     * A phone's digits with and without the leading 1; nothing for a value too short to be a
     * phone, so a stray "0" on a profile matches nobody.
     *
     * @return list<string>
     */
    private function phoneKeys(?string $phone): array
    {
        return array_values(array_filter(
            Str::phoneSearchTerms($phone),
            fn (string $digits): bool => strlen($digits) >= 7
        ));
    }
}
