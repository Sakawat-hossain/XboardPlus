<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    protected PendingRequest $http;
    protected string $apiUrl;

    public function __construct(?string $token = null)
    {
        $botToken = (is_string($token) && trim($token) !== '')
            ? trim($token)
            : (string) admin_setting('telegram_bot_token', '');
        $this->apiUrl = "https://api.telegram.org/bot{$botToken}/";

        $this->http = Http::timeout(30)
            ->retry(3, 1000)
            ->withHeaders([
                'Accept' => 'application/json',
            ]);
    }

    public static function escapeMarkdownPreservingCodeSpans(string $text): string
    {
        $parts = preg_split('/(`[^`]*`)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return preg_replace('/(?<!\\\\)_/', '\_', $text) ?? $text;
        }
        foreach ($parts as $idx => $part) {
            if ($idx % 2 === 0) {
                $parts[$idx] = preg_replace('/(?<!\\\\)_/', '\_', $part) ?? $part;
            }
        }
        return implode('', $parts);
    }

    public function sendMessage(int $chatId, string $text, string $parseMode = ''): void
    {
        $text = strtolower($parseMode) === 'markdown'
            ? self::escapeMarkdownPreservingCodeSpans($text)
            : $text;

        $this->request('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode ?: null,
        ]);
    }

    public function approveChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('approveChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function declineChatJoinRequest(int $chatId, int $userId): void
    {
        $this->request('declineChatJoinRequest', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function getMe(): object
    {
        return $this->request('getMe');
    }

    public function setWebhook(string $url): object
    {
        $result = $this->request('setWebhook', ['url' => $url]);
        return $result;
    }

    /**
     * 注册 Bot 命令列表
     */
    public function registerBotCommands(): void
    {
        try {
            $commands = HookManager::filter('telegram.bot.commands', []);

            if (empty($commands)) {
                Log::warning('没有找到任何 Telegram Bot 命令');
                return;
            }

            $commands = array_values(array_map(function ($cmd) {
                if (is_array($cmd) && isset($cmd['command']) && is_string($cmd['command'])) {
                    $cmd['command'] = ltrim($cmd['command'], '/');
                }
                return $cmd;
            }, $commands));

            $this->request('setMyCommands', [
                'commands' => json_encode($commands),
                'scope' => json_encode(['type' => 'default'])
            ]);

            Log::info('Telegram Bot 命令注册成功', [
                'commands_count' => count($commands),
                'commands' => $commands
            ]);

        } catch (\Throwable $e) {
            Log::error('Telegram Bot 命令注册失败', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * 获取当前注册的命令列表
     */
    public function getMyCommands(): object
    {
        return $this->request('getMyCommands');
    }

    /**
     * 删除所有命令
     */
    public function deleteMyCommands(): object
    {
        return $this->request('deleteMyCommands');
    }

    public function sendMessageWithAdmin(string $message, bool $isStaff = false): void
    {
        $query = User::whereNotNull('telegram_id')
            ->where(function ($q) {
                $q->where('banned', 0)->orWhereNull('banned');
            });
        $query->where(
            fn($q) => $q->where('is_admin', 1)
                ->when($isStaff, fn($q) => $q->orWhere('is_staff', 1))
        );
        $users = $query->get();
        foreach ($users as $user) {
            SendTelegramJob::dispatch($user->telegram_id, $message);
        }
    }

    /**
     * Send an infrastructure/ops alert directly via HTTP with a short timeout
     * (no queue dependency, no retry storm).
     */
    public function sendDirectMessage(int|string $chatId, string $text, int $timeoutSeconds = 4, string $parseMode = ''): void
    {
        $botToken = trim((string) admin_setting('telegram_bot_token', ''));
        if ($botToken === '') {
            return;
        }
        $payload = [
            'chat_id' => $chatId,
            'text' => strtolower($parseMode) === 'markdown'
                ? self::escapeMarkdownPreservingCodeSpans($text)
                : $text,
        ];
        if ($parseMode !== '') {
            $payload['parse_mode'] = $parseMode;
        }
        try {
            Http::timeout(max(1, min(10, $timeoutSeconds)))
                ->withHeaders(['Accept' => 'application/json'])
                ->get("https://api.telegram.org/bot{$botToken}/sendMessage", $payload);
        } catch (\Throwable $e) {
            Log::warning('Direct Telegram alert failed', [
                'chat_id' => $chatId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function sendDirectAdminAlert(string $message, int $timeoutSeconds = 4, bool $isStaff = false): void
    {
        $query = User::whereNotNull('telegram_id')
            ->where(function ($q) {
                $q->where('banned', 0)->orWhereNull('banned');
            })
            ->where(
                fn($q) => $q->where('is_admin', 1)
                    ->when($isStaff, fn($q) => $q->orWhere('is_staff', 1))
            );
        foreach ($query->get() as $user) {
            $this->sendDirectMessage($user->telegram_id, $message, $timeoutSeconds);
        }
    }

    protected function request(string $method, array $params = []): object
    {
        try {
            $response = $this->http->get($this->apiUrl . $method, $params);

            if (!$response->successful()) {
                throw new ApiException("HTTP 请求失败: {$response->status()}");
            }

            $data = $response->object();

            if (!isset($data->ok)) {
                throw new ApiException('无效的 Telegram API 响应');
            }

            if (!$data->ok) {
                $description = $data->description ?? '未知错误';
                throw new ApiException("Telegram API 错误: {$description}");
            }

            return $data;

        } catch (\Throwable $e) {
            Log::error('Telegram API 请求失败', [
                'method' => $method,
                'params' => $params,
                'error' => $e->getMessage(),
            ]);

            throw new ApiException("Telegram 服务错误: {$e->getMessage()}");
        }
    }
}
