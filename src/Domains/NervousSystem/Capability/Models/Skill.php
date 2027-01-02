<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Models;

use Baka\Casts\Json;
use Baka\Traits\UuidTrait;
use Dyrynda\Database\Support\CascadeSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Kanvas\Approvals\Traits\HasApprovals;
use Kanvas\Apps\Models\AppKey;
use Kanvas\Companies\Models\Companies;
use Kanvas\Companies\Models\CompaniesBranches;
use Kanvas\Companies\Support\LocationContext;
use Kanvas\Intelligence\Agents\Models\Agent;
use Kanvas\NervousSystem\Capability\Approvals\SkillProposalPolicyService;
use Kanvas\NervousSystem\Ledger\Traits\EmitsLedgerEventsForEntity;
use Kanvas\NervousSystem\Models\BaseModel;
use Override;

/**
 * A skill never leaves its app. Inside it, a skill is shared by every company (`companies_id = 0`) or
 * belongs to one. `definition` is `{instructions, files: {path: content}, tools: [name]}`.
 *
 * @property int $id
 * @property string $uuid
 * @property int $apps_id
 * @property int $companies_id
 * @property string $name
 * @property string|null $description
 * @property string $skill_type
 * @property string|null $handler
 * @property array|null $definition
 * @property array $frameworks
 * @property string $version
 * @property bool $is_active
 * @property int $agents_using_count
 * @property bool $is_deleted
 * @property Carbon $created_at
 * @property Carbon|null $updated_at
 */
class Skill extends BaseModel
{
    use CascadeSoftDeletes;
    use EmitsLedgerEventsForEntity;
    use HasApprovals;
    use UuidTrait;

    /** What the model passes back to `load_skill`. */
    public const string NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    /** The agent's directory line, paid for on every turn. */
    public const int MAX_DESCRIPTION_LENGTH = 120;

    public const int MAX_INSTRUCTIONS_LENGTH = 6000;

    /** Far under BoundToolResultsMiddleware's per-result cut, so no step of a file is ever truncated. */
    public const int MAX_FILE_LENGTH = 20000;

    /** The file list rides every first load. */
    public const int MAX_FILES = 10;

    public const int MAX_TOOLS = 20;

    /** Loading every file in one turn stays well inside the turn's tool-output budget. */
    public const int MAX_PACKAGE_LENGTH = 60000;

    public const string FILE_PATH_PATTERN = '/^(?!.*\.\.)[A-Za-z0-9._\/-]{1,128}$/';

    protected $cascadeDeletes = ['agentGrants'];

    protected $table = 'nervous_system_skills';

    public $timestamps = true;

    protected $guarded = ['live_name'];

    #[Override]
    protected function casts(): array
    {
        return [
            'apps_id' => 'integer',
            'companies_id' => 'integer',
            'definition' => Json::class,
            'frameworks' => Json::class,
            'is_active' => 'boolean',
            'agents_using_count' => 'integer',
            'is_deleted' => 'boolean',
        ];
    }

    public function agentGrants(): HasMany
    {
        return $this->hasMany(AgentSkill::class, 'skill_id', 'id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', 1)->where('is_deleted', 0);
    }

    public function scopeForFramework(Builder $query, string $framework): Builder
    {
        return $query->whereJsonContains('frameworks', $framework);
    }

    /**
     * The trait's version includes shared rows only when Souk's cross-company variants flag is on; an
     * app-wide skill is visible to every company of its app whatever that flag says.
     */
    #[Override]
    public function scopeFromCompanyOrGlobal(Builder $query, mixed $company = null): Builder
    {
        $column = $this->getTable() . '.companies_id';

        if (app()->bound(AppKey::class) && ! app()->bound(CompaniesBranches::class)) {
            return $query->where($column, '>=', 0);
        }

        $company = $company instanceof Companies ? $company : LocationContext::companyToScope($this);

        return $query->whereIn($column, [0, $company->getId()]);
    }

    /**
     * Only an agent's proposal is gated (SkillProposalPolicyService), and explicitly: an admin's own edit
     * must never open an approval.
     */
    protected static function approvalUsesLifecycleTriggers(): bool
    {
        return false;
    }

    /**
     * The query twin of isAvailableTo(). Not fromCompanyOrGlobal(): with an app key bound that opens to
     * every company of the app, and a caller preferring the company row would then pick another
     * company's skill.
     */
    public function scopeAvailableTo(Builder $query, Agent $agent): Builder
    {
        return $query
            ->where($this->getTable() . '.apps_id', $agent->apps_id)
            ->whereIn($this->getTable() . '.companies_id', [0, $agent->companies_id]);
    }

    /** The company's copy first, so `first()` picks the override of an app-wide skill. */
    public function scopeNamedFor(Builder $query, Agent $agent, string $name): Builder
    {
        return $query
            ->availableTo($agent)
            ->where($this->getTable() . '.name', $name)
            ->orderByDesc($this->getTable() . '.companies_id');
    }

    /**
     * Null when the agent may propose new text for this skill; otherwise why not, worded for the agent.
     * A waiting proposal is checked first: a new skill's draft is inactive while it waits.
     */
    public function whyNotRevisableBy(Agent $agent): ?string
    {
        if ($this->pendingApproval(SkillProposalPolicyService::APPROVAL_TYPE) !== null) {
            return "A proposal for the skill \"{$this->name}\" is already waiting for approval.";
        }

        if (! $this->is_active) {
            return "A skill named \"{$this->name}\" exists but is switched off; an admin can edit and turn it on.";
        }

        if (! $this->isHeldBy($agent)) {
            return "A skill named \"{$this->name}\" exists but is not assigned to this agent; "
                . 'ask an admin to assign it.';
        }

        return null;
    }

    public function isAppWide(): bool
    {
        return $this->companies_id === 0;
    }

    public function isHeldBy(Agent $agent): bool
    {
        return AgentSkill::query()
            ->where('agent_id', $agent->getId())
            ->where('skill_id', $this->getId())
            ->active()
            ->notExpired()
            ->exists();
    }

    public function isAvailableTo(Agent $agent): bool
    {
        return $this->apps_id === (int) $agent->apps_id
            && ($this->isAppWide() || $this->companies_id === (int) $agent->companies_id);
    }

    public function nextVersion(): string
    {
        $parts = array_map('intval', explode('.', $this->version)) + [0, 0, 0];
        $parts[2]++;

        return implode('.', array_slice($parts, 0, 3));
    }

    public function instructions(): string
    {
        return trim((string) ($this->definition['instructions'] ?? ''));
    }

    /**
     * @return list<string>
     */
    public function declaredTools(): array
    {
        $tools = $this->definition['tools'] ?? [];
        if (! is_array($tools) || ! array_is_list($tools)) {
            return [];
        }

        $tools = array_map('trim', array_filter($tools, 'is_string'));

        return array_values(array_unique(array_filter($tools, static fn (string $tool): bool => $tool !== '')));
    }

    /** Admin edits may keep the version; grant counters and timestamps do not change the procedure. */
    public function revisionFingerprint(): string
    {
        $procedure = $this->only([
            'name',
            'description',
            'skill_type',
            'handler',
            'definition',
            'frameworks',
            'version',
            'is_active',
        ]);

        return hash('sha256', json_encode(Arr::sortRecursive($procedure), JSON_THROW_ON_ERROR));
    }

    /**
     * Sorted by path: MySQL hands JSON object keys back shortest first, not in the order they were written.
     *
     * @return array<string, string>
     */
    public function bundledFiles(): array
    {
        $files = array_map('strval', (array) ($this->definition['files'] ?? []));
        ksort($files);

        return $files;
    }
}
