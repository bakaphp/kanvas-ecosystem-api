<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Exceptions\DuplicateSkillNameException;
use Kanvas\NervousSystem\Capability\Models\Skill;

class CreateSkillAction
{
    public function __construct(
        protected readonly SkillData $data,
        protected readonly ?int $actorUserId = null,
    ) {
    }

    public function execute(): Skill
    {
        $this->data->assertWithinLimits();

        try {
            return DB::connection('intelligence')->transaction(fn (): Skill => $this->create());
        } catch (UniqueConstraintViolationException) {
            throw DuplicateSkillNameException::for($this->data->name);
        }
    }

    private function create(): Skill
    {
        $skill = new Skill();
        $skill->apps_id = $this->data->app->getId();
        $skill->companies_id = $this->data->company?->getId() ?? 0;
        $skill->name = $this->data->name;
        $skill->description = $this->data->description;
        $skill->skill_type = $this->data->skillType->value;
        $skill->handler = $this->data->handler;
        $skill->definition = $this->data->definition;
        $skill->frameworks = $this->data->frameworks;
        $skill->version = $this->data->version;
        $skill->is_active = $this->data->isActive;
        $skill->saveOrFail();

        $skill->emitLedgerEvent(
            eventType: 'skill.created',
            payload: [
                'name' => $skill->name,
                'skill_type' => $skill->skill_type,
                'frameworks' => $skill->frameworks,
                'version' => $skill->version,
                'companies_id' => $skill->companies_id,
            ],
            actorType: $this->actorUserId !== null ? 'User' : 'System',
            actorId: $this->actorUserId,
        );

        return $skill;
    }
}
