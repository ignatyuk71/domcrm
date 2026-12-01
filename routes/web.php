<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\StatusController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\DropshippingDispatchController;
use App\Http\Controllers\DropshippingItemPhotoController;
use App\Http\Controllers\DropshippingMacHandoffController;
use App\Http\Controllers\NovaPoshtaController;
use App\Http\Controllers\OrderSourceController;
use App\Http\Controllers\AiGalleryController;
use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\GptAuthNoticeController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChatStatusController;
use App\Http\Controllers\ColorController;
use App\Http\Controllers\FiscalController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\SalesAnalyticsController;
use App\Http\Controllers\SoleInventoryController;
use App\Http\Controllers\ProductionCostController;
use App\Http\Controllers\WorkTimeController;
use App\Http\Controllers\PieceworkController;
use App\Http\Controllers\PieceworkDayController;
use App\Http\Controllers\PackingController;
use App\Http\Controllers\SavedFileController;
use App\Http\Controllers\NovaPoshtaSettingsController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TelegramSettingsController;
use App\Http\Controllers\MessageTemplateController;
use App\Http\Controllers\IntegrationSettingsController;
use App\Http\Controllers\IntegrationMappingController;
use App\Http\Controllers\MetaConnectionController;
use App\Http\Controllers\MarketResearchController;
use App\Http\Controllers\InboxController;
use App\Models\Order;
use App\Models\OrderItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan; // Додано для роботи з командами

