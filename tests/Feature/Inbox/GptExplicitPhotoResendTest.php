<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiChannelSetting, AiPhoto, AiPhotoGroup, AiSetting, GptInboxReply, InboxContact, InboxConversation, InboxMessage, MetaConnection, Product};
use App\Services\Ai\Channels\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{File, Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class GptExplicitPhotoResendTest extends TestCase
{
    use RefreshDatabase;

    private ?string $photoFile = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.openai.catalog_search' => true]);
        AiChannelSetting::current()->update(['default_provider' => 'gpt', 'gpt_enabled' => true, 'claude_enabled' => false,
            'gpt_api_key' => 'sk-test-photo-resend', 'gpt_model' => 'gpt-test']);
    }

    protected function tearDown(): void
    {
        if ($this->photoFile !== null) File::delete($this->photoFile);
        parent::tearDown();
    }

    public function test_explicit_resend_of_a_quoted_photo_uses_delivery_cursor_without_openai_or_duplicate_delivery(): void
    {
        [$conversation, $photo, $quoted] = $this->conversationWithPhoto();
        $message = $this->customerReply($conversation, $quoted, 'Скиньте це саме фото ще раз');
        Http::fake(['graph.facebook.com/*' => Http::response(['message_id' => 'resent-photo'])]);
        $this->travel(6)->seconds();
        $dispatcher = app(Dispatcher::class);

        $first = $dispatcher->respond($conversation, $message->id);
        $duplicate = $dispatcher->respond($conversation->fresh(), $message->id);

        $this->assertSame('replied', $first->status, (string) $first->error);
        $this->assertSame($first->id, $duplicate->id);
        $this->assertSame(0, $first->tokens_in);
        $reply = GptInboxReply::where('inbox_message_id', $message->id)->sole();
        $this->assertSame('sent', $reply->status);
        $this->assertSame(1, $reply->next_index);
        $this->assertSame('', $reply->payload['text']);
        $this->assertSame([$photo->id], array_column($reply->payload['photos'], 'id'));
        $this->assertSentPhoto($photo);
        $this->assertSame($photo->id, $conversation->messages()->where('external_message_id', 'resent-photo')->sole()->attachments[0]['ai_photo_id']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.openai.com'));
    }

    public function test_meta_failure_during_resend_retries_the_saved_photo_without_openai(): void
    {
        [$conversation, $photo, $quoted] = $this->conversationWithPhoto();
        $message = $this->customerReply($conversation, $quoted, 'Скиньте це саме фото ще раз');
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Тимчасовий збій доставки']], 500)
            ->push(['message_id' => 'resent-after-retry'])]);
        $this->travel(6)->seconds();
        $dispatcher = app(Dispatcher::class);

        $this->assertSame('error', $dispatcher->respond($conversation, $message->id)->status);
        $reply = GptInboxReply::where('inbox_message_id', $message->id)->sole();
        $this->assertSame('prepared', $reply->status);
        $this->assertSame(0, $reply->next_index);
        $this->assertSame([$photo->id], array_column($reply->payload['photos'], 'id'));
        $this->assertSame(1, $conversation->messages()->where('direction', 'out')->count());

        $this->travel(61)->seconds();
        $run = $dispatcher->respond($conversation->fresh(), $message->id);

        $this->assertSame('replied', $run->status, (string) $run->error);
        $this->assertSame($run->id, $dispatcher->respond($conversation->fresh(), $message->id)->id);
        $this->assertSame('sent', $reply->fresh()->status);
        $this->assertSame(1, $reply->fresh()->next_index);
        $this->assertSame(2, $conversation->messages()->where('direction', 'out')->count());
        $this->assertSentPhoto($photo);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'api.openai.com'));
    }

    public function test_price_question_about_a_quoted_photo_uses_openai_and_does_not_send_a_recent_duplicate(): void
    {
        [$conversation, $photo, $quoted] = $this->conversationWithPhoto();
        $message = $this->customerReply($conversation, $quoted, 'Яка ціна цих капців?');
        Http::fake([
            'api.openai.com/*' => Http::sequence()
                ->push(['status' => 'completed', 'output' => [[
                    'type' => 'function_call', 'name' => 'send_photos', 'call_id' => 'ordinary-photo',
                    'arguments' => json_encode(['photo_ids' => [$photo->id]], JSON_THROW_ON_ERROR),
                ]]])
                ->push(['status' => 'completed', 'output' => [[
                    'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Ціна 399 грн.']],
                ]]]),
            'graph.facebook.com/*' => Http::response(['message_id' => 'price-reply']),
        ]);
        $this->travel(6)->seconds();

        $run = app(Dispatcher::class)->respond($conversation, $message->id);

        $this->assertSame('replied', $run->status, (string) $run->error);
        $reply = GptInboxReply::where('inbox_message_id', $message->id)->sole();
        $this->assertSame([], $reply->payload['photos']);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.openai.com')
            && collect($request['input'])->contains(fn (array $item) => ($item['type'] ?? null) === 'function_call_output'
                && str_contains($item['output'], 'щойно надсилалося')));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com')
            && ($request['message']['text'] ?? null) === 'Ціна 399 грн.');
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com')
            && isset($request['message']['attachment']));
        Http::assertSentCount(3);
    }

    public function test_a_price_question_and_an_explicit_resend_in_the_same_batch_deliver_one_photo_and_one_text(): void
    {
        [$conversation, $photo, $quoted] = $this->conversationWithPhoto();
        $priceQuestion = 'Яка ціна цих капців?';
        $resendRequest = 'Скиньте це саме фото ще раз';
        $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact', 'text' => $priceQuestion, 'sent_at' => now()]);
        $message = $this->customerReply($conversation, $quoted, $resendRequest);
        Http::fake([
            'api.openai.com/*' => function (Request $request) use ($priceQuestion, $resendRequest) {
                $texts = collect($request['input'])->where('role', 'user')
                    ->flatMap(fn (array $item) => is_array($item['content']) ? $item['content'] : [])->pluck('text');
                $this->assertContains($priceQuestion, $texts);
                $this->assertTrue($texts->contains(fn (?string $text) => str_ends_with((string) $text, $resendRequest)));

                return Http::response(['status' => 'completed', 'output' => [[
                    'type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Ціна 399 грн.']],
                ]]]);
            },
            'graph.facebook.com/*' => Http::sequence()->push(['message_id' => 'batch-resent-photo'])->push(['message_id' => 'batch-price']),
        ]);
        $this->travel(6)->seconds();
        $dispatcher = app(Dispatcher::class);

        $run = $dispatcher->respond($conversation, $message->id);

        $this->assertSame('replied', $run->status, (string) $run->error);
        $this->assertSame($run->id, $dispatcher->respond($conversation->fresh(), $message->id)->id);
        $reply = GptInboxReply::where('inbox_message_id', $message->id)->sole();
        $this->assertSame(2, $reply->next_index);
        $this->assertSame([$photo->id], array_column($reply->payload['photos'], 'id'));
        $this->assertSame('Ціна 399 грн.', $reply->payload['text']);
        $this->assertSentPhoto($photo);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com')
            && ($request['message']['text'] ?? null) === 'Ціна 399 грн.');
        Http::assertSentCount(3);
    }

    private function conversationWithPhoto(): array
    {
        $connection = MetaConnection::create(['page_id' => 'RESEND-FIXTURE-PAGE', 'page_name' => 'Тестовий магазин',
            'page_access_token' => 'test-token', 'status' => 'active']);
        AiSetting::forConnection($connection->id)->update(['enabled' => true, 'system_prompt' => 'Короткі відповіді.']);
        $contact = InboxContact::create(['meta_connection_id' => $connection->id, 'channel' => 'facebook', 'external_id' => 'RESEND-FIXTURE-USER']);
        $conversation = InboxConversation::create(['meta_connection_id' => $connection->id, 'inbox_contact_id' => $contact->id,
            'channel' => 'facebook', 'ai_enabled' => true]);

        $product = Product::create(['title' => 'Тестові капці', 'currency' => 'UAH', 'sale_price' => '399.00',
            'stock_qty' => 3, 'is_active' => true]);
        $group = AiPhotoGroup::create(['name' => 'Тестова лінійка']);
        $group->products()->attach($product);
        File::ensureDirectoryExists(public_path('ai-gallery'));
        $photoPath = 'ai-gallery/'.Str::uuid().'.jpg';
        $this->photoFile = public_path($photoPath);
        File::put($this->photoFile, UploadedFile::fake()->image('resend.jpg', 8, 8)->get());
        $photo = $group->photos()->create(['path' => $photoPath]);
        $photo->products()->attach($product);
        $quoted = $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai', 'external_message_id' => 'original-photo',
            'attachments' => [['type' => 'image', 'url' => $photo->url(), 'ai_photo_id' => $photo->id]], 'sent_at' => now()]);

        return [$conversation, $photo, $quoted];
    }

    private function customerReply(InboxConversation $conversation, InboxMessage $quoted, string $text): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact', 'text' => $text, 'sent_at' => now(),
            'context' => ['type' => 'reply', 'mid' => $quoted->external_message_id]]);
    }

    private function assertSentPhoto(AiPhoto $photo): void
    {
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com')
            && ($request['message']['attachment']['type'] ?? null) === 'image'
            && ($request['message']['attachment']['payload']['url'] ?? null) === $photo->url());
    }
}
