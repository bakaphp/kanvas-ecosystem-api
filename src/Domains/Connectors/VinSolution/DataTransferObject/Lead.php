<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Support\Str;
use Baka\Users\Contracts\UserInterface;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Cache;
use Kanvas\Companies\Models\Companies;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Dealers\User;
use Kanvas\Connectors\VinSolution\Enums\CustomFieldEnum;
use Kanvas\Connectors\VinSolution\Leads\Contact;
use Kanvas\Connectors\VinSolution\Leads\Lead as LeadsLead;
use Kanvas\Connectors\VinSolution\Leads\Source;
use Kanvas\Connectors\VinSolution\Leads\Types;
use Kanvas\Guild\Leads\DataTransferObject\Lead as DataTransferObjectLead;
use Kanvas\Guild\Leads\Models\LeadSource as ModelsLeadSource;
use Kanvas\Guild\Leads\Models\LeadStatus;
use Kanvas\Guild\Leads\Models\LeadType;
use Kanvas\Guild\LeadSources\Actions\CreateLeadSourceAction;
use Kanvas\Guild\LeadSources\DataTransferObject\LeadSource as DataTransferObjectLeadSource;
use Kanvas\Guild\LeadSources\Models\LeadSource;
use Kanvas\Users\Models\UserConfig;
use Kanvas\Users\Models\Users;
use Throwable;

class Lead extends DataTransferObjectLead
{
    // RoleName is assumed from the VinSolutions UI label; confirm it against a real contact response.
    private const BD_AGENT_ROLE = 'BD Agent';
    private const EMPTY_MEMBER = ['UserId' => null, 'FullName' => null, 'RoleName' => null];

    public static function fromVinLeadArray(
        array $data,
        Dealer $dealer,
        User $dealerUser,
        AppInterface $app,
        Companies $company,
        UserInterface $user
    ): self {
        $customer = Contact::getById($dealer, $dealerUser, $data['CustomerId']);
        $leadV2 = LeadsLead::getByIdV2(
            $dealer,
            $dealerUser,
            $data['LeadId'],
            $app
        );

        /*         $eLeadOwnerId = null;s

                if (isset($lead->salesTeam[0])) {
                    $eLeadOwnerId = UserConfig::where('name', CustomFieldEnum::getUserKey($lead->company))
                    ->where('value', $lead->salesTeam[0]['id'])
                    ->first();
                }

                $source = LeadSource::where('name', $lead->source)
                    ->fromApp($lead->app)
                    ->fromCompany($lead->company)
                    ->first();

                $leadType = LeadType::where('name', $lead->upType)
                    ->fromCompany($lead->company)
                    ->fromApp($lead->app)
                    ->first();

                $status = LeadStatus::where('name', $lead->status)
                    ->first(); */

        $localLeadSource = self::getLeadSource(
            $dealer,
            $dealerUser,
            $app,
            $company,
            $data
        );

        $vinLeadsType = self::getLeadsType($company);
        $vinLeadsTypeId = ! isset($data['newLeadType']) ? ($vinLeadsType[$data['LeadType'] - 1] ?? 'INTERNET') : $data['newLeadType'];
        if (strtolower($vinLeadsTypeId) === 'internet' && ! empty($leadV2->leadTypeName)) {
            $vinLeadsTypeId = $leadV2->leadTypeName;
        }
        //double check leadType with v2

        return self::build(
            $data,
            $customer,
            (string) $vinLeadsTypeId,
            $localLeadSource,
            $app,
            $company,
            $user
        );
    }

    /**
     * The same lead read through the dealer's session: everything is already in hand, so nothing is asked.
     */
    public static function fromSessionLead(
        SessionLead $lead,
        AppInterface $app,
        Companies $company,
        UserInterface $user
    ): self {
        $sourceId = (int) $lead->lead['LeadSource'];
        $sourceName = Str::trimToNull((string) $lead->lead['LeadSourceName']);

        return self::build(
            $lead->lead,
            $lead->contact,
            $lead->lead['newLeadType'],
            $sourceId > 0 && $sourceName !== null
                ? self::storeLeadSource($app, $company, $sourceId, $sourceName)
                : null,
            $app,
            $company,
            $user
        );
    }

    private static function build(
        array $data,
        Contact $customer,
        string $vinLeadsTypeId,
        ?ModelsLeadSource $localLeadSource,
        AppInterface $app,
        Companies $company,
        UserInterface $user
    ): self {
        $people = People::fromContact($customer, $app, $company, $user);

        $localLeadType = $localLeadSource?->type ?? LeadType::fromApp($app)->fromCompany($company)->where('name', strtoupper($vinLeadsTypeId))->first();

        $leadStatusId = $data['LeadStatusType']; //so we can look for it on the api response array

        $leadStatus = LeadStatus::firstOrCreateVisible($leadStatusId, $app, $company);

        return self::from([
            'app' => $app,
            'branch' => $company->defaultBranch,
            'user' => $user,
            'title' => $people->firstname . ' ' . $people->lastname . ' Opp',
            'pipeline_stage_id' => 0,
            'people' => $people,
            'type_id' => $localLeadType?->id ?? 0,
            'source_id' => $localLeadSource?->id ?? 0,
            'status_id' => $leadStatus->id,
            ...self::dealerTeamFields(
                $customer->dealerTeam,
                $company,
                $user,
                $data['LeadId']
            ),
        ]);
    }

