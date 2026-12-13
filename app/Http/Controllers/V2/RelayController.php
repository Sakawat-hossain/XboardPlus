<?php

namespace App\Http\Controllers\V2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RelayController
{
    public function agents()
    {
        return response()->json(['data' => DB::table('relay_agents')->orderBy('id')->get([
            'id', 'listener', 'enabled', 'desired_revision', 'applied_revision', 'connections', 'last_seen_at'
        ])]);
    }

    public function save(Request $request)
    {
        $data = $request->validate(['id' => 'required|string', 'enabled' => 'required|boolean', 'desired_revision' => 'required|integer|min:1']);
        $count = DB::table('relay_agents')->where('id', $data['id'])->where('desired_revision', $data['desired_revision'])
            ->update(['enabled' => (bool)$data['enabled'], 'desired_revision' => DB::raw('desired_revision + 1')]);
        abort_unless($count, 409, 'Agent changed. Refresh before editing.');
        return response()->json(['data' => true]);
    }

    public function heartbeat(Request $request)
    {
        $token = $request->bearerToken();
        abort_unless($token, 401);
        $data = $request->validate([
            'id' => 'required|string|max:64',
            'connections' => 'required|integer|between:0,100000',
            'listener' => ['required', 'string', 'max:128', 'regex:/^[^\s\x00-\x1f]+$/'],
            'applied_revision' => 'required|integer|min:0',
        ]);
        $state = DB::table('relay_agents')
            ->where('id', $data['id'])
            ->first(['enabled', 'desired_revision', 'token_hash']);
        abort_unless($state && hash_equals((string) $state->token_hash, hash('sha256', (string) $token)), 401);
        abort_if($data['applied_revision'] > $state->desired_revision, 409);
        DB::table('relay_agents')->where('id', $data['id'])->update([
            'connections' => $data['connections'],
            'listener' => $data['listener'],
            'applied_revision' => $data['applied_revision'],
            'last_seen_at' => now(),
        ]);
        return response()->json(['enabled' => (bool)$state->enabled, 'revision' => (int)$state->desired_revision]);
    }
}
