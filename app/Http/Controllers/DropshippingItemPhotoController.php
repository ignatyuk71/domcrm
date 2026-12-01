<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\DropshippingAttachments;
use App\Services\Orders\OrderTtnEligibility;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DropshippingItemPhotoController extends Controller
{
    public function __invoke(Order $order, OrderItem $item, OrderTtnEligibility $eligibility, DropshippingAttachments $files): BinaryFileResponse
    {
        abort_unless((string) $item->order_id === (string) $order->id, 404);
        $eligibility->dispatchableTtn($order);

        $photo = $files->photo($item);

        return response()->download($photo['path'], $photo['name'], [
            'Content-Type' => $photo['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }
}
