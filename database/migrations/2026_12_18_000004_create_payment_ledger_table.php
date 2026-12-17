<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_payment_ledger', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->string('trade_no', 64)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('payment_id')->index();
            $table->string('callback_no', 191)->nullable();
            $table->bigInteger('verified_amount')->default(0);
            $table->bigInteger('expected_amount')->nullable();
            $table->bigInteger('handling_amount')->default(0);
            $table->bigInteger('balance_delta')->default(0);
            $table->string('outcome', 32)->index();
            $table->string('reconciliation_status', 24)->default('none')->index();
            $table->text('notes')->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');

            $table->index(['payment_id', 'callback_no'], 'v2_payment_ledger_pay_cb_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_payment_ledger');
    }
};
