<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\NovaPoshtaService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DropshippingAttachments
{
    public function waybill(Order $order, string $ttn, NovaPoshtaService $novaPoshta): string
    {
        if ($this->isLocalPreview()) {
            $pdf = $this->previewPdf($order);
        } else {
            abort_if($novaPoshta->getApiKey() === '', 503, 'Для отримання PDF налаштуйте підключення до Нової пошти.');

            // Службова адреса друку містить ключ Нової пошти й використовується лише на сервері.
            try {
                $response = Http::accept('application/pdf')->withoutRedirecting()->timeout(12)
                    ->get($novaPoshta->getPrintLink(rawurlencode($ttn)));
            } catch (ConnectionException) {
                abort(502, 'Не вдалося завантажити ТТН із Нової пошти. Спробуйте ще раз.');
            }

            abort_unless($response->successful(), 502, 'Нова пошта не повернула PDF цієї ТТН.');
            $pdf = $response->body();
        }

        abort_unless(str_starts_with($pdf, '%PDF-'), 502, 'Не вдалося отримати коректний PDF цієї ТТН.');

        return $pdf;
    }

    /** @return array{path: string, name: string, mime: string} */
    public function photo(OrderItem $item): array
    {
        $url = (string) $item->product?->main_photo_url;
        // Абсолютні адреси власної CRM також читаємо з диска, без HTTP-запитів.
        if (str_starts_with($url, 'https://domcrm.com.ua/storage/')) {
            $url = parse_url($url, PHP_URL_PATH);
        }
        abort_unless(str_starts_with($url, '/storage/') && ! str_contains($url, "\0")
            && ! in_array('..', explode('/', $url), true), 404, 'Локальне фото товару відсутнє.');

        // Фото має залишатися в публічному каталозі й після розкриття символічних посилань.
        $root = realpath(public_path('storage'));
        $path = realpath(public_path(ltrim($url, '/')));
        abort_unless($root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/avif' => 'avif',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
            'image/heic', 'image/heif' => 'heic',
            default => null,
        };
        abort_unless($extension, 415, 'Файл товару має непідтримуваний формат зображення.');

        $label = Str::slug($item->sku.' '.$item->size) ?: 'foto';

        return ['path' => $path, 'name' => $label.'-'.$item->id.'.'.$extension, 'mime' => $mime];
    }

    private function isLocalPreview(): bool
    {
        return app()->environment('local') && config('services.dropshipping.preview') === true;
    }

    private function previewPdf(Order $order): string
    {
        $path = storage_path('app/dropshipping-preview/waybill-'.$order->id.'.pdf');
        abort_unless(File::isFile($path), 404, 'Демонстраційний PDF цієї ТТН ще не підготовлено.');

        return File::get($path);
    }
}
