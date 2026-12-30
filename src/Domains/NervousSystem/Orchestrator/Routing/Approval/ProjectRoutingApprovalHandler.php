<?php

declare(strict_types=1);

namespace Kanvas\NervousSystem\Orchestrator\Routing\Approval;

use Baka\Support\Str;
use Kanvas\Apps\Models\Apps;
use Kanvas\Companies\Models\Companies;
use Kanvas\Exceptions\ValidationException;
use Kanvas\Filesystem\Models\Filesystem;
use Kanvas\Intelligence\Agents\Contracts\AgentApprovalHandler;
use Kanvas\NervousSystem\Orchestrator\Routing\Actions\ResolveSignalReviewItemAction;
use Kanvas\NervousSystem\Project\Enums\ProjectIngestTypeEnum;
use Kanvas\NervousSystem\Project\Models\Project;
use Kanvas\Social\Messages\Models\Message;
use Kanvas\Social\Messages\Support\MessageApproval;
use Override;

/** Legacy project approvals predate persisted review items. */
class ProjectRoutingApprovalHandler implements AgentApprovalHandler
{
    // Stable discriminator the frontend switches on to render the "route to project" approve UI.
    public const string KIND = 'project_routing';

    /**
     * @param array<string, mixed> $context
     */
    #[Override]
    public function approve(Message $message, array $context): void
    {
        $projectId = (int) ($context['project_id'] ?? 0);
        $context = MessageApproval::context($message);
        if ($projectId <= 0) {
            throw new ValidationException('Select a project to route this signal to.');
        }

        $app = Apps::getById((int) $message->apps_id);
        $company = Companies::getById((int) $message->companies_id);

        /** @var Project $project */
        $project = Project::getByIdFromCompanyApp($projectId, $company, $app);

        $type = ProjectIngestTypeEnum::tryFrom((string) ($context['ingest_type'] ?? ''))
            ?? ProjectIngestTypeEnum::TRANSCRIPT;

        $content = (string) ($context['content'] ?? $message->contentText());
        if (trim($content) === '') {
            throw new ValidationException('Nothing to route — the held signal has no content.');
        }

        /** @var Filesystem|null $file */
        $file = $message->files()->whereKey((int) ($context['filesystem_id'] ?? 0))->first();

        ResolveSignalReviewItemAction::ingest(
            $project,
            $type,
            $content,
            $file,
            Str::trimToNull((string) ($context['body'] ?? '')),
        );
    }
}
