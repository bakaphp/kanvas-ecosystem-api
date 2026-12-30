<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection('crm')->table('lead_campaign_recipients', function (Blueprint $table) {
            $table->enum('status', [
                'pending',
                'sent',
                'opened',
                'failed',
                'skipped',
                'sending',
                'unconfirmed',
                'delivered',
            ])->default('pending')->change();
            $table->string('recipient_type', 16)->nullable()->after('lead_campaigns_id');
            $table->unsignedBigInteger('recipient_id')->nullable()->after('recipient_type');
            $table->string('claim_token', 36)->nullable()->after('destination');
            $table->timestamp('claimed_at')->nullable()->after('claim_token');
            $table->timestamp('attempted_at')->nullable()->after('claimed_at');
            $table->timestamp('delivered_at')->nullable()->after('sent_at');
            $table->unsignedSmallInteger('attempt')->default(1)->after('delivered_at');
            $table->unsignedInteger('requested_by_users_id')->nullable()->after('attempt');
        });

        Schema::connection('crm')->table('lead_campaign_recipients', function (Blueprint $table) {
            $table->unique(
                ['lead_campaigns_id', 'recipient_type', 'recipient_id', 'attempt'],
                'lcr_campaign_recipient_attempt_uq'
            );
            $table->unsignedBigInteger('recipient_users_id')
                ->nullable()
                ->virtualAs("IF(recipient_type = 'user', recipient_id, NULL)")
                ->after('recipient_id');
            $table->index(['recipient_type', 'recipient_id', 'sent_at'], 'lcr_recipient_sent_idx');
            $table->index(['status', 'claimed_at'], 'lcr_status_claimed_idx');
        });
    }

    public function down(): void
    {
        DB::connection('crm')->table('lead_campaign_recipients')
            ->where('status', 'delivered')
            ->update(['status' => 'sent']);
        DB::connection('crm')->table('lead_campaign_recipients')
            ->whereIn('status', ['sending', 'unconfirmed'])
            ->update(['status' => 'failed']);

        Schema::connection('crm')->table('lead_campaign_recipients', function (Blueprint $table) {
            $table->dropIndex('lcr_status_claimed_idx');
            $table->dropIndex('lcr_recipient_sent_idx');
            $table->dropUnique('lcr_campaign_recipient_attempt_uq');
        });

        Schema::connection('crm')->table('lead_campaign_recipients', function (Blueprint $table) {
            $table->dropColumn([
                'recipient_users_id',
                'recipient_type',
                'recipient_id',
                'claim_token',
                'claimed_at',
                'attempted_at',
                'delivered_at',
                'attempt',
                'requested_by_users_id',
            ]);
        });

        Schema::connection('crm')->table('lead_campaign_recipients', function (Blueprint $table) {
            $table->enum('status', ['pending', 'sent', 'opened', 'failed', 'skipped'])->default('pending')->change();
        });
    }
};
