<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Kanvas\Apps\Models\Apps;
use Kanvas\Intelligence\Agents\Contracts\RequiresOwnChat;
use Kanvas\Intelligence\Agents\Contracts\RequiresSystemAgent;
use Kanvas\Intelligence\Agents\Enums\AgentRunConfigurationEnum;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\Concerns\ActsForPresentRequester;
use Kanvas\Intelligence\Agents\Support\CrossCompanyReadLedger;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use NeuronAI\Tools\TrackByInputs;
use Override;
use Throwable;

/**
 * A search over every company of the app. These reads carry no company scope, so the checks here are the
 * whole boundary: a subclass only brings its query and its rows.
 */
abstract class AdminSearchTool extends Tool implements RequiresOwnChat, RequiresSystemAgent
{
    use ActsForPresentRequester;
    use HasConversationHuman;
    use HasKanvasContext;
    use TrackByInputs;

    private const int DEFAULT_LIMIT = 25;
    private const int MAX_LIMIT = 100;
    private const int MIN_QUERY_LENGTH = 3;

    abstract protected function resultKey(): string;

    abstract protected function search(string $query): Builder;

    /**
     * @return list<array<string, mixed>>
     */
    abstract protected function present(Collection $records): array;

    public static function enabledFor(Apps $app): bool
    {
        return $app->getBool(AgentRunConfigurationEnum::ADMIN_TOOLS->value);
    }

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'query',
                type: PropertyType::STRING,
                description: 'The name, email or phone to look for, at least ' . self::MIN_QUERY_LENGTH
                    . ' characters.',
                required: true,
            ),
            new ToolProperty(
                name: 'limit',
                type: PropertyType::INTEGER,
                description: 'Max rows to return. Defaults to ' . self::DEFAULT_LIMIT . ', max '
                    . self::MAX_LIMIT . '.',
                required: false,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $query, ?int $limit = null): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('app-wide search');
        }

        if (! self::enabledFor($this->app)) {
            return $this->refuse(
                'admin_tools_off',
                'Nothing was searched. Admin tools are turned off for this app. Say so and do not retry.',
            );
        }

        $agent = $this->contextAgent();
        $requester = $this->presentRequester();

        // isOwnerOf(), never isAdmin(): any company's admin passes that one and would read every other
        // company. isAppOwner() is only ever true on an app-key request.
        if ($agent === null || $requester === null || ! $requester->isOwnerOf($this->app)) {
            return $this->refuse(
                'not_app_owner',
                'Nothing was searched. Only an owner of this app, asking in their own private chat with you, can '
                    . 'search across companies, because the results are for them alone. Say so and do not retry.',
            );
        }

        $query = trim($query);

        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return $this->refuse(
                'query_too_short',
                'Nothing was searched. Ask for at least ' . self::MIN_QUERY_LENGTH . ' characters of the name, '
                    . 'email or phone, and do not retry with this one.',
            );
        }

        if (! CrossCompanyReadLedger::recordWholeApp($agent, $requester, $this->getName())) {
            return $this->refuse(
                'audit_unavailable',
                'Nothing was searched, because the search could not be recorded in the audit log. Say so and '
                    . 'suggest trying again later.',
            );
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit ?? self::DEFAULT_LIMIT));

        // One row past the limit says there are more; counting them all would scan the whole app twice.
        try {
            $found = $this->search($query)->limit($limit + 1)->get();
            $records = $found->take($limit);
            $rows = $this->present($records);
        } catch (Throwable $e) {
            report($e);

            return [
                'status' => 'error',
                'message' => 'The search failed, so it is not known whether anything matches. Say so and suggest '
                    . 'trying again later. Do not retry now.',
            ];
        }

        return [
            'count' => $records->count(),
            'truncated' => $found->count() > $limit,
            $this->resultKey() => $rows,
            ...($records->isEmpty() ? ['message' => 'Nothing in the app matches. Do not retry this query.'] : []),
        ];
    }

    /**
     * @return array{tenant_company_id: int, tenant_company: string|null}
     */
    protected function tenantCompany(int $id, ?string $name): array
    {
        return ['tenant_company_id' => $id, 'tenant_company' => $name];
    }

    /**
     * @return array{status: string, reason: string, message: string}
     */
    private function refuse(string $reason, string $message): array
    {
        return [
            'status' => 'refused',
            'reason' => $reason,
            'message' => $message,
        ];
    }
}
