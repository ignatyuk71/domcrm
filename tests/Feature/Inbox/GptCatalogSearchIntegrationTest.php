<?php

namespace Tests\Feature\Inbox;

use App\Models\AiChannelSetting;
use App\Models\Product;
use App\Services\Ai\Gpt\CatalogAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GptCatalogSearchIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        AiChannelSetting::current()->update(['gpt_enabled' => true]);
    }

    public function test_both_modes_include_the_same_exact_product_on_the_normal_model_path(): void
    {
        $wanted = Product::create(['sku' => 'AB-140', 'title' => 'Точна модель', 'sale_price' => 419, 'is_active' => true]);
        $unrelated = Product::create(['sku' => 'CD-120', 'title' => 'Стороння модель', 'sale_price' => 519, 'is_active' => true]);
        $query = 'Яка ціна товару з артикулом AB-140?';
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => function (Request $request) use ($query, $wanted, $unrelated) {
            $requestBody = $request->data();
            if (config('services.openai.catalog_search')) {
                $this->assertStringNotContainsString('КАТАЛОГ МАГАЗИНУ (повний', $requestBody['instructions']);
                $this->assertContains('search_catalog', array_column($requestBody['tools'], 'name'));
                $this->assertStringContainsString('AB-140', $requestBody['input'][0]['content']);
                $this->assertStringNotContainsString('CD-120', $requestBody['input'][0]['content']);
                $this->assertSame($query, $requestBody['input'][1]['content']);
            } else {
                $this->assertStringContainsString('#'.$wanted->id, $requestBody['instructions']);
                $this->assertStringContainsString('#'.$unrelated->id, $requestBody['instructions']);
                $this->assertNotContains('search_catalog', array_column($requestBody['tools'], 'name'));
                $this->assertSame($query, $requestBody['input'][0]['content']);
            }

            return $this->modelResponse([['type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Ця модель коштує 419 грн.']]]]);
        }]);

        foreach ([false, true] as $enabled) {
            config(['services.openai.catalog_search' => $enabled]);

            $reply = app(CatalogAssistant::class)->reply('test-key', 'gpt-6.2-sol', [['role' => 'user', 'content' => $query]],
                catalogContext: ['query' => $query, 'product_ids' => []]);
            $this->assertSame('Ця модель коштує 419 грн.', $reply['text']);
        }

        Http::assertSentCount(2);
    }

    public function test_model_can_search_the_catalog_when_the_initial_context_has_no_match(): void
    {
        $wanted = Product::create(['sku' => 'AB-141', 'title' => 'Точна модель без залишку', 'sale_price' => 419, 'stock_qty' => 0, 'is_active' => true]);
        $wanted->variants()->create(['size' => '40/41', 'stock_qty' => 0, 'is_active' => true]);
        config(['services.openai.catalog_search' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://api.openai.com/v1/responses' => function (Request $request) use ($wanted) {
            $outputs = collect($request->data()['input'])->where('type', 'function_call_output');
            if ($outputs->isEmpty()) {
                return $this->modelResponse([['type' => 'function_call', 'call_id' => 'find-1', 'name' => 'search_catalog',
                    'arguments' => json_encode(['query' => 'Артикул AB-141', 'size' => '40/41', 'category' => null, 'color' => null, 'max_price' => null], JSON_THROW_ON_ERROR)]]);
            }

            $cards = json_decode($outputs->first()['output'], true, flags: JSON_THROW_ON_ERROR)['товари'];
            $this->assertSame([$wanted->id], array_column($cards, 'id'));
            $this->assertSame('немає в наявності', $cards[0]['наявність']);

            return $this->modelResponse([['type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Розміру 40/41 зараз немає.']]]]);
        }]);

        $reply = app(CatalogAssistant::class)->reply('test-key', 'gpt-6.2-sol', [['role' => 'user', 'content' => 'Є артикул AB-141 у 40/41?']]);

        $this->assertSame('Розміру 40/41 зараз немає.', $reply['text']);
        Http::assertSentCount(2);
    }

    private function modelResponse(array $output)
    {
        return Http::response(['status' => 'completed', 'output' => $output,
            'usage' => ['input_tokens' => 20, 'output_tokens' => 11]]);
    }
}
