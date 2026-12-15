<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Capability\Actions;

use Illuminate\Support\Facades\File;
use Kanvas\Apps\Models\Apps;
use Kanvas\Exceptions\ValidationException;
use Kanvas\NervousSystem\Capability\DataTransferObject\Skill as SkillData;
use Kanvas\NervousSystem\Capability\Enums\CapabilityFrameworkEnum;
use Kanvas\NervousSystem\Capability\Enums\SkillInstallOutcomeEnum;
use Kanvas\NervousSystem\Capability\Exceptions\DuplicateSkillNameException;
use Kanvas\NervousSystem\Capability\Models\Skill;
use Laravel\Ai\Skills\Skill as SkillFolder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * One released skill (a folder under `nervous-system.skills.released_path`) into one app, app-wide.
 * Installing never grants: an agent gets a released skill only through onboarding or an assignment.
 * An update reaches every agent that already holds the skill, by design.
 */
class InstallReleasedSkillAction
{
    private SkillInstallOutcomeEnum $outcome = SkillInstallOutcomeEnum::UNCHANGED;

    public function __construct(private readonly Apps $app, private readonly string $name)
    {
    }

    public static function isReleased(string $name): bool
    {
        return preg_match(Skill::NAME_PATTERN, $name) === 1
            && is_file(self::releasedPath() . '/' . $name . '/SKILL.md');
    }

    /**
     * @return list<string>
     */
    public static function releasedNames(): array
    {
        $names = array_map(
            static fn (string $file): string => basename(dirname($file)),
            glob(self::releasedPath() . '/*/SKILL.md') ?: [],
        );
        sort($names);

        return $names;
    }

    public function execute(): Skill
    {
        $data = $this->releasedData();
        $data->assertWithinLimits();

        $existing = $this->installed();
        if ($existing === null) {
            try {
                $skill = new CreateSkillAction($data)->execute();
                $this->outcome = SkillInstallOutcomeEnum::CREATED;

                return $skill;
            } catch (DuplicateSkillNameException) {
                // Another company's onboarding, or a parallel sync of this app, inserted it first.
                $existing = $this->installed() ?? throw DuplicateSkillNameException::for($this->name);
            }
        }

        if ($this->matches($existing, $data)) {
            $this->outcome = SkillInstallOutcomeEnum::UNCHANGED;

            return $existing;
        }

        $this->outcome = SkillInstallOutcomeEnum::UPDATED;

        return new UpdateSkillAction(
            $existing,
            new SkillData(
                app: $this->app,
                name: $data->name,
                frameworks: $data->frameworks,
                description: $data->description,
                definition: $data->definition,
                version: $existing->nextVersion(),
                isActive: $existing->is_active,
            ),
        )->execute();
    }

    public function outcome(): SkillInstallOutcomeEnum
    {
        return $this->outcome;
    }

    private static function releasedPath(): string
    {
        return rtrim((string) config('nervous-system.skills.released_path'), '/');
    }

    private function releasedData(): SkillData
    {
        $directory = self::releasedPath() . '/' . $this->name;
        $folder = self::isReleased($this->name) ? SkillFolder::fromDirectory($directory) : null;

        if ($folder === null) {
            throw new ValidationException(sprintf('"%s" is not a released skill (no SKILL.md with a description).', $this->name));
        }

        if ($folder->name !== $this->name) {
            throw new ValidationException(sprintf('Released skill folder "%s" names itself "%s"; they must match.', $this->name, $folder->name));
        }

        $definition = [
            'instructions' => (string) $folder->instructions,
            'files' => $this->bundledFiles($directory),
        ];
        $frontMatter = $this->frontMatter($directory);
        if (array_key_exists('tools', $frontMatter)) {
            $definition['tools'] = $frontMatter['tools'];
        }

        return new SkillData(
            app: $this->app,
            name: $this->name,
            frameworks: [CapabilityFrameworkEnum::NEURON->value, CapabilityFrameworkEnum::LARAVEL->value],
            description: (string) $folder->description,
            definition: $definition,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function frontMatter(string $directory): array
    {
        $contents = File::get($directory . '/SKILL.md');
        if (preg_match('/\\A---\\R(.*?)\\R---(?:\\R|$)/s', $contents, $matches) !== 1) {
            return [];
        }

        $metadata = Yaml::parse($matches[1]);

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * fromDirectory() keeps a path and no file contents; the agent loads from the row, never from disk,
     * so every file is copied in here or it is gone.
     *
     * @return array<string, string>
     */
    private function bundledFiles(string $directory): array
    {
        $files = [];
        foreach (File::allFiles($directory) as $file) {
            /** @var SplFileInfo $file */
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if ($path !== 'SKILL.md') {
                $files[$path] = $file->getContents();
            }
        }
        ksort($files);

        return $files;
    }

    private function installed(): ?Skill
    {
        return Skill::query()
            ->where('apps_id', $this->app->getId())
            ->where('companies_id', 0)
            ->where('name', $this->name)
            ->notDeleted()
            ->first();
    }

    private function matches(Skill $skill, SkillData $data): bool
    {
        return $skill->description === $data->description
            && $skill->instructions() === trim((string) ($data->definition['instructions'] ?? ''))
            && $skill->bundledFiles() === $data->definition['files']
            && $skill->declaredTools() === array_values(array_map('strval', (array) ($data->definition['tools'] ?? [])))
            && $skill->frameworks === $data->frameworks;
    }
}
