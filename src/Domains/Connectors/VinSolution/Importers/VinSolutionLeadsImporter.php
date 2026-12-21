<?php

declare(strict_types=1);

namespace Kanvas\Connectors\VinSolution\Importers;

use Kanvas\Connectors\VinSolution\Actions\ImportLeadAction;
use Kanvas\Connectors\VinSolution\Dealers\Dealer;
use Kanvas\Connectors\VinSolution\Enums\ConfigurationEnum;
use Kanvas\Connectors\VinSolution\Leads\Lead;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Users\Models\Users;
use Kanvas\Workflow\Integrations\Imports\Enums\ImportOutcomeEnum;
use Override;

/**
 * The dealer's active VinSolutions leads. Reads go out as one Kanvas user linked to a VinSolutions
 * user: the company's DOWNLOAD_ALL_LEADS_USER, else whoever started the import. The import starts
 * no conversation unless `start_conversation` is set; the pull's own first-contact rule still runs
 * for a company with `ai` on and a lead created minutes ago, as it does on the regular sync.
 */
class VinSolutionLeadsImporter extends VinSolutionImporter
{
    private const int PAGE_SIZE = 100;

    #[Override]
    public function prepare(array $options): array
    {
        $options = parent::prepare($options);

        $actingUser = $this->resolveActingUser();
        if ($this->vinUserId($actingUser) === null) {
            throw new ValidationException(
                'Import users first: ' . $actingUser->email . ' is not linked to a VinSolutions user of this dealer.'
            );
        }

        return [...$options, 'acting_users_id' => $actingUser->getId()];
    }

    /**
     * Only the fields ImportLeadAction reads: an active dealer can have thousands of leads.
     */
    #[Override]
    public function list(array $options): array
    {
        return array_map(
            fn (array $row): array => [
                'leadId' => $row['leadId'] ?? null,
                'leadType' => $row['leadType'] ?? null,
                'createdUtc' => $row['createdUtc'] ?? null,
            ],
            $this->activeLeadRows($this->actingUser($options))
        );
    }

    #[Override]
    public function importOne(mixed $item, array $options): ImportOutcomeEnum
    {
        if (empty($item['leadId'])) {
            throw new ValidationException('VinSolutions lead is missing an id');
        }

        return $this->leadAction($this->actingUser($options))->execute(
            $item,
            startConversation: ! empty($options['start_conversation'])
        );
    }

    #[Override]
    public function itemId(mixed $item): string
    {
        return is_array($item) && is_scalar($item['leadId'] ?? null) ? (string) $item['leadId'] : '';
    }

    protected function leadAction(Users $actingUser): ImportLeadAction
    {
        return new ImportLeadAction($this->app(), $this->company(), $actingUser);
    }

    /**
     * @return list<array>
     */
    protected function activeLeadRows(Users $actingUser): array
    {
        $dealer = $this->dealer();
        $vinUser = Dealer::getUser($dealer, (int) $this->vinUserId($actingUser), $this->app());
        $rows = [];
        $page = 1;

        do {
            $response = Lead::getAllV2($dealer, $vinUser, [
                'app' => $this->app(),
                'leadStatusType' => 'Active',
                'sortBy' => 'Date',
                'pageNumber' => $page,
                'limit' => self::PAGE_SIZE,
            ]);
            $items = $response['items'] ?? [];
            array_push($rows, ...$items);
            $page++;
        } while (count($items) === self::PAGE_SIZE && count($rows) < (int) ($response['count'] ?? 0));

        return $rows;
    }

    private function resolveActingUser(): Users
    {
        $downloadUserId = $this->company()->get(ConfigurationEnum::DOWNLOAD_ALL_LEADS_USER->value);

        return empty($downloadUserId) ? $this->user : Users::getById((int) $downloadUserId);
    }

    private function actingUser(array $options): Users
    {
        return Users::getById((int) ($options['acting_users_id'] ?? $this->user->getId()));
    }

    private function vinUserId(Users $user): ?int
    {
        $id = $user->get(ConfigurationEnum::getUserKey($this->company(), $user));

        return empty($id) ? null : (int) $id;
    }
}
