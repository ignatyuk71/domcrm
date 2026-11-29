<?php

namespace App\Jobs;

use App\Services\Meta\MetaWebhookDelivery;
use Illuminate\Foundation\Bus\Dispatchable;

class ProcessMetaWebhookBatch
{
    use Dispatchable;

    public function __construct(public int $batchId) {}

    public function handle(MetaWebhookDelivery $delivery): void
    {
        $delivery->processDue($this->batchId, 50);
    }
}
