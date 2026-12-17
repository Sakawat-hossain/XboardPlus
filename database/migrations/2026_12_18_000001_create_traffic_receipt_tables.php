<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_traffic_reports', function (Blueprint $table) {
            $table->id();
            $table->string('source_key', 128);
            $table->string('report_id', 128);
            $table->unsignedBigInteger('server_id')->index();
            $table->string('server_type', 32);
            $table->char('payload_hash', 64);
            $table->decimal('server_rate', 10, 4)->default(1);
            $table->bigInteger('accounting_date')->index();
            $table->bigInteger('raw_u')->default(0);
            $table->bigInteger('raw_d')->default(0);
            $table->bigInteger('rated_u')->default(0);
            $table->bigInteger('rated_d')->default(0);
            $table->boolean('is_legacy')->default(false)->index();
            $table->unsignedInteger('total_chunks')->default(0);
            $table->unsignedInteger('completed_chunks')->default(0);
            $table->string('status', 24)->default('pending')->index();
            $table->text('last_error')->nullable();
            $table->bigInteger('completed_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->unique(['source_key', 'report_id'], 'v2_traffic_reports_source_report_unique');
        });

        Schema::create('v2_traffic_report_chunks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('traffic_report_id')->index();
            $table->unsignedInteger('chunk_index');
            $table->longText('payload');
            $table->string('status', 24)->default('pending')->index();
            $table->boolean('quota_enqueued')->default(false);
            $table->bigInteger('applied_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->unique(['traffic_report_id', 'chunk_index'], 'v2_traffic_chunks_report_idx_unique');
        });

        Schema::create('v2_pending_quota_checks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedBigInteger('traffic_report_id')->nullable()->index();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });

        Schema::create('v2_stat_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('record_at')->unique();
            $table->bigInteger('raw_server_total')->default(0);
            $table->bigInteger('receipt_raw_total')->default(0);
            $table->bigInteger('rated_user_total')->default(0);
            $table->bigInteger('receipt_rated_total')->default(0);
            $table->bigInteger('diff_raw')->default(0);
            $table->bigInteger('diff_rated')->default(0);
            $table->bigInteger('tolerance_bytes')->default(0);
            $table->boolean('flagged')->default(false)->index();
            $table->text('notes')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_stat_reconciliations');
        Schema::dropIfExists('v2_pending_quota_checks');
        Schema::dropIfExists('v2_traffic_report_chunks');
        Schema::dropIfExists('v2_traffic_reports');
    }
};
