<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use App\Services\FirstAdminService;

class PlusInstall extends Command
{
    protected $signature = 'plus:install {email} {--password= : Administrator password (min 12 chars; prompts interactively if omitted)}';
    protected $description = 'Create the first XboardPlus administrator on a clean installation';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $this->error('A valid email is required.'); return 1; }
        if (!config('app.key')) { $this->error('Run key:generate first.'); return 1; }
        if (Artisan::call('migrate', ['--force' => true]) !== 0) { $this->error(Artisan::output()); return 1; }
        $password = (string) ($this->option('password') ?: $this->secret('Administrator password (12 characters minimum)'));
        try {
            app(FirstAdminService::class)->create($email, $password);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $this->error($e->getMessage()); return 1;
        }
        $this->info('Installed. Sign in at /admin.');
        return 0;
    }
}
