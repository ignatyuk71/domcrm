<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class AiChannelSetting extends Model
{
    public const GPT_AUTH_FAILURE_MESSAGE = 'OpenAI відхилив ключ GPT (401). Автовідповіді призупинено. Замініть ключ у налаштуваннях AI-агента.';

    protected $guarded = ['id'];

    protected $hidden = ['gpt_api_key'];

    protected $casts = [
        'claude_enabled' => 'boolean',
        'gpt_enabled' => 'boolean',
        'gpt_api_key' => 'encrypted',
        'gpt_auth_failed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $settings): void {
            // Повторне збереження відхиленого ключа не відновлює автовідповіді.
            if ($settings->isDirty('gpt_api_key') && $settings->getOriginal('gpt_api_key') !== $settings->gpt_api_key) {
                $settings->gpt_auth_failed_at = null;
            }
        });
    }

    public static function current(): self
    {
        return static::firstOrCreate(['id' => 1], ['claude_enabled' => true, 'gpt_enabled' => false, 'default_provider' => 'claude']);
    }

    public static function recordGptAuthFailure(#[\SensitiveParameter] string $rejectedKey): bool
    {
        return DB::transaction(function () use ($rejectedKey): bool {
            $settings = static::query()->lockForUpdate()->find(1);
            // Відповідь на запит зі старим ключем не повинна блокувати новий.
            if (! $settings || ! hash_equals((string) $settings->gpt_api_key, $rejectedKey)) {
                return false;
            }
            if ($settings->gpt_auth_failed_at === null) {
                $settings->gpt_auth_failed_at = now();
                $settings->save();
            }

            return true;
        });
    }

    public function present(): array
    {
        $enabled = $this->default_provider === 'gpt' ? $this->gpt_enabled : $this->claude_enabled;

        return ['agent' => $enabled ? $this->default_provider : 'off', 'gpt_model' => $this->gpt_model ?? '',
            'has_gpt_key' => (bool) $this->gpt_api_key, 'gpt_key_hint' => $this->gpt_api_key ? '••••'.substr($this->gpt_api_key, -4) : null,
            'gpt_auth_failed_at' => $this->gpt_auth_failed_at?->toIso8601String()];
    }
}
