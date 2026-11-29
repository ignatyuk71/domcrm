<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessMetaWebhookBatch;
use App\Services\Meta\MetaWebhookDelivery;
use App\Services\Meta\MetaWebhookProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * Ендпоінт вебхука Meta.
 *  - GET  — верифікація підписки (hub.challenge).
 *  - POST — зберегти пакет вхідних подій FB/IG для подальшої обробки.
 *
 * Примітка: Meta шле hub.mode / hub.verify_token / hub.challenge;
 * PHP конвертує крапки в підкреслення → читаємо hub_mode і т.д.
 */
class MetaWebhookController extends Controller
{
    public function __construct(private MetaWebhookProcessor $processor, private MetaWebhookDelivery $delivery)
    {
    }

    public function __invoke(Request $request)
    {
        if ($request->isMethod('get')) {
            $verifyToken = (string) config('services.meta.verify_token');
            $sent = (string) $request->input('hub_verify_token');

            if ($request->input('hub_mode') === 'subscribe'
                && $verifyToken !== ''
                && hash_equals($verifyToken, $sent)) {
                return response((string) $request->input('hub_challenge'), 200);
            }

            return response('Forbidden', 403);
        }

        // Fail-closed: обробляємо ЛИШЕ з валідним HMAC-підписом. Якщо app_secret не заданий
        // (місконфіг) АБО підпис невірний — НЕ обробляємо (інакше будь-хто слав би фейкові
        // події). У проді app_secret заданий, тож легітимні події проходять.
        $body = $request->getContent();
        if (! $this->processor->verifySignature($body, $request->header('X-Hub-Signature-256'))) {
            Log::warning('Meta webhook: подію відхилено (порожній app_secret або невірний підпис)');
            return response('EVENT_RECEIVED', 200);
        }

        try {
            $batchId = $this->delivery->accept($body);
        } catch (JsonException) {
            return response('INVALID_PAYLOAD', 400);
        } catch (Throwable $e) {
            Log::error('Meta webhook: пакет не збережено', ['exception' => $e::class]);

            return response('RETRY_LATER', 503);
        }

        ProcessMetaWebhookBatch::dispatchAfterResponse($batchId);

        return response('EVENT_RECEIVED', 200);
    }
}
