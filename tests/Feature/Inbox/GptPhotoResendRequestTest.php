<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiPhoto, AiPhotoGroup, InboxContact, InboxConversation, InboxMessage, MetaConnection, Product};
use App\Services\Ai\Gpt\PhotoResendRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GptPhotoResendRequestTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_clear_requests_repeat_the_only_recent_gallery_photo(): void
    {
        $conversation = $this->conversation();
        $photo = $this->galleryPhoto();
        $this->sent($conversation, $photo);
        $service = app(PhotoResendRequest::class);

        foreach ([
            'Ще раз покажіть це фото, будь ласка 🙏',
            'Скиньте ще раз',
            'Добре, скиньте його ще раз',
            'Можете повторно надіслати це фото?',
            'Пожалуйста, пришлите ещё раз это фото.',
        ] as $text) {
            $message = $this->incoming($conversation, $text);
            $this->assertSame([$photo->id], array_column($service->photos($conversation, $message), 'id'), $text);
        }
    }

    public function test_mixed_negative_and_new_photo_requests_stay_in_the_normal_dialogue(): void
    {
        $conversation = $this->conversation();
        $photo = $this->galleryPhoto();
        $this->sent($conversation, $photo);
        $service = app(PhotoResendRequest::class);

        foreach ([
            'Скиньте фото ще раз і скажіть ціну.',
            'Покажіть ще раз 40/41, він є?',
            'Не показуйте це фото ще раз.',
            'Скиньте інше фото ще раз.',
            'Скиньте нове фото ще раз.',
            'Скинути фото не треба, дякую.',
            'Можна ще раз?',
            'Покажіть це фото.',
        ] as $text) {
            $this->assertSame([], $service->photos($conversation, $this->incoming($conversation, $text)), $text);
        }

        $message = $this->incoming($conversation, 'Скиньте фото ще раз');
        $message->update(['attachments' => [['type' => 'image', 'url' => 'https://example.test/customer.jpg']]]);
        $this->assertSame([], $service->photos($conversation, $message));
    }

    public function test_an_explicit_reply_selects_one_older_photo_and_honors_reset_and_scope(): void
    {
        $conversation = $this->conversation();
        $originalPhoto = $this->galleryPhoto();
        $original = $this->sent($conversation, $originalPhoto, includeId: false);
        $this->sent($conversation, $this->galleryPhoto());
        $service = app(PhotoResendRequest::class);

        $reply = $this->incoming($conversation, 'Можна ще раз?', $original);
        $this->assertSame([$originalPhoto->id], array_column($service->photos($conversation, $reply), 'id'));
        $conversation->update(['ai_context_after_id' => $original->id]);
        $this->assertSame([], $service->photos($conversation, $reply));

        $other = $this->conversation();
        $otherPhoto = $this->sent($other, $originalPhoto);
        $reply = $this->incoming($conversation, 'Скиньте фото ще раз', $otherPhoto);
        $this->assertSame([], $service->photos($conversation, $reply));
    }

    public function test_several_recent_images_require_a_unique_target_kind_or_quote(): void
    {
        $conversation = $this->conversation();
        $ordinary = $this->galleryPhoto();
        $guide = $this->galleryPhoto(AiPhoto::PURPOSE_SIZE_GUIDE);
        $this->sent($conversation, $ordinary);
        $this->sent($conversation, $guide);
        $ambiguous = $this->incoming($conversation, 'Скиньте фото ще раз');
        $service = app(PhotoResendRequest::class);
        $this->assertSame([], $service->photos($conversation, $ambiguous));

        $request = $this->incoming($conversation, 'Повторно покажіть фото замірів');
        $this->assertSame([$guide->id], array_column($service->photos($conversation, $request), 'id'));
    }

    public function test_generic_request_does_not_skip_a_nearer_text_answer(): void
    {
        $conversation = $this->conversation();
        $this->sent($conversation, $this->galleryPhoto());
        $this->incoming($conversation, 'Куди оплачувати?');
        $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai', 'text' => 'Реквізити']);
        $request = $this->incoming($conversation, 'Скиньте ще раз');

        $this->assertSame([], app(PhotoResendRequest::class)->photos($conversation, $request));
    }

    public function test_gallery_entry_must_remain_valid_and_recent_unless_quoted(): void
    {
        $conversation = $this->conversation();
        $photo = $this->galleryPhoto();
        $sent = $this->sent($conversation, $photo);
        $sent->update(['sent_at' => now()->subDays(8)]);
        $service = app(PhotoResendRequest::class);

        $this->assertSame([], $service->photos($conversation, $this->incoming($conversation, 'Покажіть це фото ще раз')));
        $request = $this->incoming($conversation, 'Покажіть це фото ще раз', $sent);
        $this->assertSame([$photo->id], array_column($service->photos($conversation, $request), 'id'));

        $photo->products()->update(['is_active' => false]);
        $this->assertSame([], $service->photos($conversation, $request));
    }

    private function conversation(): InboxConversation
    {
        $connection = MetaConnection::create(['page_id' => (string) Str::uuid(), 'page_name' => 'Тестова сторінка',
            'page_access_token' => 'test-token', 'status' => 'active']);
        $contact = InboxContact::create(['meta_connection_id' => $connection->id, 'channel' => 'facebook',
            'external_id' => (string) Str::uuid()]);

        return InboxConversation::create(['meta_connection_id' => $connection->id,
            'inbox_contact_id' => $contact->id, 'channel' => 'facebook']);
    }

    private function galleryPhoto(string $purpose = AiPhoto::PURPOSE_PRODUCT): AiPhoto
    {
        $product = Product::create(['title' => 'Тестовий товар', 'sale_price' => 100, 'is_active' => true]);
        $group = AiPhotoGroup::create(['name' => 'Тестова лінійка']);
        $group->products()->attach($product);
        $path = 'ai-gallery/gpt-resend-'.Str::uuid().'.jpg';
        $file = public_path($path);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, UploadedFile::fake()->image('gallery.jpg', 2, 2)->get());
        $this->files[] = $file;
        $photo = AiPhoto::create(['ai_photo_group_id' => $group->id, 'path' => $path, 'purpose' => $purpose]);
        $photo->products()->attach($product);

        return $photo;
    }

    private function sent(InboxConversation $conversation, AiPhoto $photo, bool $includeId = true): InboxMessage
    {
        $attachment = ['type' => 'image', 'url' => $photo->url()];
        if ($includeId) {
            $attachment['ai_photo_id'] = $photo->id;
        }

        return $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai',
            'external_message_id' => (string) Str::uuid(), 'attachments' => [$attachment], 'sent_at' => now()]);
    }

    private function incoming(InboxConversation $conversation, string $text, ?InboxMessage $reply = null): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact', 'text' => $text,
            'context' => $reply ? ['type' => 'reply', 'mid' => $reply->external_message_id] : null, 'sent_at' => now()]);
    }
}
