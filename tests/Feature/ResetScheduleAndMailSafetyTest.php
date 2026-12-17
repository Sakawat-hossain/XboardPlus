<?php

namespace Tests\Feature;

use App\Http\Controllers\V2\Admin\ConfigController;
use App\Http\Requests\Admin\ConfigSave;
use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailReminderLog;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\MailService;
use App\Services\SmartReminderService;
use App\Services\TrafficResetService;
use App\Support\MailTemplateParser;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResetScheduleAndMailSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_reset_change_recalculates_inherited_users_only_and_locks_month_rollover(): void
    {
        admin_setting(['reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]);

        $inheritedPlan = Plan::create([
            'name' => 'Inherited Plan',
            'transfer_enable' => 10,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_FOLLOW_SYSTEM,
        ]);
        $explicitPlan = Plan::create([
            'name' => 'Explicit Yearly Plan',
            'transfer_enable' => 10,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER,
        ]);

        $uInherited = User::withoutEvents(fn () => User::create([
            'email' => 'inherit@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $inheritedPlan->id,
            'transfer_enable' => 10737418240,
            'expired_at' => Carbon::now()->addDays(40)->timestamp,
            'next_reset_at' => Carbon::now()->addDays(15)->timestamp,
        ]));
        $uExplicit = User::withoutEvents(fn () => User::create([
            'email' => 'explicit@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $explicitPlan->id,
            'transfer_enable' => 10737418240,
            'expired_at' => Carbon::now()->addDays(40)->timestamp,
            'next_reset_at' => null,
        ]));

        // Admin saves global reset_traffic_method = FIRST_DAY_MONTH.
        $req = ConfigSave::create('/api/v2/admin/config/save', 'POST', [
            'reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
        ]);
        $req->setContainer(app());
        $req->validateResolved();
        app(ConfigController::class)->save($req);

        $expectedNext = app(TrafficResetService::class)->calculateNextResetTime($uInherited->fresh());
        $this->assertSame($expectedNext?->timestamp, (int) $uInherited->fresh()->next_reset_at);
        $this->assertNull($uExplicit->fresh()->next_reset_at);

        // Changing global reset_traffic_method to NEVER prevents scheduled reset under lock.
        admin_setting(['reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER]);
        $uInherited->forceFill(['next_reset_at' => time() - 10])->saveQuietly();
        $this->assertFalse(app(TrafficResetService::class)->performReset($uInherited, TrafficResetLog::SOURCE_CRON));
    }

    public function test_mail_template_parser_dedupe_watermark_and_stale_job_abort(): void
    {
        // HtmlSanitizer strips javascript:/onclick inside HTML tags while preserving normal text, and MailTemplateParser escapes injected values.
        $sanitized = \App\Support\HtmlSanitizer::sanitize('<a href="javascript:alert(1)" onclick="alert(2)">Click</a> online=true');
        $this->assertStringNotContainsString('javascript:', $sanitized);
        $this->assertStringNotContainsString('onclick=', $sanitized);
        $this->assertStringContainsString('online=true', $sanitized);

        $rendered = MailTemplateParser::render(
            'Hi {{ name | Guest }} {{ missing | Fallback }}',
            ['name' => '<script>bad</script>']
        );
        $this->assertSame('Hi &lt;script&gt;bad&lt;/script&gt; Fallback', $rendered);

        // Smart reminder watermark skips pre-existing overdue users, catches newly eligible ones, and prevents overlap.
        $plan = Plan::create(['name' => 'Mail Plan', 'transfer_enable' => 10, 'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]);
        $now = time();
        $uNew = User::withoutEvents(fn () => User::create([
            'email' => 'remind-new@example.test',
            'password' => bcrypt('secret'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan->id,
            'transfer_enable' => 1000,
            'u' => 850,
            'd' => 0,
            'expired_at' => $now + 86400, // within 24h expire + >80% traffic
            'remind_expire' => 1,
            'remind_traffic' => 1,
        ]));

        admin_setting([
            'smart_reminder_enable' => 1,
            'smart_reminder_enabled_at' => $now - 600,
            'smart_reminder_expire_24h' => 1,
            'smart_reminder_traffic_80' => 1,
            'smart_reminder_max_per_run' => 100,
            'smart_reminder_reserved_auth_slots' => 10,
        ]);

        Queue::fake();
        $smartRes = app(SmartReminderService::class)->dispatchBatch(dryRun: false);
        $this->assertSame(2, $smartRes['queued']);

        // Second pass in the same cycle is deduped via MailReminderLog.
        $smartRes2 = app(SmartReminderService::class)->dispatchBatch(dryRun: false);
        $this->assertSame(0, $smartRes2['queued']);
        $this->assertGreaterThanOrEqual(2, MailReminderLog::where('user_id', $uNew->id)->count());

        // Legacy MailService skips expire/traffic checks already covered by active Smart Reminders.
        $legacyStats = app(MailService::class)->processUsersInChunks(50);
        $this->assertSame(0, $legacyStats['expire_emails']);
        $this->assertSame(0, $legacyStats['traffic_emails']);

        // SendEmailJob aborts cleanly if user renewed subscription before mail job actually executes.
        $uNew->update(['expired_at' => $now + 86400 * 60]);
        $log = MailReminderLog::where('user_id', $uNew->id)->where('rule', 'smartExpire24h')->firstOrFail();
        $job = new SendEmailJob([
            'email' => $uNew->email,
            'subject' => 'Expiring soon',
            'template_name' => 'smartExpire24h',
            'template_value' => [],
            'reminder_user_id' => $uNew->id,
            'reminder_rule' => 'smartExpire24h',
            'reminder_log_id' => $log->id,
        ]);
        $job->handle();

        $this->assertSame(MailReminderLog::STATUS_SKIPPED_STALE, $log->fresh()->status);
        $this->assertSame(0, MailLog::where('email', $uNew->email)->count());
    }
}
