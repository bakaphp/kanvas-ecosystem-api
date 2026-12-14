<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('lead_campaigns', function (Blueprint $table) {
            $table->enum('status', [
                'scheduled',
                'sending',
                'sent',
                'failed',
                'building',
                'pending_approval',
                'paused',
                'cancelled',
            ])->default('sending')->change();
            $table->string('recipient_type', 16)->default('lead')->after('channel');
            $table->string('notification_type', 64)->nullable()->after('recipient_type');
            $table->json('settings')->nullable()->after('criteria');
            $table->unsignedBigInteger('approval_request_id')->nullable()->after('settings');
            $table->char('content_hash', 64)->nullable()->after('approval_request_id');
        });
    }

    public function down(): void
    {
        DB::connection('crm')->table('lead_campaigns')
            ->whereIn('status', ['cancelled', 'building', 'pending_approval'])
            ->update(['status' => 'failed']);
        DB::connection('crm')->table('lead_campaigns')
            ->where('status', 'paused')
            ->update(['status' => 'sending']);

        Schema::connection('crm')->table('lead_campaigns', function (Blueprint $table) {
            $table->dropColumn([
                'recipient_type',
                'notification_type',
                'settings',
                'approval_request_id',
                'content_hash',
            ]);
        });

        Schema::connection('crm')->table('lead_campaigns', function (Blueprint $table) {
            $table->enum('status', ['scheduled', 'sending', 'sent', 'failed'])->default('sending')->change();
        });
    }
};