    public static function dealerTeamFields(
        array $dealerTeam,
        Companies $company,
        UserInterface $user,
        int|string $leadId
    ): array {
        $ownerId = self::resolveDealerTeamUserId($company, self::getSalesRep($dealerTeam)['UserId'] ?? null)
            ?? $user->getId();
        $agent = self::findDealerTeamUser($company, self::getBdAgent($dealerTeam)['UserId'] ?? null);

        return [
            'leads_owner_id' => $ownerId,
            'followers' => $agent && $agent->getId() !== $ownerId ? [$agent] : [],
            'custom_fields' => [
                CustomFieldEnum::LEADS->value => $leadId,
                ...array_filter([CustomFieldEnum::LEAD_MANAGER->value => self::getManagerName($dealerTeam)]),
                // Sync only upserts supplied fields, so keep nulls to clear the previous agent.
                CustomFieldEnum::LEAD_BD_AGENT->value => self::getBdAgentName($dealerTeam),
                CustomFieldEnum::LEAD_BD_AGENT_USER_ID->value => $agent?->getId(),
            ],
        ];
    }

    public static function findDealerTeamUser(Companies $company, int|string|null $vinUserId): ?Users
    {
        $userId = self::resolveDealerTeamUserId($company, $vinUserId);

        return $userId === null ? null : Users::query()->notDeleted()->find($userId);
    }

    public static function resolveDealerTeamUserId(Companies $company, int|string|null $vinUserId): ?int
    {
        if (! $vinUserId) {
            return null;
        }

        $prefix = CustomFieldEnum::USER->value . '_' . $company->getId() . '_';

        return UserConfig::where('name', 'LIKE', Str::escapeLike($prefix) . '%')
            ->where('value', $vinUserId)
            ->orderBy('users_id', 'DESC')
            ->value('users_id');
    }

    public static function getLeadSource(
        Dealer $dealer,
        User $dealerUser,
        AppInterface $app,
        Companies $company,
        array $data
    ): ?ModelsLeadSource {
        try {
            $source = Source::getById(
                $dealer,
                $dealerUser,
                (int) $data['LeadSource']
            );

            $localLeadSource = self::storeLeadSource(
                $app,
                $company,
                (int) $data['LeadSource'],
                $source->name
            );
        } catch (ClientException $e) {
            if ($e->getResponse()?->getStatusCode() !== 404) {
                report($e);
            }

            $localLeadSource = null;
        } catch (Throwable $e) {
            report($e);
            $localLeadSource = null;
        }

        return $localLeadSource;
    }

    private static function storeLeadSource(
        AppInterface $app,
        Companies $company,
        int $vinSourceId,
        string $name
    ): ModelsLeadSource {
        $source = new CreateLeadSourceAction(
            new DataTransferObjectLeadSource(
                app: $app,
                company: $company,
                leads_types_id: null,
                name: $name,
                is_active: true,
                description: (string) $vinSourceId
            )
        )->execute();
        $source->set(CustomFieldEnum::LEADS_SOURCE_ID->value, $vinSourceId);

        return $source;
    }

    public static function getSalesRep(array $dealerTeam): array
    {
        return self::teamMember($dealerTeam, 'Sales Rep') ?? self::EMPTY_MEMBER;
    }

    public static function getBdAgent(array $dealerTeam): array
    {
        return self::teamMember($dealerTeam, self::BD_AGENT_ROLE) ?? self::EMPTY_MEMBER;
    }

    public static function getManagerName(array $dealerTeam): ?string
    {
        return self::teamMemberName($dealerTeam, 'Manager');
    }

    public static function getBdAgentName(array $dealerTeam): ?string
    {
        return self::teamMemberName($dealerTeam, self::BD_AGENT_ROLE);
    }

    private static function teamMemberName(array $dealerTeam, string $role): ?string
    {
        return Str::trimToNull((string) (self::teamMember($dealerTeam, $role)['FullName'] ?? ''));
    }

    private static function teamMember(array $dealerTeam, string $role): ?array
    {
        foreach ($dealerTeam as $teamMember) {
            $roleName = trim((string) ($teamMember['RoleName'] ?? ''));
            $matches = $role === self::BD_AGENT_ROLE
                ? strcasecmp(Str::squish($roleName), $role) === 0
                : $roleName === $role;

            if ($matches) {
                return $teamMember;
            }
        }

        return null;
    }

    /**
     * Get and cache leads type.
     */
    public static function getLeadsType(Companies $company): array
    {
        $key = 'vinsolutions-leads-type' . $company->getId();
        $cache = Cache::store('redis');

        return $cache->remember($key, 3500, function () {
            return Types::getAll();
        });
    }
}
