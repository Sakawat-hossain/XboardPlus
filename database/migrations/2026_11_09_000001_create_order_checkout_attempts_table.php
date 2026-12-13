<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('order_checkout_attempts', function (Blueprint $table) {
            $table->id();
            $table->integer('order_id')->unique();
            $table->integer('payment_id');
            $table->string('state', 16);
            $table->text('result')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('order_checkout_attempts'); }
};
