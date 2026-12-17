<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_mail_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('rule', 48)->index();
            $table->string('cycle_key', 128);
            $table->string('email', 191)->nullable();
            $table->string('status', 24)->default('queued')->index();
            $table->string('skip_reason', 128)->nullable();
            $table->text('error')->nullable();
            $table->bigInteger('scheduled_for')->nullable();
            $table->bigInteger('sent_at')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->unique(['user_id', 'rule', 'cycle_key'], 'v2_mail_reminder_user_rule_cycle_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_mail_reminder_logs');
    }
};
