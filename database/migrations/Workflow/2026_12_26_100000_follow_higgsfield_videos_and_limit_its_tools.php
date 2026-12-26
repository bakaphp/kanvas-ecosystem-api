<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Higgsfield, from its first real tool list (2026-12-26).
 *
 * `generate_video` answers at once and renders for one to three minutes, so it is a background job. Its result
 * lists generations (`results.0`) while `job_status` answers with one (`generation`). `ip_detected` waits for a
 * person to confirm they hold the rights, so it ends the wait.
 *
 * Only spending money is excluded. `apps_invoke` and `use_higgsfield` run other tools by name and would go
 * around both lists. Live ads, publishing, websites and access work once a person approves the call; generating
 * and estimating costs need nobody.
 */
return new class () extends Migration {
    protected $connection = 'workflow';

    private const array EXCLUDED = [
        'confirm_billing_purchase',
        'confirm_trial_cancel',
        'cancel_trial_auto_renewal',
        'renew_trial_auto_renewal',
        'schedule_trial_downgrade',
        'request_group_limit_increase',
        'gpu_rent',
        'gpu_generate',
        'gpu_job_start',
        'gpu_rental_exec',
        'gpu_rental_generate',
        'gpu_rental_prepare',
        'apps_invoke',
        'use_higgsfield',
    ];

    private const array APPROVAL_REQUIRED = [
        'meta_ads_connect',
        'meta_ads_write',
        'tiktok_connect',
        'tiktok_reconnect',
        'tiktok_prepare_publish',
        'tiktok_publish',
        'publish_katana_preset',
        'publish_playable_game',
        'publish_project',
        'confirm_project_publication_review',
        'save_project_publication_preview',
        'update_project_publication',
        'participate_in_contest',
        'submit_to_arena',
        'create_website',
        'deploy_website',
        'publish_website',
        'rename_website',
        'website_repo_access',
        'website_sharing',
        'share_project',
        'update_project_sharing',
        'workspace_member_pause',
        'reveal_generation',
        'sync_agents',
    ];

    public function up(): void
    {
        $this->changeMetadata(static fn (array $metadata): array => [
            ...$metadata,
            'exclude' => self::EXCLUDED,
            'approval_required' => self::APPROVAL_REQUIRED,
            'async_jobs' => [
                'generate_video' => [
                    'status_tool' => 'job_status',
                    'id_field' => 'results.0.id',
                    'start_status_field' => 'results.0.status',
                    'status_id_argument' => 'jobId',
                    'status_field' => 'generation.status',
                    'done_statuses' => [
                        'completed',
                        'canceled',
                        'failed',
                        'nsfw',
                        'ip_detected',
                    ],
                    'poll_seconds' => 15,
                    'timeout_seconds' => 1800,
                ],
            ],
        ]);
    }

    public function down(): void
    {
        $this->changeMetadata(static function (array $metadata): array {
            unset($metadata['async_jobs'], $metadata['approval_required']);

            return [...$metadata, 'exclude' => []];
        });
    }

    private function changeMetadata(Closure $change): void
    {
        $row = DB::connection('workflow')->table('integrations')
            ->where('name', 'higgsfield_mcp')
            ->where('apps_id', 0)
            ->first();

        if ($row === null) {
            return;
        }

        DB::connection('workflow')->table('integrations')->where('id', $row->id)->update([
            'metadata' => json_encode($change((array) json_decode((string) $row->metadata, true))),
            'updated_at' => now(),
        ]);
    }
};
