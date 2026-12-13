<?php
namespace App\Services;
use App\Models\{User, Setting};
use App\Utils\Helper;
use Illuminate\Support\Facades\{DB, Cache};

class FirstAdminService
{
    public function create(string $email, string $password): User
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) throw new \InvalidArgumentException('Valid email and password of at least 12 characters required');
        DB::table('installation_locks')->insertOrIgnore(['id' => 1]);
        $user = DB::transaction(function () use ($email, $password) {
            DB::table('installation_locks')->where('id', 1)->lockForUpdate()->first();
            if (User::exists()) throw new \RuntimeException('Installation requires an empty user table.');
            $user = User::withoutEvents(fn () => User::create([
                'email' => strtolower(trim($email)), 'password' => password_hash($password, PASSWORD_DEFAULT),
                'uuid' => Helper::guid(true), 'token' => Helper::guid(), 'is_admin' => 1,
            ]));
            foreach (['app_name' => 'XboardPlus', 'secure_path' => 'admin', 'stop_register' => 1] as $key => $value) Setting::createOrUpdate($key, $value);
            return $user;
        });
        Cache::forget(\App\Support\Setting::CACHE_KEY);
        app(\App\Support\Setting::class)->reload();
        return $user;
    }
}
