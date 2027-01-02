<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->create('handoff_pipelines', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // 0 on both: the one pipeline every company uses until a company can have its own.
            $table->unsignedInteger('apps_id')->default(0);
            $table->unsignedInteger('companies_id')->default(0);
            $table->string('name', 64);
            $table->string('slug', 64);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['apps_id', 'companies_id', 'slug'], 'hp_tenant_slug_unique');
        });

        Schema::connection('crm')->create('handoff_pipeline_stages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('handoff_pipeline_id');
            $table->string('name', 64);
            $table->string('slug', 64);
            // What the stage means, whatever it is called: the rules read this, never the name.
            $table->string('kind', 32);
            $table->unsignedInteger('weight')->default(0);
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['handoff_pipeline_id', 'slug'], 'hps_pipeline_slug_unique');
        });

        Schema::connection('crm')->create('handoffs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedInteger('apps_id');
            $table->unsignedInteger('companies_id');
            $table->unsignedInteger('users_id');
            $table->unsignedBigInteger('leads_id');
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('handoff_pipeline_id');
            $table->unsignedBigInteger('handoff_pipeline_stage_id');
            $table->string('handoff_type', 32);
            // Free text on purpose: what a handoff is about, and when that counts as resolved, is defined
            // by the prompt and the few-shot of the agent that reads it, not by a list here.
            $table->string('need', 64)->nullable();
            $table->string('urgency', 32);
            // When a person has to have resolved it by: the urgency's window, or the time agreed with the customer.
            $table->timestamp('due_at')->nullable();
            // What it was opened with. A later request can make the two above stricter; these never change.
            $table->string('initial_urgency', 32);
            $table->timestamp('initial_due_at')->nullable();
            $table->text('summary')->nullable();
            $table->unsignedBigInteger('generated_by_agent_id')->nullable();
            $table->unsignedInteger('reminders_count')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            // When it was found still open past `due_at`. Once per handoff.
            $table->timestamp('escalated_at')->nullable();
            // When that reached a manager: null when the company has the alert off or nobody could receive it.
            $table->timestamp('managers_alerted_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('action_taken_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            // Written when it is resolved, against the deadline it had then: on_time or late, and by how much.
            $table->string('resolution_timing', 16)->nullable();
            $table->unsignedInteger('late_by_minutes')->nullable();
            $table->unsignedInteger('closed_by_users_id')->nullable();
            // What the handoff agent concluded the last time the handoff moved: a stage says what a
            // person did, this says whether the customer actually got what they needed.
            $table->boolean('need_met')->nullable();
            $table->timestamp('need_evaluated_at')->nullable();
            $table->string('need_evaluation', 500)->nullable();
            $table->string('close_reason', 255)->nullable();
            // Set while the handoff is open and cleared when it closes: the unique key is what keeps
            // two workers from opening a second handoff on the lead, and null never collides.
            $table->string('open_key', 96)->nullable()->unique('handoffs_open_key_unique');
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->index(['apps_id', 'companies_id', 'leads_id'], 'handoffs_tenant_lead_idx');
            $table->index(
                ['apps_id', 'companies_id', 'handoff_pipeline_stage_id', 'is_deleted'],
                'handoffs_tenant_stage_idx'
            );
            $table->index(['open_key', 'due_at'], 'handoffs_open_due_idx');
        });

        Schema::connection('crm')->create('users_handoff', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('handoff_id');
            $table->unsignedInteger('users_id');
            $table->string('role', 32);
            $table->timestamp('notified_at')->nullable();
            // The answer to "did you see this?" (yes, no, cancel): null until the person answers.
            $table->string('response', 16)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('last_reminded_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->unique(['handoff_id', 'users_id'], 'uh_handoff_user_unique');
            $table->index(['users_id', 'response', 'is_deleted'], 'uh_user_response_idx');
        });

        $now = now();
        $pipelineId = DB::connection('crm')->table('handoff_pipelines')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'apps_id' => 0,
            'companies_id' => 0,
            'name' => 'Default',
            'slug' => 'default',
            'is_default' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $stages = ['generated' => 'Generated', 'acknowledged' => 'Acknowledged', 'action_taken' => 'Action Taken', 'resolved' => 'Resolved', 'cancelled' => 'Cancelled'];
        $weight = 0;

        foreach ($stages as $kind => $name) {
            DB::connection('crm')->table('handoff_pipeline_stages')->insert([
                'handoff_pipeline_id' => $pipelineId,
                'name' => $name,
                'slug' => str_replace('_', '-', $kind),
                'kind' => $kind,
                'weight' => $weight++,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('crm')->dropIfExists('users_handoff');
        Schema::connection('crm')->dropIfExists('handoffs');
        Schema::connection('crm')->dropIfExists('handoff_pipeline_stages');
        Schema::connection('crm')->dropIfExists('handoff_pipelines');
    }
};
