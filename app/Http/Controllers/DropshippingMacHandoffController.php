<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\NovaPoshtaService;
use App\Services\Orders\DropshippingAttachments;
use App\Services\Orders\OrderTtnEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

class DropshippingMacHandoffController extends Controller
{
    private const TTL = 120;

    private const MAX_ATTACHMENT_BYTES = 16 * 1024 * 1024;

    private const CACHE_PREFIX = 'dropshipping:mac:';

    public static function source(Request $request): ?string
    {
        if (config('services.dropshipping.mac_helper') !== true) {
            return null;
        }

        $origin = $request->getSchemeAndHttpHost();
        if ($request->headers->has('Origin') && $request->header('Origin') !== $origin) {
            return null;
        }

        if (app()->environment('production') && $origin === 'https://domcrm.com.ua') {
            return 'production';
        }

        if (app()->environment('local') && $origin === 'http://127.0.0.1:8786'
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)) {
            return 'local';
        }

        return null;
    }

    public function issue(Request $request, Order $order, OrderTtnEligibility $eligibility): JsonResponse
    {
        $source = self::source($request);
        abort_if($source === null, 404);
        $ttn = $eligibility->dispatchableTtn($order);
        $contact = TelegramSetting::dropshippingContact();
        abort_unless($contact && str_starts_with($contact, '@'), 422, 'Вкажіть ім’я користувача дропера в Telegram.');

        $token = bin2hex(random_bytes(32));
        // Тільки відбиток токена та ідентифікатори. Файли залишаються в CRM до погашення.
        Cache::store('database')->put(self::CACHE_PREFIX.$source.':'.hash('sha256', $token), [
            'order' => $order->id, 'actor' => $request->user()->id, 'contact' => $contact, 'ttn' => $ttn,
        ], self::TTL);

        return response()->json(['token' => $token, 'expires_in' => self::TTL])->header('Cache-Control', 'no-store');
    }

    public function redeem(Request $request, OrderTtnEligibility $eligibility, DropshippingAttachments $attachments, NovaPoshtaService $novaPoshta): JsonResponse
    {
        $source = self::source($request);
        abort_unless($source !== null && $source === $request->route('source'), 404);
        $token = (string) $request->bearerToken();
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $token), 401, 'Потрібне одноразове посилання з CRM.');
        $key = self::CACHE_PREFIX.$source.':'.hash('sha256', $token);
        $cache = Cache::store('database');
        abort_unless($cache->has($key), 410, 'Посилання втратило чинність. Натисніть кнопку в CRM ще раз.');
        // Блокування охоплює лише одноразове читання. Два процеси не отримають ті самі файли.
        $grant = $cache->lock($key.':lock', 10)->get(fn () => $cache->pull($key));
        abort_unless(is_array($grant), 410, 'Посилання вже використано. Натисніть кнопку в CRM ще раз.');
        $actor = User::find($grant['actor']);
        abort_unless($actor?->isActive() && in_array($actor->roleKey(), [User::ROLE_OWNER, User::ROLE_OPERATOR], true), 403);

        $order = Order::with(['items.product', 'items.variant', 'delivery', 'statusRef'])->findOrFail($grant['order']);
        $ttn = $eligibility->dispatchableTtn($order);
        abort_unless($ttn === $grant['ttn'] && TelegramSetting::dropshippingContact() === $grant['contact'], 409,
            'Змінилися отримувач або ТТН. Поверніться до замовлення в CRM.');
        abort_if($order->items->isEmpty(), 422, 'У замовленні немає товарів.');

        $pdf = $attachments->waybill($order, $ttn, $novaPoshta);
        $totalBytes = strlen($pdf);
        $files = [];
        $lines = ['Замовлення №'.($order->order_number ?: $order->id)];
        foreach ($order->items as $item) {
            $photo = $attachments->photo($item);
            $totalBytes += File::size($photo['path']);
            abort_if($totalBytes > self::MAX_ATTACHMENT_BYTES, 413, 'Вкладення перевищують 16 МБ.');
            $files[] = ['name' => $photo['name'], 'content_base64' => base64_encode(File::get($photo['path']))];
            $size = $item->variant?->size ?: ($item->size ?: '—');
            $lines[] = 'Артикул '.($item->sku ?: '—').' · Розмір '.$size.' · '.$item->qty.' шт.';
        }
        // Номер документа в назві файлу не містить символів шляху.
        $documentLabel = preg_replace('/[^0-9A-Za-z_-]/', '', $ttn) ?: $order->id;
        $files[] = ['name' => 'ТТН-'.$documentLabel.'.pdf', 'content_base64' => base64_encode($pdf)];
        $lines[] = 'ТТН '.$ttn;

        return response()->json([
            'order_id' => $order->id,
            'username' => substr($grant['contact'], 1),
            'caption' => implode("\n", $lines),
            'files' => $files,
        ])->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
