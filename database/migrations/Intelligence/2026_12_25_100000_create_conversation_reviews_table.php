<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'intelligence';

    public function up(): void
    {
        Schema::connection('intelligence')->create('conversation_reviews', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('leads_id');
            $table->unsignedBigInteger('agent_id')->nullable();
            // The agent_versions row made by the last edit before the agent wrote. It holds the wording that edit
            // replaced, not the one in use: it only groups reviews of the same prompt. Null: not edited yet.
            $table->unsignedBigInteger('last_edit_version_id')->nullable();
            $table->unsignedTinyInteger('score');
            $table->string('verdict', 16);
            // The message that shows the worst problem.
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('last_message_id');
            $table->json('findings');
            $table->text('lesson')->nullable();
            // Null: only the rules looked at it.
            $table->string('model')->nullable();
            // The dealer's own days, both included.
            $table->date('period_from');
            $table->date('period_to');
            $table->string('status', 16)->default('pending');
            $table->text('note')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->boolean('is_deleted')->default(false);

            // Not unique: a conversation reviewed again gets a new row, so both results can be compared.
            $table->index(['apps_id', 'leads_id', 'last_message_id'], 'conversation_review_lead_message');
            $table->index(['apps_id', 'companies_id', 'score'], 'conversation_review_company_score');
            $table->index(['apps_id', 'agent_id', 'score'], 'conversation_review_agent_score');
            $table->index(['apps_id', 'period_to'], 'conversation_review_period');
        });
    }

    public function down(): void
    {
        Schema::connection('intelligence')->dropIfExists('conversation_reviews');
    }
};
