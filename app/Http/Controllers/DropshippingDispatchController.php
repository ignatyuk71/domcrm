<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\TelegramSetting;
use App\Services\NovaPoshtaService;
use App\Services\Orders\DropshippingAttachments;
use App\Services\Orders\OrderTtnEligibility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class DropshippingDispatchController extends Controller
{
    public function __construct(private OrderTtnEligibility $eligibility) {}

    public function waybill(Order $order, NovaPoshtaService $novaPoshta, DropshippingAttachments $files): Response
    {
        $ttn = $this->eligibility->dispatchableTtn($order);

        $pdf = $files->waybill($order, $ttn, $novaPoshta);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="waybill-'.$order->id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function recipient(Order $order, Request $request): JsonResponse
    {
        $this->eligibility->dispatchableTtn($order);

        return response()->json([
            'contact' => TelegramSetting::dropshippingContact(),
            'can_edit' => $request->user()->isOwner(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateRecipient(Order $order, Request $request): JsonResponse
    {
        $this->eligibility->dispatchableTtn($order);
        $data = $request->validate(['contact' => ['required', 'string', 'max:128']], [
            'contact.required' => 'Вкажіть контакт дропера в Telegram.',
            'contact.string' => 'Введіть контакт дропера текстом.',
            'contact.max' => 'Скоротіть запис до імені користувача або номера телефону.',
        ]);
        $contact = TelegramSetting::normalizeDropshippingContact($data['contact']);
        if ($contact === null) {
            throw ValidationException::withMessages([
                'contact' => 'Вкажіть @username, пряме посилання t.me або номер із міжнародним кодом та знаком +.',
            ]);
        }

        // Оновлюємо тільки контакт дропера, незалежно від налаштувань робочої групи.
        TelegramSetting::query()->upsert([['id' => 1, 'dropshipping_contact' => $contact]], ['id'], ['dropshipping_contact']);

        return response()->json(['contact' => $contact, 'can_edit' => true]);
    }
}
