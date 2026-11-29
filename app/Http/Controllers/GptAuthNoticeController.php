<?php

namespace App\Http\Controllers;

use App\Models\AiChannelSetting;
use Illuminate\Http\JsonResponse;

class GptAuthNoticeController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $settings = AiChannelSetting::query()->find(1, ['gpt_auth_failed_at']);

        return response()->json(['blocked_at' => $settings?->gpt_auth_failed_at?->toIso8601String()])
            ->header('Cache-Control', 'no-store, private');
    }
}
