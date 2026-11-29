<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiPhoto, AiPhotoGroup, AiRun, InboxComment, InboxContact, InboxConversation, InboxMessage, MetaConnection, Product};
use App\Services\Ai\Channels\GptHistory;
use App\Services\Ai\Gpt\CommentContextStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GptCatalogContextTest extends TestCase
{
    use RefreshDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.openai.catalog_search' => true]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_current_choices_stay_first_and_processed_colors_do_not_follow_a_new_choice(): void
    {
        $conversation = $this->conversation();
        $this->handled($this->incoming($conversation, 'Хочу старі чорні'));
        $this->incoming($conversation, '39 розмір');
        $this->incoming($conversation, 'Білі домашні https://example.test/unrelated');
        $history = new GptHistory;

        $history->build($conversation);

        $this->assertSame(['query' => "Білі домашні\n39 розмір", 'product_ids' => []], $history->catalogContext());
        config(['services.openai.catalog_search' => false]);
        $history->build($conversation);
        $this->assertSame(['query' => '', 'product_ids' => []], $history->catalogContext());
    }

    public function test_only_a_short_continuation_can_reuse_recent_buyer_text(): void
    {
        $conversation = $this->conversation();
        $this->handled($this->incoming($conversation, 'Хочу домашні білі'));
        $short = $this->incoming($conversation, 'Яка ціна?');
        $history = new GptHistory;
        $history->build($conversation);
        $this->assertSame("Яка ціна?\nХочу домашні білі", $history->catalogContext()['query']);

        $this->handled($short);
        $this->incoming($conversation, 'Вуличні чорні');
        $history->build($conversation);
        $this->assertSame('Вуличні чорні', $history->catalogContext()['query']);
    }

    public function test_followup_with_a_new_color_does_not_reuse_old_color_text(): void
    {
        $conversation = $this->conversation();
        $this->handled($this->incoming($conversation, 'Хочу домашні чорні'));
        $this->incoming($conversation, 'А білі?');
        $history = new GptHistory;

        $history->build($conversation);

        $this->assertSame('А білі?', $history->catalogContext()['query']);
    }

    public function test_explicit_gallery_quote_has_priority_over_generic_photo_and_draft(): void
    {
        $conversation = $this->conversation();
        $quoted = $this->product('Вибір із цитати');
        $draft = $this->product('Позиція в чернетці');
        $recent = $this->product('Останнє загальне фото');
        $photo = $this->photo($quoted);
        $photo->products()->attach($recent);
        $message = $this->photoMessage($conversation, ['url' => $photo->url()]);
        $this->photoMessage($conversation, ['ai_photo_id' => $this->photo($recent)->id]);
        $conversation->update(['ai_checkout_data' => ['status' => 'draft', 'items' => [['product_id' => $draft->id]]]]);
        $this->incoming($conversation, 'Ці беру', ['type' => 'reply', 'mid' => $message->external_message_id]);
        $history = new GptHistory;

        $history->build($conversation);

        $this->assertSame(['query' => 'Ці беру', 'product_ids' => [$quoted->id, $draft->id]], $history->catalogContext());
    }

    #[DataProvider('recentPhotoQuestions')]
    public function test_short_continuation_uses_recent_verified_gpt_photo_after_the_handled_message(string $text): void
    {
        $conversation = $this->conversation();
        $this->handled($this->incoming($conversation, 'Покажіть домашні'));
        $product = $this->product('Домашня модель');
        $this->photoMessage($conversation, ['ai_photo_id' => $this->photo($product)->id]);
        $this->incoming($conversation, $text);
        $history = new GptHistory;

        $history->build($conversation);

        $this->assertSame(['query' => $text, 'product_ids' => [$product->id]], $history->catalogContext());
    }

    public static function recentPhotoQuestions(): array
    {
        return [['38'], ['А ці є в 40/41?'], ['А білі?']];
    }

    public function test_foreign_gallery_url_and_quote_from_before_reset_do_not_restore_products(): void
    {
        $conversation = $this->conversation();
        $photo = $this->photo($this->product('Історичний продукт'));
        $old = $this->photoMessage($conversation, ['ai_photo_id' => $photo->id]);
        $foreign = $this->photoMessage($conversation, ['url' => 'https://example.test/'.$photo->path]);
        $conversation->update(['ai_context_after_id' => $old->id]);
        $this->incoming($conversation, 'Оці', ['type' => 'reply', 'mid' => $foreign->external_message_id]);
        $history = new GptHistory;
        $input = $history->build($conversation);
        $this->assertSame([], $history->catalogContext()['product_ids']);
        $this->assertStringNotContainsString('Фото товарів', json_encode($input, JSON_UNESCAPED_UNICODE));

        $this->incoming($conversation, 'А оці?', ['type' => 'reply', 'mid' => $old->external_message_id]);
        $history->build($conversation);
        $this->assertSame([], $history->catalogContext()['product_ids']);
    }

    public function test_confirmed_comment_and_draft_use_only_active_product_ids(): void
    {
        $conversation = $this->conversation();
        $commentProduct = $this->product('Товар із коментаря');
        $draftProduct = $this->product('Товар із чернетки');
        $disabledProduct = $this->product('Вимкнений товар');
        $disabledProduct->update(['is_active' => false]);
        $conversation->update(['ai_checkout_data' => ['status' => 'draft', 'items' => [
            ['product_id' => $draftProduct->id], ['product_id' => $disabledProduct->id],
        ]]]);
        $comment = InboxComment::create([
            'meta_connection_id' => $conversation->meta_connection_id, 'channel' => 'facebook',
            'post_id' => (string) Str::uuid(), 'comment_id' => (string) Str::uuid(),
            'from_id' => $conversation->contact->external_id, 'text' => 'Беру', 'status' => 'new',
            'commented_at' => now(),
        ]);
        $store = app(CommentContextStore::class);
        $store->capture($comment, [], ['intent' => 'order', 'confidence' => 'clear', 'product_ids' => [$commentProduct->id]],
            [['id' => $commentProduct->id, 'title' => $commentProduct->title]], ['text' => 'Уточніть розмір']);
        $store->sent($comment, 'synthetic-'.Str::uuid());
        $this->incoming($conversation, '38');
        $history = new GptHistory;

        $history->build($conversation);

        $this->assertSame(['query' => '38', 'product_ids' => [$draftProduct->id, $commentProduct->id]], $history->catalogContext());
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

    private function incoming(InboxConversation $conversation, string $text, ?array $context = null): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact',
            'text' => $text, 'context' => $context, 'sent_at' => now()]);
    }

    private function handled(InboxMessage $message): void
    {
        AiRun::create(['inbox_conversation_id' => $message->inbox_conversation_id, 'inbox_message_id' => $message->id, 'status' => 'replied']);
    }

    private function product(string $name): Product
    {
        return Product::create(['title' => $name, 'sale_price' => '100.00', 'currency' => 'UAH', 'stock_qty' => 4, 'is_active' => true]);
    }

    private function photo(Product $product): AiPhoto
    {
        $group = AiPhotoGroup::create(['name' => $product->title]);
        $group->products()->attach($product);
        $path = 'ai-gallery/gpt-catalog-context-'.Str::uuid().'.jpg';
        $file = public_path($path);
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, UploadedFile::fake()->image('gallery.jpg', 2, 2)->get());
        $this->files[] = $file;
        $photo = AiPhoto::create(['ai_photo_group_id' => $group->id, 'path' => $path]);
        $photo->products()->attach($product);

        return $photo;
    }

    private function photoMessage(InboxConversation $conversation, array $attachment): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai',
            'external_message_id' => (string) Str::uuid(), 'attachments' => [['type' => 'image'] + $attachment], 'sent_at' => now()]);
    }
}
