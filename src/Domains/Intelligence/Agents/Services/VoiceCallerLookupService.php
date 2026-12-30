<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Services;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Kanvas\Companies\Models\Companies;
use Kanvas\Guild\Customers\Models\People;
use Kanvas\Guild\Customers\Repositories\PeoplesRepository;
use Kanvas\Guild\Leads\Repositories\LeadsRepository;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Intelligence\Agents\RequestedCalls\CallRequestLog;
use Kanvas\Users\Models\Users;
use Kanvas\Users\Repositories\UsersRepository;

/**
 * The person behind a caller's phone number. Every voice read and write resolves the caller here,
 * so the context a call opens with and the capture and transcript it ends with agree on who it was.
 */
class VoiceCallerLookupService
{
    /**
     * The company user calling in from `$phone`: the one active member of the company in the app
     * with that phone on their profile. Two members sharing the number name nobody, and neither
     * does an unknown number. Only for inbound calls: on an outbound call the person on the line
     * is the one being called, whoever's number it is.
     */
    public static function companyUser(AppInterface $app, Companies $company, string $phone): ?Users
    {
        $numbers = Str::phoneSearchTerms($phone);
        if ($numbers === []) {
            return null;
        }

        $users = UsersRepository::getActiveCompanyAppUsersByPhone($company, $app, $numbers)
            ->limit(2)
            ->get();

        return $users->count() === 1 ? $users->first() : null;
    }

    /**
     * The staff member calling in, decided once per call the same way everywhere: the context the
     * call opens with, the tools it runs and the records it leaves. Only on an agent that recognizes
     * staff by phone (an admin's opt-in: caller ID can be faked) and only on an inbound call. A staff
     * member is talked to as a colleague and never filed as a contact or lead, even when their number
     * is also on one. Null for everyone else, who is handled as a customer.
     */
    public static function staffCaller(Agent $agent, ?string $direction, ?string $phone): ?Users
    {
        $company = $agent->company;
        if (
            $company === null
            || $direction !== 'inbound'
            || $phone === null
            || ! $agent->recognizesStaffByPhone()
        ) {
            return null;
        }

        return self::companyUser($agent->app, $company, $phone);
    }

    /**
     * The person a call is for. Kanvas names them when it placed the call for someone
     * (`$peopleId`); that person is used when they belong to the agent's app and company and have
     * the call's number, so a shared office or household number files the call on the person
     * dialed, and an id from elsewhere can't file a call on anyone. A call placed on request
     * (`$requestRef`) also takes that person when the request is in their log, even without the
     * number: a colleague is dialed on their profile phone, which their contact may not have. The
     * ref is made by Kanvas when it places the call, so holding it proves the call is theirs.
     * Otherwise, or when there is no id, the number decides (find()).
     */
    public static function resolve(
        AppInterface $app,
        Companies $company,
        string $phone,
        ?int $peopleId = null,
        ?string $requestRef = null
    ): ?People {
        $requested = self::requestedPerson(
            $app,
            $company,
            $peopleId,
            $requestRef
        );
        if ($requested !== null) {
            return $requested;
        }

        $numbers = Str::phoneSearchTerms($phone);
        if ($peopleId !== null && $peopleId > 0 && $numbers !== []) {
            $named = PeoplesRepository::getByPhoneNumber($app, $company, $numbers)
                ->whereKey($peopleId)
                ->first();

            if ($named !== null) {
                return $named;
            }
        }

        return self::find($app, $company, $phone);
    }

    /**
     * The person `$peopleId` in the app and company, when the request `$requestRef` is in their log.
     */
    private static function requestedPerson(
        AppInterface $app,
        Companies $company,
        ?int $peopleId,
        ?string $requestRef
    ): ?People {
        if ($peopleId === null || $peopleId <= 0 || Str::trimToNull($requestRef) === null) {
            return null;
        }

        $person = People::query()
            ->fromApp($app)
            ->fromCompany($company)
            ->notDeleted()
            ->whereKey($peopleId)
            ->first();

        return $person !== null && new CallRequestLog($person)->find((string) $requestRef) !== null
            ? $person
            : null;
    }

    public static function find(AppInterface $app, Companies $company, string $phone): ?People
    {
        // A withheld caller id has no digits, and getByPhoneNumber() with no numbers matches everyone.
        $numbers = Str::phoneSearchTerms($phone);
        if ($numbers === []) {
            return null;
        }

        $people = PeoplesRepository::getByPhoneNumber($app, $company, $numbers)->get();

        // Prefer someone with an active lead; else the first match.
        return $people->first(
            fn (People $p): bool => LeadsRepository::getPeopleActiveLead($p) !== null
        ) ?? $people->first();
    }

    /**
     * A name that names nobody: blank, the phone number capture stores until the caller gives a
     * name, or the "Unknown" other channels and connectors file a stranger under.
     */
    public static function isPlaceholderName(?string $name): bool
    {
        $name = trim((string) $name);

        return $name === ''
            || preg_match('/^[\d\s+()\-]+$/', $name) === 1
            || preg_match('/^unknown(\s+(guest|caller|customer|contact|lead))?$/i', $name) === 1;
    }

    /**
     * The caller's name, or null while a placeholder stands in for it. Reads the display name: a
     * connector import fills `name` and leaves the firstname/lastname parts empty.
     */
    public static function knownName(People $people): ?string
    {
        $name = $people->getDisplayName();

        return self::isPlaceholderName($name) ? null : $name;
    }
}
