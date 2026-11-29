<?php

namespace App\Console\Commands;

use App\Services\Meta\MetaWebhookDelivery;
use Illuminate\Console\Command;

class ProcessMetaWebhooks extends Command
{
    protected $signature = 'meta:process-webhooks {--limit=100 : Максимум подій за запуск} {--retry= : ID події, яка вичерпала спроби}';

    protected $description = 'Обробити збережені події вебхука Meta та повторити відкладені спроби';

    public function handle(MetaWebhookDelivery $delivery): int
    {
        $retry = $this->option('retry');
        if ($retry !== null && (! ctype_digit($retry) || ! $delivery->retryFailed((int) $retry))) {
            $this->error('Подію з вичерпаними спробами не знайдено.');

            return self::FAILURE;
        }

        $processed = $delivery->processDue(limit: min(1000, max(1, (int) $this->option('limit'))));
        $this->info("Спроб обробки подій Meta: {$processed}.");

        return self::SUCCESS;
    }
}
