<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('intelligence')->create('orchestrator_signal_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('receiver_id');
            $table->string('source');
            $table->text('external_id');
            $table->char('identity', 64)->unique();
            $table->longText('original');
            $table->unsignedBigInteger('filesystem_id')->nullable();
            $table->unsignedBigInteger('approval_message_id')->nullable()->unique();
            $table->unsignedBigInteger('approval_request_id')->nullable()->unique();
            $table->string('status')->default('escalation_pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->boolean('ballot_locked')->default(false);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('owner_notified_at')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->dropIfExists('orchestrator_signal_reviews');
    }
};
