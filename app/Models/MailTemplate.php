<?php

namespace App\Models;

use App\Support\MailTemplateParser;
use Illuminate\Database\Eloquent\Model;

class MailTemplate extends Model
{
    protected $table = 'v2_mail_templates';

    protected $fillable = ['name', 'subject', 'content'];

    public const SMART_REMINDER_VARS = [
        'name',
        'url',
        'plan_name',
        'expired_at',
        'remaining_days',
        'usage_percent',
        'used_traffic',
        'total_traffic',
        'next_reset_at',
        'renewal_url',
        'replacement_plan',
        'support_url',
    ];

    /**
     * Template definitions: required/optional vars and default labels.
     */
    public const TEMPLATES = [
        'verify' => [
            'label' => '邮箱验证码',
            'required_vars' => ['code'],
            'optional_vars' => ['name', 'url'],
        ],
        'notify' => [
            'label' => '站点通知',
            'required_vars' => ['content'],
            'optional_vars' => ['name', 'url'],
        ],
        'remindExpire' => [
            'label' => '到期提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url', 'plan_name', 'expired_at', 'renewal_url', 'replacement_plan', 'support_url', 'next_reset_at'],
        ],
        'remindTraffic' => [
            'label' => '流量提醒',
            'required_vars' => [],
            'optional_vars' => ['name', 'url', 'plan_name', 'usage_percent', 'used_traffic', 'total_traffic', 'next_reset_at', 'renewal_url', 'replacement_plan', 'support_url'],
        ],
        'mailLogin' => [
            'label' => '邮件登录',
            'required_vars' => ['link'],
            'optional_vars' => ['name', 'url'],
        ],
        'smartExpire7d' => [
            'label' => '智能提醒 · 到期前 7 天',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartExpire3d' => [
            'label' => '智能提醒 · 到期前 3 天',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartExpire24h' => [
            'label' => '智能提醒 · 到期前 24 小时',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartTraffic80' => [
            'label' => '智能提醒 · 流量使用 80%',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartTraffic95' => [
            'label' => '智能提醒 · 流量使用 95%',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartTrafficExhausted' => [
            'label' => '智能提醒 · 流量已耗尽',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
        'smartExpired' => [
            'label' => '智能提醒 · 订阅已过期',
            'required_vars' => [],
            'optional_vars' => self::SMART_REMINDER_VARS,
        ],
    ];

    public static function getMeta(string $name): ?array
    {
        return self::TEMPLATES[$name] ?? null;
    }

    public static function getNames(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /**
     * Validate that placeholders in template content are valid and include all required variables.
     */
    public static function validateContent(string $name, string $content): array
    {
        $meta = self::getMeta($name);
        if (!$meta) {
            return ["Unknown template: {$name}"];
        }

        $allowed = array_values(array_unique(array_merge($meta['required_vars'], $meta['optional_vars'])));
        return MailTemplateParser::validate($content, $meta['required_vars'], $allowed, true);
    }

    /**
     * Validate subject placeholders without requiring body-only required variables.
     */
    public static function validateSubject(string $name, string $subject): array
    {
        $meta = self::getMeta($name);
        if (!$meta) {
            return ["Unknown template: {$name}"];
        }

        $allowed = array_values(array_unique(array_merge($meta['required_vars'], $meta['optional_vars'])));
        return MailTemplateParser::validate($subject, [], $allowed, false);
    }
}
