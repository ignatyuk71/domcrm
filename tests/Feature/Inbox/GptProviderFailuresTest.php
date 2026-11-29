<?php

namespace Tests\Feature\Inbox;

use App\Models\AiChannelSetting;
use App\Models\User;
use App\Services\Ai\Channels\ProviderPolicy;
use App\Services\Ai\Gpt\{GptFailure, OpenAiClient};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GptProviderFailuresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AiChannelSetting::current()->update([
            'default_provider' => 'gpt',
            'gpt_enabled' => true,
            'gpt_api_key' => 'test-old-gpt-key',
            'gpt_model' => 'gpt-test',
        ]);
        Http::preventStrayRequests();
    }

    public function test_401_pauses_gpt_until_the_owner_saves_a_different_key(): void
    {
        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(['error' => ['message' => 'private upstream details']], 401),
            'https://api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-test']]]),
        ]);
        $client = app(OpenAiClient::class);
        $policy = app(ProviderPolicy::class);

        $initialFailure = $this->failure(fn () => $client->respond('test-old-gpt-key', 'gpt-test', [], '', [], false, 10));
        $blockedAt = AiChannelSetting::current()->gpt_auth_failed_at?->toIso8601String();
        $this->assertNotNull($blockedAt);
        $this->assertSame(401, $initialFailure->httpStatus);
        $this->assertFalse($initialFailure->retryable);
        $this->assertStringNotContainsString('private upstream details', $initialFailure->getMessage());
        $this->assertFalse($policy->enabled('gpt'));
        $this->assertTrue($policy->gptAuthenticationBlocked());
        $this->assertTrue($policy->enabled('claude'));

        $this->actingAs(User::factory()->create(['role' => 'owner']))
            ->getJson('/settings/ai/data')->assertOk()
            ->assertJsonPath('connection.gpt_auth_failed_at', $blockedAt)
            ->assertJsonPath('connection.agent', 'gpt');
        $settings = ['agent' => 'gpt', 'model' => 'claude-test', 'gpt_model' => 'gpt-test'];
        $this->postJson('/settings/ai/save', $settings + ['gpt_api_key' => 'test-old-gpt-key'])->assertOk();
        $this->assertSame($blockedAt, AiChannelSetting::current()->gpt_auth_failed_at?->toIso8601String());
        $this->assertSame(401, $this->failure(fn () => $client->respond('test-old-gpt-key', 'gpt-test', [], '', [], false, 10))->httpStatus);
        Http::assertSentCount(1);

        $this->postJson('/settings/ai/save', $settings + ['gpt_api_key' => 'test-new-gpt-key'])->assertOk();
        $this->assertNull(AiChannelSetting::current()->gpt_auth_failed_at);
        $this->assertTrue($policy->enabled('gpt'));
        $this->assertSame(['gpt-test'], $client->models('test-new-gpt-key'));
        Http::assertSentCount(2);
    }

    public function test_an_old_request_cannot_pause_a_replacement_key(): void
    {
        Http::fake(['https://api.openai.com/v1/models' => function () {
            AiChannelSetting::current()->update(['gpt_api_key' => 'test-new-gpt-key']);

            return Http::response([], 401);
        }]);

        $failure = $this->failure(fn () => app(OpenAiClient::class)->models('test-old-gpt-key'));

        $this->assertSame(401, $failure->httpStatus);
        $this->assertNull(AiChannelSetting::current()->gpt_auth_failed_at);
        $this->assertTrue(app(ProviderPolicy::class)->enabled('gpt'));
    }

    #[DataProvider('upstreamFailures')]
    public function test_response_failures_are_classified_for_the_scheduler(int $status, array $body, bool $retryable): void
    {
        Http::fake(['https://api.openai.com/v1/responses' => Http::response($body, $status, ['Retry-After' => '90'])]);
        $failure = $this->failure(fn () => app(OpenAiClient::class)->respond('test-old-gpt-key', 'gpt-test', [], '', [], false, 10));

        $this->assertSame($status, $failure->httpStatus);
        $this->assertSame($retryable, $failure->retryable);
        $this->assertSame($retryable ? 90 : null, $failure->retryAfterSeconds);
        $this->assertFalse(app(ProviderPolicy::class)->gptAuthenticationBlocked());
        Http::assertSentCount(1);
    }

    public static function upstreamFailures(): array
    {
        return [
            'request timeout' => [408, [], true],
            'service unavailable' => [503, [], true],
            'rate limit' => [429, ['error' => ['code' => 'rate_limit_exceeded']], true],
            'insufficient quota code' => [429, ['error' => ['code' => 'insufficient_quota']], false],
            'insufficient quota type' => [429, ['error' => ['type' => 'insufficient_quota']], false],
            'forbidden' => [403, [], false],
            'unprocessable input' => [422, [], false],
        ];
    }

    public function test_retry_after_can_be_an_http_date(): void
    {
        $this->freezeSecond();
        Http::fake(['https://api.openai.com/v1/models' => Http::response([], 503, [
            'Retry-After' => now()->addSeconds(75)->utc()->format(DATE_RFC7231),
        ])]);

        $failure = $this->failure(fn () => app(OpenAiClient::class)->models('test-old-gpt-key'));

        $this->assertSame(75, $failure->retryAfterSeconds);
    }

    public function test_connection_failure_can_be_retried_without_exposing_transport_details(): void
    {
        Http::fake(['https://api.openai.com/v1/responses' => Http::failedConnection('private transport details')]);

        $failure = $this->failure(fn () => app(OpenAiClient::class)->respond('test-old-gpt-key', 'gpt-test', [], '', [], false, 10));

        $this->assertTrue($failure->retryable);
        $this->assertNull($failure->httpStatus);
        $this->assertNull($failure->retryAfterSeconds);
        $this->assertStringNotContainsString('private transport details', $failure->getMessage());
    }

    private function failure(callable $action): GptFailure
    {
        try {
            $action();
        } catch (GptFailure $failure) {
            return $failure;
        }

        $this->fail('Запит мав завершитися передбаченою помилкою GPT.');
    }
}
