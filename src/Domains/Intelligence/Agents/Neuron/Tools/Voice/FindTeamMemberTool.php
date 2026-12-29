<?php

declare(strict_types=1);

namespace Kanvas\Intelligence\Agents\Neuron\Tools\Voice;

use Baka\Support\Str;
use Kanvas\Intelligence\Agents\Attributes\AgentTool;
use Kanvas\Intelligence\Agents\Contracts\RequiresPersonPresent;
use Kanvas\Intelligence\Agents\Neuron\Tools\Concerns\HasConversationHuman;
use Kanvas\Intelligence\Agents\Neuron\Tools\Traits\HasKanvasContext;
use Kanvas\Intelligence\Agents\Neuron\Tools\Voice\Concerns\ActsForPresentRequester;
use Kanvas\Intelligence\Agents\Support\CompanyTeam;
use Kanvas\Users\Models\Users;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\Tool;
use NeuronAI\Tools\ToolProperty;
use Override;

/**
 * Finds colleagues (active members of the agent's company in the app, the membership the staff caller
 * check uses) by name, so a staff member can have one called with `request_call(user_id)`. Staff only,
 * like `request_call`: a customer never gets the team or its phones.
 */
#[AgentTool(name: 'Find Team Member', category: 'voice', readOnly: true)]
class FindTeamMemberTool extends Tool implements RequiresPersonPresent
{
    use ActsForPresentRequester;
    use HasConversationHuman;
    use HasKanvasContext;

    protected string $name = 'find_team_member';

    protected ?string $description = 'Finds people who work at this company (colleagues, not customer contacts) '
        . 'by name, for the person you are talking to. Returns up to 5, each with user_id, name, email, phone '
        . 'and has_phone. To have one of them called, pass their user_id to request_call.';

    /**
     * @return array<int, ToolProperty>
     */
    #[Override]
    protected function properties(): array
    {
        return [
            new ToolProperty(
                name: 'name',
                type: PropertyType::STRING,
                description: 'The colleague\'s name, or part of it ("Max", "Max Castro").',
                required: true,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(string $name): array
    {
        if (! $this->hasTenantContext()) {
            return $this->tenantContextMissingError('team member search');
        }

        if ($this->presentRequester() === null) {
            return $this->noRequester('Nothing was looked up.');
        }

        $name = trim($name);
        if ($name === '') {
            return [
                'status' => 'refused',
                'reason' => 'no_name',
                'message' => 'Say the name of the colleague to look for.',
            ];
        }

        $members = new CompanyTeam($this->app, $this->company)->findByName($name);

        return [
            'status' => 'success',
            'count' => count($members),
            'members' => array_map($this->present(...), $members),
            'message' => $members === []
                ? "No one at {$this->company->name} matches \"{$name}\"."
                : 'Only these work at the company. If none is who they meant, ask again; never guess.',
        ];
    }

    /**
     * @return array{user_id: int, name: string, email: string|null, phone: string|null, has_phone: bool}
     */
    private function present(Users $member): array
    {
        $phone = CompanyTeam::phoneOf($member);

        return [
            'user_id' => (int) $member->getId(),
            'name' => Str::trimToNull($member->fullName()) ?? (string) $member->displayname,
            'email' => Str::trimToNull($member->email),
            'phone' => $phone,
            'has_phone' => $phone !== null,
        ];
    }
}
