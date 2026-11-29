<?php

namespace App\Services\Ai\Channels;

use App\Models\AiChannelSetting;

class ProviderPolicy
{
    public function selected(): string
    {
        return AiChannelSetting::current()->default_provider;
    }

    public function enabled(string $provider): bool
    {
        $settings = AiChannelSetting::current();
        return match ($provider) {
            'claude' => $settings->claude_enabled,
            'gpt' => $settings->gpt_enabled && $settings->gpt_auth_failed_at === null,
            default => false,
        };
    }

    public function gptAuthenticationBlocked(): bool
    {
        return AiChannelSetting::current()->gpt_auth_failed_at !== null;
    }

    public function assertEnabled(string $provider): void
    {
        if (! $this->enabled($provider)) {
            if ($provider === 'gpt' && $this->gptAuthenticationBlocked()) {
                throw new ProviderUnavailable(AiChannelSetting::GPT_AUTH_FAILURE_MESSAGE, 401);
            }
            throw new ProviderUnavailable(($provider === 'claude' ? 'Claude' : 'GPT').' API вимкнено в налаштуваннях AI-агента.');
        }
        app(DispatchContext::class)->assertCurrent($provider);
    }
}
