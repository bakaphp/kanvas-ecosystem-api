<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    protected $connection = 'event';

    public function up(): void
    {
        Schema::connection('event')->create('event_programs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('apps_id');
            $table->unsignedBigInteger('companies_id');
            $table->unsignedBigInteger('users_id');
            $table->string('name');
            $table->string('slug');
            $table->string('color', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('required_count')->nullable();
            $table->decimal('price', 12, 2)->nullable();
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->timestamps();

            $table->index(['apps_id', 'companies_id', 'is_deleted'], 'event_programs_tenant_index');
            $table->index(['apps_id', 'companies_id', 'slug'], 'event_programs_slug_index');
        });

        Schema::connection('event')->create('event_program_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('program_id');
            $table->unsignedBigInteger('event_id');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['program_id', 'event_id'], 'event_program_events_unique');
            $table->index('event_id', 'event_program_events_event_index');
        });
    }

    public function down(): void
    {
        Schema::connection('event')->dropIfExists('event_program_events');
        Schema::connection('event')->dropIfExists('event_programs');
    }
};
