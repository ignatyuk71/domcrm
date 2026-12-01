<?php

namespace App\Services\Orders;

use App\Models\Order;
use Illuminate\Validation\ValidationException;

class OrderTtnEligibility
{
    // Порядок у довіднику не визначає право створювати накладну.
    private const ALLOWED_STATUSES = [
        'confirmed',
        'reserved',
        'packing',
        'packed',
        'shipped',
        'delivered',
        'delivered_paid',
    ];

    private const BLOCKED_STATUS_NAMES = [
        'new' => 'Новий',
        'in_process' => 'В обробці',
        'returned' => 'Повернення',
        'cancelled' => 'Скасовано',
    ];

    private function statusCode(Order $order): ?string
    {
        // Довідник має пріоритет; старе поле потрібне лише замовленням без status_id.
        $status = $order->status_id !== null ? $order->statusRef : null;
        return $order->status_id !== null
            ? ($status?->type === 'order' ? $status->code : null)
            : $order->status;
    }

    public function canCreate(Order $order): bool
    {
        return in_array($this->statusCode($order), self::ALLOWED_STATUSES, true);
    }

    public function dispatchableTtn(Order $order): string
    {
        abort_unless($order->is_dropshipping, 404);
        abort_unless($this->canCreate($order), 422, 'Підтвердьте замовлення перед відправленням дроперу.');

        $ttn = trim((string) $order->delivery?->ttn);
        abort_if($ttn === '', 422, 'Створіть ТТН перед відправленням дроперу.');

        return $ttn;
    }

    public function ensureCanCreate(Order $order): void
    {
        if ($this->canCreate($order)) {
            return;
        }

        $code = $this->statusCode($order);
        $name = $order->statusRef?->name ?: (self::BLOCKED_STATUS_NAMES[$code] ?? ($code ?: 'Не визначено'));

        throw ValidationException::withMessages([
            'status' => "Неможливо створити ТТН у статусі «{$name}». Спочатку змініть статус замовлення на «Підтверджено».",
        ]);
    }
}
