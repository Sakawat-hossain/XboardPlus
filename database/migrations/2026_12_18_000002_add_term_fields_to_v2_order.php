<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_order', function (Blueprint $table) {
            $table->bigInteger('term_start_at')->nullable();
            $table->bigInteger('term_end_at')->nullable();
            $table->bigInteger('term_net_amount')->nullable();
            $table->boolean('surplus_review_required')->default(false);
            $table->string('surplus_review_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_order', function (Blueprint $table) {
            $table->dropColumn([
                'term_start_at',
                'term_end_at',
                'term_net_amount',
                'surplus_review_required',
                'surplus_review_reason',
            ]);
        });
    }
};
