<?php

namespace App\Services\Ai\Gpt;

use App\Models\AiChannelSetting;
use App\Services\Ai\Channels\{ConversationSuperseded, ProviderPolicy, ProviderUnavailable};
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class OpenAiClient
{
    private function request(#[\SensitiveParameter] string $key, int $timeout): PendingRequest
    {
        try {
            app(ProviderPolicy::class)->assertEnabled('gpt');
        } catch (ConversationSuperseded $e) {
            throw $e;
        } catch (ProviderUnavailable $e) {
            throw new GptFailure($e->getMessage(), $e->getCode() ?: null, previous: $e);
        }
        // Ключ передаємо лише на фіксований домен OpenAI, без переходів за редиректами.
        return Http::baseUrl('https://api.openai.com/v1')->withToken($key)->acceptJson()
            ->connectTimeout(10)->timeout($timeout)->withOptions(['allow_redirects' => false]);
    }

    public function models(#[\SensitiveParameter] string $key): array
    {
        try {
            $response = $this->request($key, 15)->get('/models');
        } catch (ConnectionException) {
            throw new GptFailure('Не вдалося з’єднатися з OpenAI. Перевірте з’єднання та повторіть перевірку.', retryable: true);
        }
        $this->ensureSuccessful($response, $key);

        return collect($response->json('data', []))->pluck('id')
            ->filter(fn ($id) => is_string($id) && str_starts_with($id, 'gpt-')
                && ! preg_match('/audio|realtime|transcri|tts|image|codex|search/i', $id))
            ->unique()->sort()->values()->all();
    }

    public function respond(#[\SensitiveParameter] string $key, string $model, array $input, string $instructions, array $tools, bool $allowTools, int $timeout, int $maxTokens = 4096): array
    {
        try {
            $response = $this->request($key, $timeout)->post('/responses', [
                'model' => $model,
                ...(str_starts_with($model, 'gpt-6') ? ['reasoning' => ['effort' => 'low']] : []),
                'store' => false,
                'include' => ['reasoning.encrypted_content'],
                'max_output_tokens' => $maxTokens,
                'instructions' => $instructions,
                'input' => $input,
                'tools' => $tools,
                'tool_choice' => $allowTools ? 'auto' : 'none',
                'parallel_tool_calls' => false,
            ]);
        } catch (ConnectionException) {
            throw new GptFailure('OpenAI не відповів вчасно. Повідомлення та фото збережені — можна повторити відповідь.', retryable: true);
        }
        $this->ensureSuccessful($response, $key);

        if ($response->json('status') !== 'completed') {
            throw new GptFailure('OpenAI не завершив відповідь. Спробуйте коротший запит або іншу модель та повторіть.');
        }

        // Зберігаємо також службові елементи відповіді для коректного продовження діалогу.
        $output = $response->json('output', []);
        if (! is_array($output)) {
            throw new GptFailure('OpenAI повернув некоректну відповідь. Повторіть запит.');
        }
        $calls = collect($output)->where('type', 'function_call')->values()->all();
        if (count($calls) > 4) {
            throw new GptFailure('Модель запитала забагато дій одночасно. Уточніть запит.');
        }
        foreach ($calls as $call) {
            if (! is_string($call['call_id'] ?? null) || ! is_string($call['name'] ?? null) || ! is_string($call['arguments'] ?? null)) {
                throw new GptFailure('OpenAI повернув некоректний виклик інструмента. Повторіть запит.');
            }
        }
        $text = collect($output)->where('type', 'message')->where('role', 'assistant')
            ->flatMap(fn ($item) => $item['content'] ?? [])
            ->map(fn ($part) => match ($part['type'] ?? '') {
                'output_text' => $part['text'] ?? '',
                'refusal' => $part['refusal'] ?? '',
                default => '',
            })->filter()->implode("\n");

        return ['text' => trim($text), 'output' => $output, 'calls' => $calls, 'tokens_in' => (int) $response->json('usage.input_tokens', 0), 'tokens_out' => (int) $response->json('usage.output_tokens', 0)];
    }

    private function ensureSuccessful(Response $response, #[\SensitiveParameter] string $key): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        if ($status === 401) {
            $blocked = AiChannelSetting::recordGptAuthFailure($key);
            throw new GptFailure($blocked
                ? AiChannelSetting::GPT_AUTH_FAILURE_MESSAGE
                : 'OpenAI відхилив ключ цього запиту (401). Налаштування підключення вже оновлено.', 401);
        }

        $insufficientQuota = $status === 429 && in_array('insufficient_quota', [
            $response->json('error.code'), $response->json('error.type'),
        ], true);
        $retryable = $status === 408 || ($status === 429 && ! $insufficientQuota) || $response->serverError();

        // У повідомленні використовуємо лише відомі причини без тіла відповіді OpenAI.
        throw new GptFailure(match ($status) {
            403 => 'Ключ OpenAI не має доступу до цієї дії або моделі.',
            404 => 'Вибрана модель недоступна. Перевірте її назву та доступ для вашого ключа.',
            429 => $insufficientQuota
                ? 'Вичерпано квоту OpenAI. Перевірте баланс API та налаштування проєкту.'
                : 'Досягнуто ліміту запитів OpenAI. Спробуйте пізніше.',
            400, 422 => 'OpenAI не прийняв запит. Перевірте підтримку тексту й зображень вибраною моделлю.',
            default => 'Помилка запиту до OpenAI (HTTP '.$status.').',
        }, $status, $retryable, $retryable ? $this->retryAfterSeconds($response) : null);
    }

    private function retryAfterSeconds(Response $response): ?int
    {
        $value = trim($response->header('Retry-After'));
        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new \DateTimeZone('UTC'));

        return $date ? max(0, $date->getTimestamp() - now()->timestamp) : null;
    }
}
