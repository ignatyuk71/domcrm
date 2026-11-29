<?php

namespace Tests\Feature\Inbox;

use App\Models\{AiChannelSetting, AiSetting, GptInboxReply, InboxContact, InboxConversation, InboxMessage, MetaConnection, OrderPayment, Product};
use App\Services\Ai\Channels\{Dispatcher, GptHistory};
use App\Services\Ai\Gpt\{CheckoutPricing, CheckoutSession};
use App\Services\Meta\InboxReceiptStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{File, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class GptReceiptAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private ?string $mediaDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        AiChannelSetting::current()->update(['gpt_enabled' => true, 'claude_enabled' => false,
            'default_provider' => 'gpt', 'gpt_api_key' => 'sk-test-receipt', 'gpt_model' => 'gpt-6.2-sol']);
    }

    protected function tearDown(): void
    {
        if ($this->mediaDirectory !== null) {
            File::deleteDirectory(public_path($this->mediaDirectory));
        }
        parent::tearDown();
    }

    public function test_pdf_receipt_with_a_text_followup_is_handed_to_the_manager_for_verification(): void
    {
        $conversation = $this->conversation();
        $this->requestPayment($conversation);
        $pdf = $this->pdf();
        $this->incoming($conversation, attachment: $this->attachment('receipt.pdf', $pdf));
        $last = $this->incoming($conversation, 'Переказ зроблено.');

        $this->fakeCompletion(function (array $parts) use ($pdf): void {
            $this->assertPdfInput($parts, $pdf);
            $this->assertContains(['type' => 'input_text', 'text' => 'Переказ зроблено.'], $parts);
        });
        $this->respond($conversation, $last);

        $this->assertReadyForVerification($conversation);
    }

    public function test_pdf_is_recognized_from_meta_file_content_when_the_download_url_has_no_extension(): void
    {
        $conversation = $this->conversation();
        $paymentRequestId = $this->requestPayment($conversation);
        $url = 'https://scontent.fbcdn.net/attachment?asset=fixture';
        $pdf = $this->pdf();
        Http::fake([$url => Http::response($pdf, 200, ['Content-Type' => 'application/octet-stream'])]);
        $receipt = $this->incoming($conversation, attachment: ['type' => 'file', 'url' => $url]);

        $history = new GptHistory;
        $parts = $this->parts($history->build($conversation, $paymentRequestId));

        $this->assertPdfInput($parts, $pdf);
        $this->assertSame($receipt->id, $history->receiptMessageId());
        Http::assertSent(fn (Request $request) => $request->url() === $url && $request->method() === 'GET');
    }

    #[TestWith(['file', true])]
    #[TestWith(['application/pdf', false])]
    public function test_pdf_is_read_from_private_storage_using_a_saved_crm_reference(string $type, bool $hasLocal): void
    {
        $conversation = $this->conversation();
        $paymentRequestId = $this->requestPayment($conversation);
        $pdf = $this->pdf();
        $storage = app(InboxReceiptStorage::class);
        $result = $storage->store($pdf);
        $reference = $result['local'] ?? null;
        $this->assertIsString($reference);
        $path = $storage->path($reference);
        $this->assertIsString($path);

        try {
            $this->assertFileDoesNotExist(public_path($reference));
            $attachment = $hasLocal
                ? ['type' => $type, 'local' => $reference, 'url' => 'https://scontent.fbcdn.net/expired-fixture']
                : ['type' => $type, 'url' => rtrim(config('app.url'), '/').'/'.$reference];
            $receipt = $this->incoming($conversation, attachment: $attachment);
            Http::fake();

            $history = new GptHistory;
            $parts = $this->parts($history->build($conversation, $paymentRequestId));

            $this->assertPdfInput($parts, $pdf);
            $this->assertSame($receipt->id, $history->receiptMessageId());
            Http::assertNothingSent();
        } finally {
            File::delete($path);
        }
    }

    public function test_pdf_stays_available_after_an_intermediate_reply_until_the_current_payment_request_is_resolved(): void
    {
        $conversation = $this->conversation();
        $paymentRequestId = $this->requestPayment($conversation);
        $pdf = $this->pdf();
        $receipt = $this->incoming($conversation, attachment: $this->attachment('receipt.pdf', $pdf));
        GptInboxReply::create(['inbox_conversation_id' => $conversation->id, 'inbox_message_id' => $receipt->id,
            'provider_version' => 0, 'payload' => [], 'status' => 'sent']);
        $conversation->messages()->create(['direction' => 'out', 'sender' => 'ai', 'sent_at' => now(),
            'text' => 'Підкажіть, будь ласка, відділення доставки.']);
        $delivery = 'Нова пошта, тестове відділення №5.';
        $this->incoming($conversation, $delivery);

        $history = new GptHistory;
        $parts = $this->parts($history->build($conversation, $paymentRequestId));

        $this->assertPdfInput($parts, $pdf);
        $this->assertSame($receipt->id, $history->receiptMessageId());
        $this->assertContains(['type' => 'input_text', 'text' => $delivery], $parts);
        Http::assertNothingSent();
    }

    public function test_jpeg_sent_as_a_generic_file_remains_receipt_evidence(): void
    {
        $conversation = $this->conversation();
        $this->requestPayment($conversation);
        $jpeg = UploadedFile::fake()->image('receipt.jpg', 2, 2)->get();
        $message = $this->incoming($conversation, attachment: $this->attachment('scan.jpg', $jpeg));

        $this->fakeCompletion(function (array $parts) use ($jpeg): void {
            $this->assertContains(['type' => 'input_image', 'image_url' => 'data:image/jpeg;base64,'.base64_encode($jpeg)], $parts);
            $this->assertNotContains('input_file', array_column($parts, 'type'));
        });
        $this->respond($conversation, $message);

        $this->assertReadyForVerification($conversation);
    }

    public function test_a_historical_pdf_and_html_disguised_as_pdf_do_not_complete_the_checkout(): void
    {
        $conversation = $this->conversation();
        $this->incoming($conversation, attachment: $this->attachment('old.pdf', $this->pdf()));
        $this->requestPayment($conversation);
        $message = $this->incoming($conversation, 'Це квитанція.', $this->attachment('invalid.pdf', '<html><body>Це не PDF</body></html>'));

        $this->fakeCompletion(function (array $parts): void {
            $this->assertNotContains('input_file', array_column($parts, 'type'));
            $this->assertNotContains('input_image', array_column($parts, 'type'));
        }, false);
        $this->respond($conversation, $message);

        $draft = $conversation->fresh()->ai_checkout_data;
        $this->assertSame('draft', $draft['status']);
        $this->assertArrayNotHasKey('receipt', $draft);
        $this->assertDatabaseCount((new OrderPayment)->getTable(), 0);
    }

    public function test_pdf_outside_an_active_payment_request_is_not_added_to_the_model_input(): void
    {
        $conversation = $this->conversation();
        $this->incoming($conversation, 'Перегляньте документ.', $this->attachment('note.pdf', $this->pdf()));

        $parts = $this->parts((new GptHistory)->build($conversation));

        $this->assertNotContains('input_file', array_column($parts, 'type'));
        Http::assertNothingSent();
    }

    private function conversation(): InboxConversation
    {
        $connection = MetaConnection::create(['page_id' => 'RECEIPT-PAGE', 'page_name' => 'Тестовий магазин',
            'page_access_token' => 'test-token', 'status' => 'active']);
        AiSetting::forConnection($connection->id)->update(['enabled' => true, 'system_prompt' => 'Короткі відповіді.']);
        $contact = InboxContact::create(['meta_connection_id' => $connection->id, 'channel' => 'facebook', 'external_id' => 'RECEIPT-USER']);

        return InboxConversation::create(['meta_connection_id' => $connection->id, 'inbox_contact_id' => $contact->id,
            'channel' => 'facebook', 'ai_enabled' => true]);
    }

    private function incoming(InboxConversation $conversation, ?string $text = null, ?array $attachment = null): InboxMessage
    {
        return $conversation->messages()->create(['direction' => 'in', 'sender' => 'contact', 'text' => $text,
            'attachments' => $attachment ? [$attachment] : null, 'sent_at' => now()]);
    }

    private function requestPayment(InboxConversation $conversation): int
    {
        $request = $this->incoming($conversation, 'Оплачу повністю, надішліть реквізити.');
        $product = Product::create(['title' => 'Тестові капці', 'sale_price' => '530.50', 'currency' => 'UAH',
            'stock_qty' => 10, 'is_active' => true]);
        $session = new CheckoutSession(app(CheckoutPricing::class), null, ['turn_id' => $request->id]);
        $result = $session->run('update_order', ['items' => [['product_id' => $product->id, 'size' => null, 'qty' => 1]],
            'customer_name' => 'Тестовий Отримувач', 'phone' => '+380671234567', 'address' => 'Київ, Нова пошта 5',
            'payment' => 'full', 'confirm_total' => false]);
        $this->assertArrayNotHasKey('помилка', $result);
        $this->assertArrayNotHasKey('помилка', $session->run('send_payment_details', []));
        $conversation->update(['ai_checkout_data' => $session->data, 'ai_checkout_active' => true]);
        GptInboxReply::create(['inbox_conversation_id' => $conversation->id, 'inbox_message_id' => $request->id,
            'provider_version' => 0, 'payload' => [], 'status' => 'sent']);

        return $request->id;
    }

    private function respond(InboxConversation $conversation, InboxMessage $message): void
    {
        $this->travel(6)->seconds();
        try {
            $run = app(Dispatcher::class)->respond($conversation->fresh(), $message->id);
            $this->assertSame('replied', $run->status, (string) $run->error);
            Http::assertSentCount(3);
        } finally {
            $this->travelBack();
        }
    }

    private function fakeCompletion(callable $inspect, bool $complete = true): void
    {
        Http::fake([
            'https://api.openai.com/v1/responses' => function (Request $request) use ($inspect, $complete) {
                $toolOutput = collect($request['input'])->firstWhere('type', 'function_call_output');
                if ($toolOutput === null) {
                    $inspect($this->parts($request['input']));

                    return Http::response(['status' => 'completed', 'output' => [['type' => 'function_call',
                        'name' => 'complete_order', 'call_id' => 'receipt-check', 'arguments' => '{}']]]);
                }

                $result = json_decode($toolOutput['output'], true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($complete, isset($result['готово']));

                return Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => 'Дякуємо за повідомлення.']]]]]);
            },
            'https://graph.facebook.com/*' => Http::response(['message_id' => 'synthetic-receipt-reply']),
        ]);
    }

    private function assertReadyForVerification(InboxConversation $conversation): void
    {
        $conversation->refresh();
        $this->assertSame('ready_for_manager', $conversation->ai_checkout_data['status']);
        $this->assertSame('provided_unverified', $conversation->ai_checkout_data['receipt']['status']);
        $this->assertDatabaseCount((new OrderPayment)->getTable(), 0);
    }

    private function parts(array $input): array
    {
        return collect($input)->flatMap(fn ($item) => is_array($item['content'] ?? null) ? $item['content'] : [])->all();
    }

    private function assertPdfInput(array $parts, string $pdf): void
    {
        $files = array_values(array_filter($parts, fn ($part) => $part['type'] === 'input_file'));
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('.pdf', $files[0]['filename']);
        $this->assertSame('data:application/pdf;base64,'.base64_encode($pdf), $files[0]['file_data']);
    }

    private function attachment(string $file, string $content): array
    {
        $this->mediaDirectory ??= 'inbox-media/gpt-receipt-test-'.Str::uuid();
        File::ensureDirectoryExists(public_path($this->mediaDirectory));
        $local = $this->mediaDirectory.'/'.$file;
        File::put(public_path($local), $content);

        return ['type' => 'file', 'local' => $local];
    }

    private function pdf(): string
    {
        $stream = 'BT /F1 12 Tf 10 60 Td (Test receipt: 530.50 UAH) Tj ET';
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 100] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
        $pdf = "%PDF-1.4\n";
        $positions = '';
        foreach ($objects as $index => $body) {
            $positions .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($index + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);

        return $pdf."xref\n0 6\n0000000000 65535 f \n".$positions."trailer\n<< /Root 1 0 R /Size 6 >>\nstartxref\n".$xref."\n%%EOF\n";
    }
}
