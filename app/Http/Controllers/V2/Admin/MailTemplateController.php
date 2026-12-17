<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MailTemplateController extends Controller
{
    public function list()
    {
        $dbTemplates = MailTemplate::all()->keyBy('name');

        $result = [];
        foreach (MailTemplate::TEMPLATES as $name => $meta) {
            $db = $dbTemplates->get($name);
            $result[] = [
                'name' => $name,
                'label' => $meta['label'],
                'customized' => $db !== null,
                'subject' => $db?->subject,
                'updated_at' => $db?->updated_at?->timestamp,
            ];
        }

        return $this->success($result);
    }

    public function get(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-zA-Z0-9._-]+$/'],
        ]);
        $name = $data['name'];
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $db = MailTemplate::where('name', $name)->first();

        return $this->success([
            'name' => $name,
            'label' => $meta['label'],
            'required_vars' => $meta['required_vars'],
            'optional_vars' => $meta['optional_vars'],
            'customized' => $db !== null,
            'subject' => $db?->subject ?? $this->getDefaultSubject($name),
            'content' => $db?->content ?? $this->getDefaultContent($name),
        ]);
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'name' => 'required|string',
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $meta = MailTemplate::getMeta($params['name']);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $subjectErrors = MailTemplate::validateSubject($params['name'], $params['subject']);
        $errors = array_merge($subjectErrors, MailTemplate::validateContent($params['name'], $params['content']));
        if (!empty($errors)) {
            return $this->fail([422, implode('; ', $errors)]);
        }

        MailTemplate::updateOrCreate(
            ['name' => $params['name']],
            ['subject' => $params['subject'], 'content' => $params['content']]
        );
        Cache::forget("mail_template:{$params['name']}");

        return $this->success(true);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-zA-Z0-9._-]+$/'],
        ]);
        $name = $data['name'];
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        MailTemplate::where('name', $name)->delete();
        Cache::forget("mail_template:{$name}");
        return $this->success(true);
    }

    public function test(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-zA-Z0-9._-]+$/'],
            'email' => 'nullable|email',
        ]);
        $name = $data['name'];
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $email = $request->input('email', $request->user()->email);
        $testVars = $this->getTestVars($name);

        try {
            $log = MailService::sendEmail([
                'email' => $email,
                'subject' => $this->getTestSubject($name),
                'template_name' => $name,
                'template_value' => $testVars,
            ]);

            if ($log['error']) {
                return $this->fail([500, '发送失败: ' . $log['error']]);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '发送失败: ' . $e->getMessage()]);
        }
    }

    public function preview(Request $request)
    {
        $params = $request->validate([
            'name' => 'required|string',
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
            'vars' => 'nullable|array',
        ]);

        $meta = MailTemplate::getMeta($params['name']);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $errors = array_merge(
            MailTemplate::validateSubject($params['name'], $params['subject']),
            MailTemplate::validateContent($params['name'], $params['content'])
        );

        $sampleVars = array_merge(
            $this->getTestVars($params['name']),
            is_array($params['vars'] ?? null) ? $params['vars'] : []
        );

        return $this->success([
            'valid' => empty($errors),
            'errors' => $errors,
            'subject' => \App\Support\MailTemplateParser::render($params['subject'], $sampleVars, false),
            'content' => \App\Support\MailTemplateParser::render($params['content'], $sampleVars, true, false),
        ]);
    }

    public function smartReminderPreview(Request $request)
    {
        $limit = max(1, min(100, (int) $request->input('limit', 20)));
        return $this->success(app(\App\Services\SmartReminderService::class)->preview($limit));
    }

    private function getTestSubject(string $name): string
    {
        $appName = admin_setting('app_name', 'XboardPlus');
        return match ($name) {
            'verify' => "{$appName} - 验证码测试",
            'notify' => "{$appName} - 通知测试",
            'remindExpire' => "{$appName} - 到期提醒测试",
            'remindTraffic' => "{$appName} - 流量提醒测试",
            'mailLogin' => "{$appName} - 登录链接测试",
            'smartExpire7d' => "{$appName} - 7天到期智能提醒测试",
            'smartExpire3d' => "{$appName} - 3天到期智能提醒测试",
            'smartExpire24h' => "{$appName} - 24小时到期智能提醒测试",
            'smartTraffic80' => "{$appName} - 80%流量智能提醒测试",
            'smartTraffic95' => "{$appName} - 95%流量智能提醒测试",
            'smartTrafficExhausted' => "{$appName} - 流量耗尽智能提醒测试",
            'smartExpired' => "{$appName} - 订阅过期智能提醒测试",
            default => "{$appName} - 邮件测试",
        };
    }

    private function getTestVars(string $name): array
    {
        $appName = admin_setting('app_name', 'XboardPlus');
        $appUrl = admin_setting('app_url', 'https://example.com');
        $smartDefaults = [
            'name' => $appName,
            'url' => $appUrl,
            'plan_name' => '标准月付套餐',
            'expired_at' => '2027-04-01 12:00',
            'remaining_days' => '3',
            'usage_percent' => '80%',
            'used_traffic' => '80 GB',
            'total_traffic' => '100 GB',
            'next_reset_at' => '2027-04-01 00:00',
            'renewal_url' => $appUrl . '/#/plan',
            'replacement_plan' => '升级版套餐',
            'support_url' => $appUrl . '/#/ticket',
        ];

        return match ($name) {
            'verify' => [
                'name' => $appName,
                'code' => '123456',
                'url' => $appUrl,
            ],
            'notify' => [
                'name' => $appName,
                'content' => '这是一封测试通知邮件。',
                'url' => $appUrl,
            ],
            'remindExpire', 'remindTraffic' => $smartDefaults,
            'mailLogin' => [
                'name' => $appName,
                'link' => $appUrl . '/login?token=test-token',
                'url' => $appUrl,
            ],
            default => $smartDefaults,
        };
    }

    private function getDefaultSubject(string $name): string
    {
        $appName = admin_setting('app_name', 'XboardPlus');
        return match ($name) {
            'verify' => "{$appName} - 邮箱验证码",
            'notify' => "{$appName} - 站点通知",
            'remindExpire' => "{$appName} - 服务即将到期",
            'remindTraffic' => "{$appName} - 流量使用提醒",
            'mailLogin' => "{$appName} - 邮件登录",
            'smartExpire7d' => "{$appName} - 您的订阅将在 7 天内到期",
            'smartExpire3d' => "{$appName} - 您的订阅将在 3 天内到期",
            'smartExpire24h' => "{$appName} - 您的订阅将在 24 小时内到期",
            'smartTraffic80' => "{$appName} - 流量使用已达 80%",
            'smartTraffic95' => "{$appName} - 流量使用已达 95%",
            'smartTrafficExhausted' => "{$appName} - 流量已耗尽提醒",
            'smartExpired' => "{$appName} - 您的订阅已过期",
            default => "{$appName}",
        };
    }

    private function getDefaultContent(string $name): string
    {
        if (str_starts_with($name, 'smart')) {
            return self::hardcodedDefault($name);
        }

        $theme = 'default';
        try {
            $viewPath = resource_path("views/mail/{$theme}/{$name}.blade.php");
            if (file_exists($viewPath)) {
                $blade = file_get_contents($viewPath);
                return self::bladeToPlaceholder($blade);
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return self::hardcodedDefault($name);
    }

    /**
     * Convert Blade syntax to {{placeholder}} syntax for editing.
     */
    private static function bladeToPlaceholder(string $blade): string
    {
        // {{$var}} → {{var}}
        $result = preg_replace('/\{\{\s*\$([a-zA-Z_]+)\s*\}\}/', '{{$1}}', $blade);
        // {!! nl2br($var) !!} → {{var}}
        $result = preg_replace('/\{!!\s*nl2br\(\$([a-zA-Z_]+)\)\s*!!\}/', '{{$1}}', $result);
        // {!! $var !!} → {{var}}
        $result = preg_replace('/\{!!\s*\$([a-zA-Z_]+)\s*!!\}/', '{{$1}}', $result);
        return $result;
    }

    private static function hardcodedDefault(string $name): string
    {
        $layout = fn($title, $body) => <<<HTML
<div style="background: #eee">
    <table width="600" border="0" align="center" cellpadding="0" cellspacing="0">
        <tbody>
        <tr>
            <td>
                <div style="background:#fff">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <thead>
                        <tr>
                            <td valign="middle" style="padding-left:30px;background-color:#415A94;color:#fff;padding:20px 40px;font-size: 21px;">{{name}}</td>
                        </tr>
                        </thead>
                        <tbody>
                        <tr style="padding:40px 40px 0 40px;display:table-cell">
                            <td style="font-size:24px;line-height:1.5;color:#000;margin-top:40px">{$title}</td>
                        </tr>
                        <tr>
                            <td style="font-size:14px;color:#333;padding:24px 40px 0 40px">
                                尊敬的用户您好！<br /><br />{$body}
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div>
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <tbody>
                        <tr>
                            <td style="padding:20px 40px;font-size:12px;color:#999;line-height:20px;background:#f7f7f7"><a href="{{url}}" style="font-size:14px;color:#929292">返回{{name}}</a></td>
                        </tr>
                        </tbody>
                    </table>
                </div>
            </td>
        </tr>
        </tbody>
    </table>
</div>
HTML;

        return match ($name) {
            'verify' => $layout('邮箱验证码', '您的验证码是：{{code}}，请在 5 分钟内进行验证。如果该验证码不为您本人申请，请无视。'),
            'notify' => $layout('网站通知', '{{content}}'),
            'remindExpire' => $layout('服务到期提醒', '您的订阅 {{plan_name}} 将于 {{expired_at}} 到期（距今不足24小时），请及时续费。下次流量重置：{{next_reset_at | 无}}。'),
            'remindTraffic' => $layout('流量使用提醒', '您的套餐 {{plan_name}} 已使用 {{usage_percent}}（{{used_traffic}} / {{total_traffic}}）。下次重置：{{next_reset_at | 无}}。'),
            'mailLogin' => $layout('登入到{{name}}', '您正在登入到{{name}}, 请在 5 分钟内点击下方链接进行登入。如果您未授权该登入请求，请无视。<a href="{{link}}">{{link}}</a>'),
            'smartExpire7d' => $layout('订阅将在 7 天内到期', '您的套餐 {{plan_name}} 将于 {{expired_at}} 到期（剩余 {{remaining_days}} 天）。下次重置：{{next_reset_at | 无}}。替代套餐：{{replacement_plan | 无}}。<br><a href="{{renewal_url}}">处理订阅</a>'),
            'smartExpire3d' => $layout('订阅将在 3 天内到期', '您的套餐 {{plan_name}} 将于 {{expired_at}} 到期（剩余 {{remaining_days}} 天）。替代套餐：{{replacement_plan | 无}}。<br><a href="{{renewal_url}}">立即续费或更换套餐</a>'),
            'smartExpire24h' => $layout('订阅将在 24 小时内到期', '您的套餐 {{plan_name}} 将于 {{expired_at}} 到期。下次重置：{{next_reset_at | 无}}。<br><a href="{{renewal_url}}">前往续费</a>'),
            'smartTraffic80' => $layout('流量使用已达 80%', '您的套餐 {{plan_name}} 已使用 {{usage_percent}}（{{used_traffic}} / {{total_traffic}}）。下次流量重置：{{next_reset_at | 无}}。<br><a href="{{renewal_url}}">查看订阅</a>'),
            'smartTraffic95' => $layout('流量使用已达 95%', '您的套餐 {{plan_name}} 已使用 {{usage_percent}}（{{used_traffic}} / {{total_traffic}}）。下次流量重置：{{next_reset_at | 无}}。<br><a href="{{renewal_url}}">重置或升级</a>'),
            'smartTrafficExhausted' => $layout('流量已耗尽提醒', '您的套餐 {{plan_name}} 周期流量已耗尽（{{used_traffic}} / {{total_traffic}}）。下次流量重置：{{next_reset_at | 无}}。<br><a href="{{renewal_url}}">购买重置包或升级</a>'),
            'smartExpired' => $layout('订阅已过期', '您的套餐 {{plan_name}} 已于 {{expired_at}} 过期。推荐套餐：{{replacement_plan | 无}}，客服：{{support_url | 无}}。<br><a href="{{renewal_url}}">恢复订阅</a>'),
            default => $layout('通知', '{{content}}'),
        };
    }
}
