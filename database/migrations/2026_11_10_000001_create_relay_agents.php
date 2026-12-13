<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('relay_agents', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('token_hash', 64);
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('desired_revision')->default(1);
            $table->unsignedBigInteger('applied_revision')->nullable();
            $table->unsignedInteger('connections')->default(0);
            $table->string('listener', 128)->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relay_agents');
    }
};
