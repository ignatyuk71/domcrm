<?php

use App\Services\NovaPay\RefreshSchedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$novaPayTimes = app(RefreshSchedule::class)->times();
foreach ($novaPayTimes as $index => $time) {
    // Звірка входить до останнього сеансу, без додаткової нічної авторизації.
    $reconcile = $index === array_key_last($novaPayTimes);
    Schedule::command($reconcile ? 'novapay:sync --reconcile' : 'novapay:sync')
        ->dailyAt($time)->timezone(config('novapay.timezone'))
        ->withoutOverlapping()->onOneServer()
        ->description($reconcile ? 'Оновлення NovaPay зі звіркою останніх днів' : 'Оновлення балансу й операцій NovaPay');
}

/**
 * Крон на проді (Hetzner): /etc/cron.d/domcrm запускає schedule:run щохвилини,
 * тож інтервали нижче спрацьовують точно за розкладом.
 */

Schedule::command('delivery:sync-statuses --chunk=100')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Автооновлення статусів доставки (НП) кожні 5 хвилин');

Schedule::command('fiscal:delivered')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Автофіскалізація замовлень у статусі «Завершено» кожні 5 хвилин');

Schedule::command('fiscal:shipped-paid')
    ->cron('0 9,15,21 * * *')
    ->timezone('Europe/Kyiv')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Фіскалізація оплачених відправлених замовлень тричі на день');

// Добираємо ціни старих/завершених ТТН; звичайний трекінг їх уже не опитує.
Schedule::command('delivery:sync-costs --limit=500')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Отримання вартості накладних із API Нової пошти');

Schedule::command('fiscal:shift-manager')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Автоуправління зміною Checkbox та запуск черги фіскалізації');

Schedule::command('packing:auto-release')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Автоматичне розблокування завислих пакувань');

Schedule::command('meta:process-webhooks')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer()
    ->runInBackground()
    ->description('Відновлення та повторна обробка збережених вебхуків Meta');

Schedule::command('ai:sweep')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Страховка ШІ: добрати вхідні без реакції (фоновий процес вбито хостингом)');

Schedule::command('inbox:persist-media --days=7 --limit=300')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Докачування медіа переписок до себе (посилання Meta тимчасові)');

Schedule::command('meta:check-connections')
    ->everySixHours()
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Сторож токенів Meta: мертве підключення → банер у чаті');

Schedule::command('inbox:prune-media')
    ->dailyAt('04:20')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Чистка медіа переписок, старших за 90 днів (теки не ростуть вічно)');

Schedule::command('telegram:warehouse-digest')
    ->dailyAt('10:00')
    ->timezone('Europe/Kyiv')
    ->withoutOverlapping()
    ->onOneServer()
    ->description('Telegram: список посилок на 5–7-й день у відділенні');
