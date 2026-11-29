<?php

namespace Tests\Feature\Inbox;

use App\Models\AiChannelSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GptAuthNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_owner_can_read_gpt_authentication_status(): void
    {
        $route = route('settings.ai.gptAuthStatus');
        $settings = AiChannelSetting::current();
        $key = 'sk-test-should-remain-private';
        $settings->update(['gpt_api_key' => $key]);
        AiChannelSetting::recordGptAuthFailure($key);
        $blockedAt = $settings->refresh()->gpt_auth_failed_at;
        $this->assertNotNull($blockedAt);

        $this->getJson($route)->assertUnauthorized();
        foreach ([User::ROLE_OPERATOR, User::ROLE_PACKER] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson($route)->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['role' => User::ROLE_OWNER]))
            ->getJson($route)
            ->assertExactJson(['blocked_at' => $blockedAt->toIso8601String()])
            ->assertHeader('Cache-Control', 'no-store, private');

        $settings->update(['gpt_api_key' => 'sk-test-replacement']);

        $this->getJson($route)->assertExactJson(['blocked_at' => null]);
    }
}
