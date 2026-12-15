<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TelegramService;
use Illuminate\Http\Request;

class TelegramController extends Controller
{
    public function getBotInfo()
    {
        $telegramService = new TelegramService();
        $response = $telegramService->getMe();
        $data = [
            'username' => $response->result->username
        ];
        return $this->success($data);
    }

    public function unbind(Request $request)
    {
        $user = User::whereKey($request->user()->id)->first();
        if (!$user) {
            return $this->fail([404, __('User does not exist')]);
        }
        $user->telegram_id = null;
        if (!$user->save()) {
            return $this->fail([400, __('Unbind failed')]);
        }
        return $this->success(true);
    }
}
