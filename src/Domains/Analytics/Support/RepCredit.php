<?php

declare(strict_types=1);

namespace Kanvas\Analytics\Support;

use Baka\Contracts\AppInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException as EloquentModelNotFoundException;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Support\CompanyScope;
use Kanvas\Exceptions\ModelNotFoundException;
use Kanvas\Guild\Leads\Models\Lead;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\Workflow\Models\ReceiverWebhook;

/**
 * Which rep a communication message counts for.
 *
 * A rep-sent message and a human response time go to `messages.users_id`, whoever typed it. AI
 * sends and customer replies go to the lead owner, because on those rows `users_id` is a system
 * account (inbound carries the receiver webhook's user, AI sends carry the agent's).
 *
 * Two connectors write rep-sent rows as a system user as well: WaSender stores `receiver->user` on
 * a message the rep typed on their own phone, and RespondIO does the same on every outgoing. So a
 * sender that belongs to a receiver, an agent, or the company's AI user falls back to the lead
 * owner rather than inventing a phantom top performer.
 */
final class RepCredit
{
    private const int LOOKUP_CHUNK = 2000;

    /** @var array<int, true>|null */
    private ?array $systemUsers = null;

    private ?int $aiAgentUserId = null;
    private bool $aiAgentUserResolved = false;

    public function __construct(
        private readonly AppInterface $app,
        private readonly Companies|CompanyScope $company,
    ) {
    }

    /**
     * @param array<int, int> $ownerByPeople
     */
    public function forSender(int $senderId, int $peopleId, array $ownerByPeople): ?int
    {
        if ($senderId > 0 && ! isset($this->systemUserIds()[$senderId])) {
            return $senderId;
        }

        return $ownerByPeople[$peopleId] ?? null;
    }

    /**
     * `peoples.users_id` is NOT the rep — it is whoever created the row, one system user for every
     * imported contact (~90k peoples in production). Ownership only exists on the lead.
     *
     * Several leads for one person credits the most recent; ascending order lets later rows win.
     * Messages are on `social` and leads on `crm`, so this is a lookup, not a join.
     *
     * @param array<int, int> $peopleIds
     * @return array<int, int> people id => owner user id
     */
    public function ownersForPeople(array $peopleIds): array
    {
        $owners = [];
        foreach (array_chunk($peopleIds, self::LOOKUP_CHUNK) as $chunk) {
            $rows = Lead::query()
                ->whereIn('people_id', $chunk)
                ->where('apps_id', $this->app->getId())
                ->whereIn('companies_id', CompanyScope::companyIdsOf($this->company))
                ->where('is_deleted', 0)
                ->notTest()
                ->whereNotNull('leads_owner_id')
                ->orderBy('id')
                ->get(['people_id', 'leads_owner_id']);

            foreach ($rows as $row) {
                $owners[(int) $row->people_id] = (int) $row->leads_owner_id;
            }
        }

        return $owners;
    }

    /**
     * Throws when the configured id points at a deleted user; a dangling setting must not take the
     * whole report down. Worst case the AI keeps a row, which is visible and fixable, unlike a 500.
     */
    public function aiAgentUserId(): ?int
    {
        if ($this->aiAgentUserResolved) {
            return $this->aiAgentUserId;
        }

        $this->aiAgentUserResolved = true;
        $company = $this->company instanceof CompanyScope ? $this->company->ownCompany : $this->company;

        try {
            $this->aiAgentUserId = $company->getAiAgentUser()?->getId();
        } catch (ModelNotFoundException | EloquentModelNotFoundException) {
            $this->aiAgentUserId = null;
        }

        return $this->aiAgentUserId;
    }

    /**
     * Accounts that are not reps: the company's AI agent user, the user each connector receiver
     * writes messages as, and every agent's own user. Not filtered by is_deleted — a retired
     * receiver's user is still not a person who sold anything.
     *
     * @return array<int, true>
     */
    private function systemUserIds(): array
    {
        if ($this->systemUsers !== null) {
            return $this->systemUsers;
        }

        $ids = [
            ...ReceiverWebhook::query()
                ->where('apps_id', $this->app->getId())
                ->whereIn('companies_id', CompanyScope::companyIdsOf($this->company))
                ->pluck('users_id')
                ->all(),
            ...Agent::query()
                ->where('apps_id', $this->app->getId())
                ->whereIn('companies_id', CompanyScope::companyIdsOf($this->company))
                ->pluck('user_id')
                ->all(),
        ];

        $aiUserId = $this->aiAgentUserId();
        if ($aiUserId !== null) {
            $ids[] = $aiUserId;
        }

        $this->systemUsers = [];
        foreach ($ids as $id) {
            $this->systemUsers[(int) $id] = true;
        }

        return $this->systemUsers;
    }
}
