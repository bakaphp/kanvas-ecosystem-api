<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\DataTransferObject;

use Baka\Contracts\AppInterface;
use Baka\Contracts\CompanyInterface;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Enums\SkillTypeEnum;
use Kanvas\NervousSystem\Capability\Models\Skill as SkillModel;
use Kanvas\NervousSystem\Capability\Models\Tool;
use Spatie\LaravelData\Data;

/**
 * A null company is an app-wide skill. An update never moves a skill between scopes.
 */
class Skill extends Data
{
    /**
     * @param  array<int, string>  $frameworks  values from CapabilityFrameworkEnum
     * @param  array<string, mixed>|null  $definition
     */
    public function __construct(
        public readonly AppInterface $app,
        public readonly string $name,
        public readonly array $frameworks,
        public readonly SkillTypeEnum $skillType = SkillTypeEnum::SYSTEM,
        public readonly ?string $description = null,
        public readonly ?string $handler = null,
        public readonly ?array $definition = null,
        public readonly string $version = '1.0.0',
        public readonly bool $isActive = true,
        public readonly ?CompanyInterface $company = null,
    ) {
    }

    public static function fromMultiple(AppInterface $app, array $data, ?CompanyInterface $company = null): self
    {
        $definition = $data['definition'] ?? null;
        if (array_key_exists('tools', $data)) {
            $definition = [...(array) $definition, 'tools' => $data['tools']];
        }

        return new self(
            app: $app,
            name: (string) $data['name'],
            frameworks: array_map('strval', (array) $data['frameworks']),
            skillType: isset($data['skill_type'])
                ? SkillTypeEnum::from((string) $data['skill_type'])
                : SkillTypeEnum::SYSTEM,
            description: $data['description'] ?? null,
            handler: $data['handler'] ?? null,
            definition: $definition,
            version: (string) ($data['version'] ?? '1.0.0'),
            isActive: (bool) ($data['is_active'] ?? true),
            company: $company,
        );
    }

    /**
     * Build a Skill DTO for an update mutation — overlays the input array
     * onto the existing model's values so partial updates work.
     */
    public static function forUpdate(SkillModel $skill, AppInterface $app, array $data): self
    {
        $definition = $data['definition'] ?? $skill->definition;
        if (array_key_exists('tools', $data)) {
            $definition = [...(array) $definition, 'tools' => $data['tools']];
        } elseif (! array_key_exists('tools', (array) $definition) && $skill->declaredTools() !== []) {
            $definition = [...(array) $definition, 'tools' => $skill->declaredTools()];
        }

        return new self(
            app: $app,
            name: (string) ($data['name'] ?? $skill->name),
            frameworks: isset($data['frameworks'])
                ? array_map('strval', (array) $data['frameworks'])
                : (array) $skill->frameworks,
            skillType: isset($data['skill_type'])
                ? SkillTypeEnum::from((string) $data['skill_type'])
                : SkillTypeEnum::from($skill->skill_type),
            description: $data['description'] ?? $skill->description,
            handler: $data['handler'] ?? $skill->handler,
            definition: $definition,
            version: (string) ($data['version'] ?? $skill->version),
            isActive: (bool) ($data['is_active'] ?? $skill->is_active),
        );
    }

    /**
     * One rule for every writer: the GraphQL mutations and the released-skill installer. Not
     * `validate()`: Spatie's Data already declares that one static.
     */
    public function assertWithinLimits(): void
    {
        $this->validateFrameworks();
        $this->validateTools();

        if (! preg_match(SkillModel::NAME_PATTERN, $this->name)) {
            $this->refuse('Skill name "%s" must be lowercase letters, digits and dashes, at most 64 characters.', $this->name);
        }

        if (mb_strlen((string) $this->description) > SkillModel::MAX_DESCRIPTION_LENGTH) {
            $this->refuse('A skill description is one line of at most %d characters.', SkillModel::MAX_DESCRIPTION_LENGTH);
        }

        $instructions = (string) ($this->definition['instructions'] ?? '');
        if (! blank($instructions) && blank($this->description)) {
            $this->refuse('A skill needs a description: it is the line agents see to know when to load it.');
        }

        if (mb_strlen($instructions) > SkillModel::MAX_INSTRUCTIONS_LENGTH) {
            $this->refuse('Skill instructions are at most %d characters; split a longer procedure into files.', SkillModel::MAX_INSTRUCTIONS_LENGTH);
        }

        $this->validateFiles(mb_strlen($instructions));
    }

    private function validateFrameworks(): void
    {
        if ($this->frameworks === []) {
            $this->refuse('A skill must declare at least one framework.');
        }

        $valid = CapabilityFrameworkEnum::values();
        foreach ($this->frameworks as $framework) {
            if (! in_array($framework, $valid, true)) {
                $this->refuse('Unknown framework "%s". Allowed: %s', $framework, implode(', ', $valid));
            }
        }
    }

    private function validateTools(): void
    {
        $tools = $this->definition['tools'] ?? [];
        if (! is_array($tools) || ! array_is_list($tools)) {
            $this->refuse('Skill tools must be a list of tool names.');
        }

        if (count($tools) > SkillModel::MAX_TOOLS) {
            $this->refuse('A skill declares at most %d tools.', SkillModel::MAX_TOOLS);
        }

        foreach ($tools as $tool) {
            if (! is_string($tool) || trim($tool) === '') {
                $this->refuse('Every declared skill tool must have a non-empty name.');
            }
        }

        if ($tools === []) {
            return;
        }

        $existing = Tool::query()
            ->fromAppOrGlobal($this->app)
            ->notDeleted()
            ->whereIn('name', array_unique($tools))
            ->pluck('name')
            ->all();
        $unknown = array_values(array_diff(array_unique($tools), $existing));

        if ($unknown !== []) {
            $this->refuse(
                'Unknown tool(s) in skill definition: %s. Each tool must exist in this app or the global tool catalog.',
                implode(', ', $unknown),
            );
        }
    }

    private function validateFiles(int $packageLength): void
    {
        $files = (array) ($this->definition['files'] ?? []);

        if (count($files) > SkillModel::MAX_FILES) {
            $this->refuse('A skill bundles at most %d files.', SkillModel::MAX_FILES);
        }

        foreach ($files as $path => $content) {
            if (! is_string($path) || ! preg_match(SkillModel::FILE_PATH_PATTERN, $path)) {
                $this->refuse('Bundled file path "%s" must be relative, without "..", at most 128 characters.', (string) $path);
            }

            $length = mb_strlen((string) $content);
            if ($length > SkillModel::MAX_FILE_LENGTH) {
                $this->refuse('Bundled file "%s" is over %d characters.', $path, SkillModel::MAX_FILE_LENGTH);
            }

            $packageLength += $length;
        }

        if ($packageLength > SkillModel::MAX_PACKAGE_LENGTH) {
            $this->refuse('A skill with its files is at most %d characters.', SkillModel::MAX_PACKAGE_LENGTH);
        }
    }

    private function refuse(string $message, mixed ...$args): never
    {
        throw new ValidationException(sprintf($message, ...$args));
    }
}
