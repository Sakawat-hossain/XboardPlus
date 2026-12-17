<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_node_sync_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('node_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('entity_type', 24)->default('user');
            $table->string('event', 64);
            $table->string('desired_action', 32)->default('sync');
            $table->unsignedBigInteger('revision')->index();
            $table->string('status', 24)->default('pending')->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->bigInteger('next_retry_at')->nullable()->index();
            $table->bigInteger('published_at')->nullable();
            $table->bigInteger('socket_accepted_at')->nullable();
            $table->bigInteger('confirmed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->text('payload')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->index(['node_id', 'user_id', 'status'], 'v2_node_sync_node_user_status_idx');
        });

        Schema::table('v2_server', function (Blueprint $table) {
            $table->string('agent_version', 64)->nullable();
            $table->boolean('supports_report_id')->default(false);
            $table->boolean('supports_sync_ack')->default(false);
            $table->boolean('supports_device_leases')->default(false);
            $table->bigInteger('last_sync_success_at')->nullable();
        });

        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->string('agent_version', 64)->nullable();
            $table->boolean('supports_report_id')->default(false);
            $table->boolean('supports_sync_ack')->default(false);
            $table->boolean('supports_device_leases')->default(false);
            $table->bigInteger('last_sync_success_at')->nullable();
        });

        Schema::create('v2_node_enrollment_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('machine_id')->index();
            $table->char('token_hash', 64)->unique();
            $table->bigInteger('expires_at')->index();
            $table->bigInteger('used_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_node_enrollment_tokens');

        Schema::table('v2_server_machine', function (Blueprint $table) {
            $table->dropColumn([
                'agent_version',
                'supports_report_id',
                'supports_sync_ack',
                'supports_device_leases',
                'last_sync_success_at',
            ]);
        });

        Schema::table('v2_server', function (Blueprint $table) {
            $table->dropColumn([
                'agent_version',
                'supports_report_id',
                'supports_sync_ack',
                'supports_device_leases',
                'last_sync_success_at',
            ]);
        });

        Schema::dropIfExists('v2_node_sync_deliveries');
    }
};
