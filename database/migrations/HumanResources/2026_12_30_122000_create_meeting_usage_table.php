<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'hr';

    public function up(): void
    {
        Schema::connection('hr')->create('meeting_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            // No foreign keys: what a company spent stays on record after its meeting is deleted.
            $table->unsignedBigInteger('meetings_id');
            $table->unsignedBigInteger('meeting_transcripts_id')->nullable();
            $table->string('agent_kind', 16);
            $table->string('provider', 64);
            $table->string('model', 128);
            // Null when the provider reported no usage for the run.
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->decimal('audio_seconds', 12, 3)->nullable();
            // Null when the model has no model_pricing row: an unknown price is never written as 0.
            $table->decimal('cost_usd', 14, 6)->nullable();
            $table->dateTime('created_at');

            $table->index(['apps_id', 'companies_id', 'created_at'], 'meeting_usage_company_idx');
            $table->index('meetings_id', 'meeting_usage_meeting_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('hr')->dropIfExists('meeting_usage');
    }
};
