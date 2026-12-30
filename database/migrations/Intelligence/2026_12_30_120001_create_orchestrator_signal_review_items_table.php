<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('intelligence')->create('orchestrator_signal_review_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->foreignId('review_id')->constrained('orchestrator_signal_reviews');
            $table->text('external_id');
            $table->unsignedTinyInteger('segment_index');
            $table->unique(['review_id', 'segment_index'], 'signal_review_segment');
            $table->string('ingest_type');
            $table->longText('held');
            $table->string('suggested_type')->nullable();
            $table->unsignedBigInteger('suggested_id')->nullable();
            $table->string('reason');
            $table->double('confidence');
            $table->string('status');
            $table->string('destination_type')->nullable();
            $table->unsignedBigInteger('destination_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->dropIfExists('orchestrator_signal_review_items');
    }
};
