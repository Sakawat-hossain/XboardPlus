<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('order_checkout_attempts')) {
            return;
        }

        if (!Schema::hasColumn('order_checkout_attempts', 'expected_amount')) {
            Schema::table('order_checkout_attempts', function (Blueprint $table) {
                $table->integer('expected_amount')->nullable()->after('payment_id');
            });
        }

        Schema::table('order_checkout_attempts', function (Blueprint $table) {
            try {
                $table->dropUnique(['order_id']);
            } catch (\Throwable) {
                // Index may already have been replaced.
            }
        });

        Schema::table('order_checkout_attempts', function (Blueprint $table) {
            $table->unique(['order_id', 'payment_id'], 'order_checkout_attempts_order_payment_unique');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('order_checkout_attempts')) {
            return;
        }

        Schema::table('order_checkout_attempts', function (Blueprint $table) {
            try {
                $table->dropUnique('order_checkout_attempts_order_payment_unique');
            } catch (\Throwable) {
            }
        });

        if (Schema::hasColumn('order_checkout_attempts', 'expected_amount')) {
            Schema::table('order_checkout_attempts', function (Blueprint $table) {
                $table->dropColumn('expected_amount');
            });
        }

        Schema::table('order_checkout_attempts', function (Blueprint $table) {
            $table->unique('order_id');
        });
    }
};