/*
|--------------------------------------------------------------------------
| Публічні маршрути
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return view('welcome');
});

Route::view('/privacy-policy', 'privacy')->name('privacy');
Route::view('/terms-of-use', 'terms-of-use')->name('terms-of-use');


// Помічник Mac погашає одноразовий токен окремо від браузерної сесії.
foreach (['local' => 'local/dropshipping', 'production' => 'dropshipping'] as $source => $prefix) {
    Route::post($prefix.'/mac-handoff/redeem', [DropshippingMacHandoffController::class, 'redeem'])
        ->defaults('source', $source)->withoutMiddleware('web')
        ->middleware('throttle:30,1,dropshipping-redeem')->name('dropshipping.mac-handoff.redeem.'.$source);
}

Route::middleware(['auth', 'verified', 'role:owner,operator,packer'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/api/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
});

/*
|--------------------------------------------------------------------------
| Маршрути з авторизацією (auth)
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {

    Route::middleware('role:owner,operator')->group(function () {
        Route::get('/work-time', [WorkTimeController::class, 'index'])->name('work-time.index');
        Route::get('/api/work-time', [WorkTimeController::class, 'data']);
        Route::put('/api/work-time/employees/{employee}/entry', [WorkTimeController::class, 'saveEntry'])->whereNumber('employee');
    });
    Route::middleware('role:owner')->group(function () {
        Route::post('/api/work-time/employees', [WorkTimeController::class, 'createEmployee']);
        Route::get('/api/work-time/piecework', [PieceworkController::class, 'index']);
        Route::get('/api/work-time/piecework-days', [PieceworkDayController::class, 'index']);
        Route::put('/api/work-time/employees/{employee}/piecework-day', [PieceworkDayController::class, 'save'])->whereNumber('employee');
        Route::post('/api/work-time/piecework', [PieceworkController::class, 'save']);
        Route::put('/api/work-time/piecework/{entry}', [PieceworkController::class, 'save'])->whereNumber('entry');
        Route::put('/api/work-time/employees/{employee}', [WorkTimeController::class, 'updateEmployee'])->whereNumber('employee');
        Route::delete('/api/work-time/employees/{employee}', [WorkTimeController::class, 'deleteEmployee'])->whereNumber('employee');
        Route::get('/api/work-time/employees/{employee}/payroll', [WorkTimeController::class, 'payroll'])->whereNumber('employee');
        Route::put('/api/work-time/employees/{employee}/payroll', [WorkTimeController::class, 'savePayroll'])->whereNumber('employee');
    });

    // --- АНАЛІТИКА ПРОДАЖІВ (фінансові дані — лише власник) ---
    Route::middleware('role:owner')->group(function () {
        Route::get('/market-research', [MarketResearchController::class, 'index'])->name('market-research.index');
        Route::post('/api/market-research/check', [MarketResearchController::class, 'check'])
            ->middleware('throttle:6,1')->name('market-research.check');

        Route::get('/analytics', [SalesAnalyticsController::class, 'index'])->name('analytics.sales');
        Route::get('/api/analytics/sales', [SalesAnalyticsController::class, 'data'])->name('analytics.sales.data');
        Route::get('/analytics/export', [SalesAnalyticsController::class, 'export'])->name('analytics.sales.export');
        Route::get('/analytics/costs', [ProductionCostController::class, 'index'])->name('analytics.costs');
        Route::get('/api/production-costs/models', [ProductionCostController::class, 'models']);
        Route::get('/api/production-costs/summary', [ProductionCostController::class, 'summary']);
        Route::post('/api/production-costs/models', [ProductionCostController::class, 'openModel']);
        Route::get('/api/production-costs/sole-batches', [ProductionCostController::class, 'data']);
        Route::post('/api/production-costs/sole-batches', [ProductionCostController::class, 'save']);
        Route::put('/api/production-costs/sole-batches/{batch}', [ProductionCostController::class, 'save'])->whereNumber('batch');
        Route::get('/api/production-costs/cardboard-batches', [ProductionCostController::class, 'cardboardData']);
        Route::post('/api/production-costs/cardboard-batches', [ProductionCostController::class, 'saveCardboard']);
        Route::put('/api/production-costs/cardboard-batches/{batch}', [ProductionCostController::class, 'saveCardboard'])->whereNumber('batch');
        Route::get('/api/production-costs/foam-calculations', [ProductionCostController::class, 'foamData']);
        Route::post('/api/production-costs/foam-calculations', [ProductionCostController::class, 'saveFoam']);
        Route::put('/api/production-costs/foam-calculations/{batch}', [ProductionCostController::class, 'saveFoam'])->whereNumber('batch');
        Route::get('/api/production-costs/fur-batches', [ProductionCostController::class, 'furData']);
        Route::post('/api/production-costs/fur-batches', [ProductionCostController::class, 'saveFur']);
        Route::put('/api/production-costs/fur-batches/{batch}', [ProductionCostController::class, 'saveFur'])->whereNumber('batch');
        Route::get('/api/production-costs/laminate-calculations', [ProductionCostController::class, 'laminateData']);
        Route::post('/api/production-costs/laminate-calculations', [ProductionCostController::class, 'saveLaminate']);
        Route::put('/api/production-costs/laminate-calculations/{batch}', [ProductionCostController::class, 'saveLaminate'])->whereNumber('batch');
        Route::get('/api/production-costs/tape-batches', [ProductionCostController::class, 'tapeData']);
        Route::post('/api/production-costs/tape-batches', [ProductionCostController::class, 'saveTape']);
        Route::put('/api/production-costs/tape-batches/{batch}', [ProductionCostController::class, 'saveTape'])->whereNumber('batch');
        Route::get('/sole-inventory', [SoleInventoryController::class, 'index'])->name('inventory.soles');
        Route::get('/api/sole-inventory', [SoleInventoryController::class, 'data']);
        Route::put('/api/sole-inventory/{category}/plan', [SoleInventoryController::class, 'savePlan'])->whereNumber('category');
        Route::post('/api/sole-inventory/{category}/movements', [SoleInventoryController::class, 'addMovement'])->whereNumber('category');
        Route::post('/api/sole-inventory/{category}/batches', [SoleInventoryController::class, 'saveBatch'])->whereNumber('category');
        Route::put('/api/sole-inventory/{category}/batches/{batch}', [SoleInventoryController::class, 'saveBatch'])->whereNumber(['category', 'batch']);
    });

    // --- ЗАМОВЛЕННЯ (Orders) ---
    Route::middleware('role:owner,operator')->controller(OrderController::class)->group(function () {
        Route::get('/orders', 'index')->name('orders.index');
        Route::get('/orders/list', 'list')->name('orders.list');
        
        Route::get('/orders/create', function () {
            return view('orders.create');
        })->name('orders.create');

        Route::get('/orders/{order}', 'show')->name('orders.show');
        Route::get('/orders/{order}/status-history', \App\Http\Controllers\OrderStatusHistoryController::class)
            ->name('orders.statusHistory');
        Route::get('/orders/{order}/edit', function (\App\Models\Order $order) {
            return view('orders.edit', ['orderId' => $order->id]);
        })->name('orders.edit');

        Route::post('/orders', 'store')->name('orders.store');
        Route::put('/orders/{order}', 'update')->name('orders.update');
        Route::delete('/orders/{order}', 'destroy')->name('orders.destroy');
        
        // Додаткові дії з замовленням
        Route::patch('/orders/{order}/tags', 'updateTags')->name('orders.tags');
        Route::patch('/orders/{order}/status', 'updateStatus')->name('orders.updateStatus');
        Route::patch('/orders/{order}/payment-status', 'updatePaymentStatus')->name('orders.updatePaymentStatus');
        Route::patch('/orders/{order}/comment', 'updateComment')->name('orders.updateComment');
        
        // Нова Пошта: Генерація, Анулювання та Друк
        Route::post('/orders/{order}/generate-ttn', 'generateTTN')->name('orders.generateTTN');
        Route::post('/orders/{order}/generate-ttn-courier', 'generateTTNCourier')->name('orders.generateTTNCourier');
        Route::post('/orders/{order}/cancel-ttn', 'cancelTTN')->name('orders.cancelTTN');
        Route::get('/orders/{order}/print-ttn', 'printTTN')->name('orders.printTTN');
        Route::post('/orders/{order}/track-delivery', 'trackDelivery')->name('orders.trackDelivery');
    });

    Route::middleware('role:owner,operator')->prefix('orders/{order}/dropshipping')
        ->name('orders.dropshipping.')->controller(DropshippingDispatchController::class)->group(function () {
            Route::get('waybill.pdf', 'waybill')->name('waybill');
            Route::post('mac-handoff', [DropshippingMacHandoffController::class, 'issue'])
                ->middleware('throttle:15,1,dropshipping-issue')->name('mac-handoff');
            Route::get('items/{item}/photo', [DropshippingItemPhotoController::class, '__invoke'])->name('items.photo');
            Route::get('recipient', 'recipient')->name('recipient');
            Route::put('recipient', 'updateRecipient')->middleware('role:owner')->name('recipient.update');
        });

    // --- КЛІЄНТИ (Customers) ---
    Route::middleware('role:owner,operator')->group(function () {
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::put('/api/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
    });

    // --- ЧАТ / ІНБОКС (Messenger + Instagram) ---
    Route::middleware('role:owner,operator')->group(function () {
        Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::get('/orders-board', [InboxController::class, 'board'])->name('inbox.board');
        Route::get('/api/inbox/board', [InboxController::class, 'boardData'])->name('inbox.boardData');
        Route::get('/api/inbox/conversations', [InboxController::class, 'conversations'])->name('inbox.conversations');
        Route::get('/api/inbox/conversations/{conversation}/messages', [InboxController::class, 'messages'])->name('inbox.messages');
        Route::post('/api/inbox/conversations/{conversation}/read', [InboxController::class, 'markRead'])->name('inbox.read');
        Route::get('/api/inbox/conversations/{conversation}/messages/{message}/receipts/{attachment}', [InboxController::class, 'receiptAttachment'])
            ->scopeBindings()->whereNumber(['conversation', 'message', 'attachment'])->name('inbox.receiptAttachment');
        Route::get('/api/inbox/conversations/{conversation}/preview', [InboxController::class, 'preview'])->name('inbox.preview');
        Route::post('/api/inbox/conversations/{conversation}/send', [InboxController::class, 'send'])->name('inbox.send');
        Route::post('/api/inbox/sync', [InboxController::class, 'sync'])->name('inbox.sync');
        Route::post('/api/inbox/conversations/{conversation}/send-attachment', [InboxController::class, 'sendAttachment'])->name('inbox.sendAttachment');
        Route::post('/api/inbox/conversations/{conversation}/send-gallery', [InboxController::class, 'sendGallery'])->name('inbox.sendGallery');
        Route::get('/inbox/page-avatar/{connection}', [InboxController::class, 'pageAvatar'])->name('inbox.pageAvatar');
        Route::get('/api/chat-statuses', [ChatStatusController::class, 'index'])->name('chatStatuses.list');
        Route::post('/api/inbox/conversations/{conversation}/status', [InboxController::class, 'setStatus'])->name('inbox.setStatus');
        Route::post('/api/inbox/conversations/{conversation}/ai', [InboxController::class, 'setAi'])->name('inbox.setAi');
        Route::post('/api/inbox/conversations/{conversation}/ai-reset', [InboxController::class, 'resetAiContext'])->name('inbox.aiReset');
        Route::post('/api/inbox/conversations/{conversation}/ai-summary', [InboxController::class, 'aiSummary'])->name('inbox.aiSummary');
        Route::post('/api/inbox/conversations/{conversation}/ai-order-handled', [InboxController::class, 'markAiOrderHandled'])->name('inbox.aiOrderHandled');
        Route::get('/api/inbox/comments', [InboxController::class, 'comments'])->name('inbox.comments');
        Route::post('/api/inbox/comments/{comment}/dm', [InboxController::class, 'commentDm'])->name('inbox.commentDm');
        Route::get('/api/inbox/comments/{comment}/conversation', [InboxController::class, 'commentConversation'])->name('inbox.commentConversation');
        Route::delete('/api/inbox/comments/{comment}', [InboxController::class, 'destroyComment'])->name('inbox.commentDestroy');
        Route::post('/api/inbox/conversations/{conversation}/refresh', [InboxController::class, 'refresh'])->name('inbox.refresh');
        Route::get('/api/inbox/conversations/{conversation}/panel', [InboxController::class, 'panel'])->name('inbox.panel');
        Route::post('/api/inbox/conversations/{conversation}/attach-customer', [InboxController::class, 'attachCustomer'])->name('inbox.attachCustomer');
        Route::post('/api/inbox/conversations/{conversation}/orders', [InboxController::class, 'storeOrder'])->name('inbox.orders.store');
        Route::post('/api/inbox/conversations/{conversation}/clear', [InboxController::class, 'clear'])->name('inbox.clear');
        Route::delete('/api/inbox/conversations/{conversation}', [InboxController::class, 'destroy'])->name('inbox.destroy');
    });

    Route::middleware('role:owner,operator')->group(function () {
        Route::get('/api/saved-files', [SavedFileController::class, 'index'])->name('savedFiles.index');
        Route::post('/api/saved-files', [SavedFileController::class, 'store'])->name('savedFiles.store');
        Route::delete('/api/saved-files/{id}', [SavedFileController::class, 'destroy'])->name('savedFiles.destroy');

        // --- ГАЛЕРЕЯ ---
        Route::view('/gallery', 'gallery.index')->name('gallery.index');

        // --- НОВА ПОШТА (Nova Poshta довідники) ---
        Route::controller(NovaPoshtaController::class)->prefix('nova-poshta')->name('novaPoshta.')->group(function () {
            Route::get('/cities', 'cities')->name('cities');
            Route::get('/warehouses', 'warehouses')->name('warehouses');
            Route::get('/streets', 'streets')->name('streets');

            // Debug маршрут для перевірки даних відправника
            Route::get('/debug-sender', fn(\App\Services\NovaPoshtaService $np) => $np->getSenderData())->name('debug');
        });
    });

    // --- ФІНАНСИ / КАСА (Checkbox) ---
    Route::middleware('role:owner')->group(function () {
        Route::prefix('finance/novapay')->name('finance.novapay.')->controller(\App\Http\Controllers\NovaPayController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/data', 'data')->name('data');
            Route::post('/connections', 'saveConnection')->middleware('throttle:10,1')->name('connections.save');
            Route::post('/connections/{connection}/discover', 'discover')->middleware('throttle:10,1')->name('connections.discover');
            Route::put('/accounts/{account}', 'updateAccount')->name('accounts.update');
            Route::post('/accounts/{account}/refresh', 'refresh')->middleware('throttle:10,1')->name('accounts.refresh');
        });
        Route::get('/finance', [FinanceController::class, 'index'])->name('finance.index');
        Route::get('/api/finance/checkbox', [FinanceController::class, 'data'])->name('finance.checkbox.data');
        Route::post('/finance/checkbox', [FinanceController::class, 'save'])->name('finance.checkbox.save');
        Route::post('/finance/checkbox/test', [FinanceController::class, 'test'])->name('finance.checkbox.test');
        Route::post('/finance/checkbox/shift/open', [FinanceController::class, 'openShift'])->name('finance.checkbox.openShift');
        Route::post('/finance/checkbox/shift/close', [FinanceController::class, 'closeShift'])->name('finance.checkbox.closeShift');
        Route::post('/finance/checkbox/queue/process', [FinanceController::class, 'processQueue'])->name('finance.checkbox.processQueue');
    });

    // Debug: перевірка відповідності StreetRef до SettlementRef для конкретного замовлення
    Route::middleware('role:owner')->get('/debug-np-address/{order}', function (Order $order, \App\Services\NovaPoshtaService $np) {
        if (!config('app.debug') && !app()->environment('local')) {
            abort(404);
        }

        $order->load('delivery');
        $delivery = $order->delivery;

        if (!$delivery) {
            return response()->json([
                'error' => 'Delivery not found for order',
                'order_id' => $order->id,
            ], 404);
        }

        $streetRef = $delivery->street_ref;
        $streetName = $delivery->street_name;

        $result = [
            'order_id' => $order->id,
            'order_number' => $order->order_number ?? null,
            'delivery' => [
                'city_ref' => $delivery->city_ref,
                'street_ref' => $streetRef,
                'street_name' => $streetName,
                'building' => $delivery->building,
                'apartment' => $delivery->apartment,
            ],
        ];

        if (!$delivery->city_ref || !$streetName) {
            $result['error'] = 'Missing city_ref or street_name';
            return response()->json($result, 422);
        }

        $options = $np->searchStreets((string) $delivery->city_ref, $streetName, 50);
        $match = false;
        foreach ($options as $option) {
            if (($option['ref'] ?? null) === $streetRef) {
                $match = true;
                break;
            }
        }

        $result['search'] = [
            'query' => $streetName,
            'count' => count($options),
            'match' => $match,
            'options' => $options,
        ];

        return response()->json($result);
    })->name('novaPoshta.debugAddress');

    // --- ТОВАРИ (Products) ---
    Route::middleware('role:owner,operator')->controller(ProductController::class)->prefix('products')->name('products.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/categories', 'categories')->name('categories');
        Route::get('/colors', 'colors')->name('colors');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::patch('/variants/{variant}', 'updateVariant')->name('variants.update');
        Route::patch('/{product}/inline', 'updateInline')->name('inline.update');
        Route::get('/{product}/edit', 'edit')->name('edit');
        Route::put('/{product}', 'update')->name('update');
        Route::delete('/{product}', 'destroy')->name('destroy');
    });

    // --- ІНТЕГРАЦІЇ: МАПІНГ ТОВАРІВ (власник + оператор) ---
    Route::middleware('role:owner,operator')->prefix('integrations')->name('integrations.')->group(function () {
        Route::get('/review', [IntegrationMappingController::class, 'review'])->name('review');
        Route::post('/review/map', [IntegrationMappingController::class, 'map'])->name('review.map');
    });

    // --- ДОВІДНИКИ ---
    Route::middleware('role:owner,operator')->group(function () {
        Route::get('/statuses', [StatusController::class, 'index'])->name('statuses.index');
        Route::get('/order-sources', [OrderSourceController::class, 'index'])->name('orderSources.index');
        Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
    });

    Route::middleware('role:owner')->group(function () {
        Route::post('/statuses', [StatusController::class, 'store'])->name('statuses.store');
        Route::put('/statuses/{status}', [StatusController::class, 'update'])->name('statuses.update');
        Route::delete('/statuses/{status}', [StatusController::class, 'destroy'])->name('statuses.destroy');
        Route::post('/tags', [TagController::class, 'store'])->name('tags.store');
        Route::put('/tags/{tag}', [TagController::class, 'update'])->name('tags.update');
        Route::delete('/tags/{tag}', [TagController::class, 'destroy'])->name('tags.destroy');
    });

    // --- НАЛАШТУВАННЯ: ДОВІДНИКИ ---
    Route::middleware('role:owner')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/work-payroll', [\App\Http\Controllers\WorkPayrollSettingsController::class, 'index'])->name('workPayroll.index');
        Route::get('/work-payroll/employees', [\App\Http\Controllers\WorkPayrollSettingsController::class, 'employees']);
        Route::get('/work-payroll/report', [\App\Http\Controllers\WorkPayrollSettingsController::class, 'report']);
        Route::put('/work-payroll/employees/{employee}', [\App\Http\Controllers\WorkPayrollSettingsController::class, 'save'])->whereNumber('employee');
        Route::get('/telegram', [TelegramSettingsController::class, 'index'])->name('telegram.index');
        Route::post('/telegram/connect', [TelegramSettingsController::class, 'connect'])->middleware('throttle:10,1,telegram-connect')->name('telegram.connect');
        Route::put('/telegram', [TelegramSettingsController::class, 'update'])->name('telegram.update');
        Route::post('/telegram/test', [TelegramSettingsController::class, 'test'])->middleware('throttle:2,1,telegram-test')->name('telegram.test');
        Route::get('/team', [TeamController::class, 'index'])->name('team.index');
        Route::post('/team', [TeamController::class, 'store'])->name('team.store');
        Route::patch('/team/{user}', [TeamController::class, 'update'])->name('team.update');
        Route::delete('/team/{user}', [TeamController::class, 'destroy'])->name('team.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

        Route::get('/colors', [ColorController::class, 'index'])->name('colors.index');
        Route::post('/colors', [ColorController::class, 'store'])->name('colors.store');
        Route::put('/colors/{color}', [ColorController::class, 'update'])->name('colors.update');
        Route::delete('/colors/{color}', [ColorController::class, 'destroy'])->name('colors.destroy');

        Route::get('/tags', [TagController::class, 'index'])->name('tags.index');
        Route::get('/statuses', [StatusController::class, 'index'])->name('statuses.index');

        // --- AI-АГЕНТ ---
        Route::get('/ai', [AiSettingsController::class, 'page'])->name('ai.index');
        Route::get('/ai/data', [AiSettingsController::class, 'data'])->name('ai.data');
        Route::get('/ai/gpt-auth-status', GptAuthNoticeController::class)->name('ai.gptAuthStatus');
        Route::post('/ai/save', [AiSettingsController::class, 'save'])->name('ai.save');
        Route::post('/ai/test', [AiSettingsController::class, 'test'])->name('ai.test');

        // --- ГАЛЕРЕЯ ШІ (фото для агента) ---
        Route::get('/ai-gallery', [AiGalleryController::class, 'page'])->name('aiGallery.index');
        Route::get('/ai-gallery/data', [AiGalleryController::class, 'data'])->name('aiGallery.data');
        Route::get('/ai-gallery/product-search', [AiGalleryController::class, 'productSearch'])->name('aiGallery.productSearch');
        Route::post('/ai-gallery/groups', [AiGalleryController::class, 'storeGroup'])->name('aiGallery.storeGroup');
        Route::patch('/ai-gallery/groups/{group}', [AiGalleryController::class, 'updateGroup'])->name('aiGallery.updateGroup');
        Route::delete('/ai-gallery/groups/{group}', [AiGalleryController::class, 'destroyGroup'])->name('aiGallery.destroyGroup');
        Route::post('/ai-gallery/groups/{group}/products', [AiGalleryController::class, 'attachProduct'])->name('aiGallery.attachProduct');
        Route::delete('/ai-gallery/groups/{group}/products/{product}', [AiGalleryController::class, 'detachProduct'])->name('aiGallery.detachProduct');
        Route::post('/ai-gallery/groups/{group}/photos', [AiGalleryController::class, 'uploadPhotos'])->name('aiGallery.uploadPhotos');
        Route::patch('/ai-gallery/photos/{photo}', [AiGalleryController::class, 'updatePhoto'])->name('aiGallery.updatePhoto');
        Route::delete('/ai-gallery/photos/{photo}', [AiGalleryController::class, 'destroyPhoto'])->name('aiGallery.destroyPhoto');

        // --- СТАТУСИ ЧАТУ ---
        Route::get('/chat-statuses', [ChatStatusController::class, 'page'])->name('chatStatuses.index');
        Route::post('/chat-statuses', [ChatStatusController::class, 'store'])->name('chatStatuses.store');
        Route::put('/chat-statuses/{chatStatus}', [ChatStatusController::class, 'update'])->name('chatStatuses.update');
        Route::delete('/chat-statuses/{chatStatus}', [ChatStatusController::class, 'destroy'])->name('chatStatuses.destroy');
        Route::get('/nova-poshta', [NovaPoshtaSettingsController::class, 'index'])->name('novaPoshta.index');
        Route::post('/nova-poshta', [NovaPoshtaSettingsController::class, 'save'])->name('novaPoshta.save');
        Route::post('/nova-poshta/fetch-refs', [NovaPoshtaSettingsController::class, 'fetchRefs'])->name('novaPoshta.fetchRefs');

        // --- ІНТЕГРАЦІЇ ІЗ САЙТАМИ ---
        Route::get('/integrations', [IntegrationSettingsController::class, 'index'])->name('integrations.index');
        Route::post('/integrations', [IntegrationSettingsController::class, 'store'])->name('integrations.store');
        Route::patch('/integrations/{source}', [IntegrationSettingsController::class, 'update'])->name('integrations.update');
        Route::post('/integrations/{source}/regenerate', [IntegrationSettingsController::class, 'regenerate'])->name('integrations.regenerate');
        Route::delete('/integrations/{source}', [IntegrationSettingsController::class, 'destroy'])->name('integrations.destroy');

        // --- META: підключення Facebook / Instagram ---
        Route::get('/meta', [MetaConnectionController::class, 'index'])->name('meta.index');
        Route::get('/meta/connect', [MetaConnectionController::class, 'connect'])->name('meta.connect');
        Route::get('/meta/callback', [MetaConnectionController::class, 'callback'])->name('meta.callback');
        Route::post('/meta/{connection}/test', [MetaConnectionController::class, 'test'])->name('meta.test');
        Route::delete('/meta/{connection}', [MetaConnectionController::class, 'disconnect'])->name('meta.disconnect');
    });

    // --- ФІСКАЛІЗАЦІЯ (Checkbox) ---
    Route::middleware('role:owner,operator')->controller(FiscalController::class)->prefix('api')->name('fiscal.')->group(function () {
        Route::get('/fiscal/availability', 'availability')->name('availability');
        Route::post('/orders/{order}/fiscalize', 'fiscalize')->name('fiscalize');
        Route::post('/orders/{order}/refund', 'refund')->name('refund');
        Route::get('/orders/{order}/fiscal-status', 'status')->name('status');
    });

    // --- ПАКУВАННЯ ---
    Route::middleware('role:owner,operator,packer')->prefix('packing')->name('packing.')->controller(PackingController::class)->group(function () {
        Route::get('/list', 'index')->name('list');
        Route::post('/return-to-queue', 'returnToQueue')->name('return-to-queue');
        Route::get('/{order}', 'show')->name('show');
        Route::post('/{order}/start', 'start')->name('start');
        Route::post('/{order}/finish', 'finish')->name('finish');
        Route::post('/{order}/pause', 'pause')->name('pause');
        Route::post('/{order}/problem', 'problem')->name('problem');
        Route::post('/{order}/release', 'release')->name('release');
    });

    Route::middleware('role:owner,operator,packer')->group(function () {
        Route::get('/api/packing/list', [PackingController::class, 'list'])->name('packing.api.list');
        Route::get('/api/packing/history', [PackingController::class, 'history'])->name('packing.api.history');
    });

    // --- ШАБЛОНИ ПОВІДОМЛЕНЬ ---
    Route::middleware('role:owner,operator')->group(function () {
        Route::resource('templates', MessageTemplateController::class)->except(['show']);
        Route::get('/api/templates-list', [MessageTemplateController::class, 'apiList'])->name('templates.list');
    });

    // --- ПРОФІЛЬ КОРИСТУВАЧА ---
    Route::controller(ProfileController::class)->prefix('profile')->name('profile.')->group(function () {
        Route::get('/', 'edit')->name('edit');
        Route::patch('/', 'update')->name('update');
        Route::delete('/', 'destroy')->name('destroy');
    });

    // --- ОБСЛУГОВУВАННЯ СИСТЕМИ ---
    Route::middleware('role:owner')->post('/system/cache/clear', function () {
        Artisan::call('route:clear');
        Artisan::call('config:clear');
        Artisan::call('cache:clear');
        return response()->json(['message' => 'Кеш очищено.']);
    })->name('system.cache.clear');



});

require __DIR__.'/auth.php';
require __DIR__.'/expenses.php';
