<?php

namespace Tests\Feature\Inbox;

use App\Models\InboxContact;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\MetaConnection;
use App\Models\User;
use App\Services\Meta\InboxReceiptStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class InboxReceiptAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            unlink($file);
        }

        parent::tearDown();
    }

    public function test_only_logged_in_inbox_roles_can_open_a_receipt(): void
    {
        $conversation = $this->conversation();
        $reference = $this->storeReceipt();
        $message = $this->message($conversation, [['type' => 'file', 'local' => $reference]]);
        $url = route('inbox.receiptAttachment', [$conversation, $message, 0]);

        $this->get($url)->assertRedirect(route('login'));
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->user(User::ROLE_PACKER))->getJson($url)->assertForbidden();

        foreach ([User::ROLE_OWNER, User::ROLE_OPERATOR] as $role) {
            $response = $this->actingAs($this->user($role))->get($url);
            $response->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertHeader('Content-Disposition', 'inline; filename=receipt.pdf')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame(self::PDF, $response->baseResponse->getFile()->getContent());
        }

        $this->assertFileDoesNotExist(public_path($reference));
    }

    public function test_receipt_route_checks_conversation_and_attachment_index(): void
    {
        $conversation = $this->conversation();
        $message = $this->message($conversation, [
            ['type' => 'file', 'local' => $this->storeReceipt()],
            ['type' => 'image', 'local' => 'inbox-media/photo.jpg'],
        ]);
        $otherConversation = $this->conversation();

        $this->actingAs($this->user(User::ROLE_OPERATOR));
        $this->get(route('inbox.receiptAttachment', [$otherConversation, $message, 0]))->assertNotFound();
        $this->get(route('inbox.receiptAttachment', [$conversation, $message, 1]))->assertNotFound();
        $this->get(route('inbox.receiptAttachment', [$conversation, $message, 2]))->assertNotFound();
        $this->get(route('inbox.receiptAttachment', [$conversation, $message, str_repeat('9', 24)]))->assertNotFound();
    }

    public function test_chat_uses_the_protected_link_for_a_legacy_receipt_and_hides_its_url_in_quotes(): void
    {
        $conversation = $this->conversation();
        $originalUrl = rtrim((string) config('app.url'), '/') . '/' . $this->storeReceipt();
        $receipt = $this->message($conversation, [['type' => 'application/pdf', 'url' => $originalUrl]]);
        $this->message($conversation, [], 'out', ['type' => 'reply', 'mid' => $receipt->external_message_id]);
        $protectedUrl = route('inbox.receiptAttachment', [$conversation, $receipt, 0]);

        $this->actingAs($this->user(User::ROLE_OPERATOR))
            ->getJson(route('inbox.messages', $conversation))
            ->assertOk()
            ->assertJsonPath('messages.0.attachments.0.type', 'file')
            ->assertJsonPath('messages.0.attachments.0.url', $protectedUrl)
            ->assertJsonPath('messages.1.context.image', null)
            ->assertJsonMissing(['url' => $originalUrl]);

        $this->get($protectedUrl)->assertOk();
    }

    public function test_chat_hides_unstored_incoming_files_and_keeps_photo_and_outgoing_urls(): void
    {
        $conversation = $this->conversation();
        $this->message($conversation, [
            ['type' => 'file', 'url' => 'https://lookaside.fbsbx.com/unknown'],
            ['type' => 'application/pdf', 'url' => 'https://lookaside.fbsbx.com/receipt'],
            ['type' => 'image', 'local' => 'inbox-media/photo.jpg'],
        ]);
        $outgoingUrl = url('inbox-uploads/shared-outgoing.pdf');
        $this->message($conversation, [['type' => 'file', 'url' => $outgoingUrl]], 'out');

        $this->actingAs($this->user(User::ROLE_OPERATOR))
            ->getJson(route('inbox.messages', $conversation))
            ->assertOk()
            ->assertJsonPath('messages.0.attachments.0.url', null)
            ->assertJsonPath('messages.0.attachments.1.url', null)
            ->assertJsonPath('messages.0.attachments.2.url', url('inbox-media/photo.jpg'))
            ->assertJsonPath('messages.1.attachments.0.url', $outgoingUrl);
    }

    private function storeReceipt(): string
    {
        $storage = app(InboxReceiptStorage::class);
        $reference = $storage->store(self::PDF)['local'] ?? null;
        $this->assertNotNull($reference);

        $path = $storage->path($reference);
        $this->assertNotNull($path);
        $this->files[] = $path;

        return $reference;
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function conversation(): InboxConversation
    {
        $connection = MetaConnection::create([
            'page_id' => (string) Str::uuid(),
            'page_name' => 'Тестова сторінка',
            'page_access_token' => 'test-token',
            'status' => 'active',
        ]);
        $contact = InboxContact::create([
            'meta_connection_id' => $connection->id,
            'channel' => 'facebook',
            'external_id' => (string) Str::uuid(),
        ]);

        return InboxConversation::create([
            'meta_connection_id' => $connection->id,
            'inbox_contact_id' => $contact->id,
            'channel' => 'facebook',
        ]);
    }

    private function message(
        InboxConversation $conversation,
        array $attachments,
        string $direction = 'in',
        ?array $context = null,
    ): InboxMessage {
        return $conversation->messages()->create([
            'direction' => $direction,
            'sender' => $direction === 'in' ? 'contact' : 'agent',
            'external_message_id' => (string) Str::uuid(),
            'attachments' => $attachments,
            'context' => $context,
            'sent_at' => now(),
        ]);
    }
}
