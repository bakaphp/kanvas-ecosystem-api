<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        $schema = Schema::connection('intelligence');
        $schema->create('orchestrator_signal_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('receiver_id');
            $table->string('source');
            $table->text('parent_external_id');
            $table->char('idempotency_key', 64)->unique();
            $table->json('original_signal');
            $table->unsignedBigInteger('filesystem_id')->nullable();
            $table->unsignedBigInteger('approval_message_id')->nullable()->unique();
            $table->unsignedBigInteger('approval_request_id')->nullable();
            $table->string('state')->default('held');
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->boolean('owner_notified')->default(false);
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
            $table->index(['apps_id', 'companies_id', 'state'], 'signal_reviews_tenant_state');
        });
        $schema->create('orchestrator_signal_review_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->foreignId('review_id')->constrained('orchestrator_signal_reviews');
            $table->text('external_id')->collation('utf8mb4_bin');
            $table->text('parent_external_id');
            $table->unsignedInteger('segment_index');
            $table->text('title');
            $table->longText('content');
            $table->string('ingest_type');
            $table->unsignedBigInteger('suggested_project_id')->nullable();
            $table->text('suggested_name')->nullable();
            $table->text('dismissal_reason')->nullable();
            $table->string('record_type')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('reason_code');
            $table->double('confidence');
            $table->string('status');
            $table->string('destination_type')->nullable();
            $table->unsignedBigInteger('destination_id')->nullable();
            $table->unsignedBigInteger('resolved_message_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolver_id')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
            $table->unique(['review_id', 'segment_index'], 'review_segment_identity');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('intelligence');
        $schema->dropIfExists('orchestrator_signal_review_items');
        $schema->dropIfExists('orchestrator_signal_reviews');
    }
};
