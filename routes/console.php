<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

Artisan::command('relay:register {id}', function () {
    $id = $this->argument('id');
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $id)) {
        $this->error('Use 1–64 letters, digits, underscores or hyphens.');
        return 1;
    }
    $token = Str::random(64);
    if (!DB::table('relay_agents')->insertOrIgnore(['id' => $id, 'token_hash' => hash('sha256', $token)])) {
        $this->error('Agent already exists.');
        return 1;
    }
    $this->line($token);
})->purpose('Register a disabled relay agent and issue its credential once');
