<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Models\ChatStatus;
use App\Models\Customer;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\MetaConnection;
use App\Models\Order;
use App\Models\SavedFile;
use App\Services\Ai\AiAgentService;
use App\Services\Inbox\MessageHistory;
use App\Services\Meta\InboxReceiptStorage;
use App\Services\Meta\MetaSendService;
use App\Services\Meta\MetaSyncService;
use App\Services\Orders\OrderService;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InboxController extends Controller
{
    public function index()
    {
        // Мертві підключення Meta → червоний банер угорі чату.
        return view('inbox.index', [
            'brokenConnections' => MetaConnection::where('status', '!=', 'active')
                ->get(['id', 'page_name', 'last_error']),
        ]);
    }

    /** Сторінка-дошка: усі розмови по колонках-статусах. */
    public function board()
    {
        return view('inbox.board');
    }

    /** Імпорт історії розмов з Meta (Graph API) для всіх активних підключень. */
    public function sync(MetaSyncService $sync)
    {
        $imported = 0;
        foreach (MetaConnection::where('status', 'active')->get() as $conn) {
            $imported += $sync->syncConnection($conn);
        }

        return response()->json(['ok' => true, 'imported' => $imported]);
    }

    /** Список діалогів для лівої панелі (пачками: offset/limit + has_more). */
    public function conversations(Request $request)
    {
        $limit = min(max((int) $request->query('limit', 25), 1), 200);
        $offset = max((int) $request->query('offset', 0), 0);

        $items = InboxConversation::query()
            ->with(['connection:id,page_name,page_id', 'contact:id,name,external_id,profile_pic'])
            ->orderByDesc('last_message_at')
            ->skip($offset)
            ->take($limit + 1) // +1, щоб дізнатись чи є ще
            ->get();

        $hasMore = $items->count() > $limit;

        $data = $items->take($limit)->map(fn (InboxConversation $c) => [
            'id' => $c->id,
            'store' => $c->connection?->page_name ?? '—',
            'store_id' => $c->connection?->page_id,
            'channel' => $c->channel,
            'contact_name' => $this->contactName($c->contact?->name, $c->contact?->external_id),
            'avatar' => $this->avatarUrl($c->contact?->profile_pic),
            'last_text' => $c->last_message_text,
            'last_direction' => $c->last_message_direction,
            'last_at_human' => $this->shortTime($c->last_message_at),
            'unread' => (int) $c->unread_count,
            'chat_status_id' => $c->chat_status_id,
        ])->values();

        return response()->json(['data' => $data, 'has_more' => $hasMore]);
    }

    /**
     * Легке прев'ю останніх повідомлень для наведення на картку дошки.
     * НЕ позначає прочитаним і не тягне важке — лише останні N реплік.
     */
    public function preview(InboxConversation $conversation)
    {
        $items = $conversation->messages()
            ->latest('id')
            ->limit(10)
            ->get(['direction', 'sender', 'text', 'attachments', 'sent_at', 'created_at'])
            ->reverse()
            ->values();

        $messages = $items->map(fn (InboxMessage $m) => [
            'direction' => $m->direction,
            'sender' => $m->sender,
            'text' => $m->text,
            'has_photo' => !empty($m->attachments),
            'at' => ($m->sent_at ?? $m->created_at)?->format('d.m H:i'),
        ]);

        return response()->json([
            'name' => $this->contactName($conversation->contact?->name, $conversation->contact?->external_id),
            'messages' => $messages,
        ]);
    }

    /** Сторінка історії діалогу. */
    public function messages(Request $request, InboxConversation $conversation, InboxReceiptStorage $receipts, MessageHistory $history)
    {
        $cursor = $request->validate([
            'before' => ['sometimes', 'required', 'string', 'max:32', 'prohibits:after'],
            'after' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);
        $conversation->loadMissing(['connection:id,page_name,page_id', 'contact:id,name,external_id,profile_pic,meta_connection_id,channel']);

        [$items, $pagination] = $history->page($conversation, $cursor['before'] ?? null,
            isset($cursor['after']) ? (int) $cursor['after'] : null);

        // Цитати: mid → процитоване повідомлення (одним запитом по розмові)
        $quotedMids = $items->pluck('context.mid')->filter()->unique()->values();
        $quoted = $quotedMids->isEmpty()
            ? collect()
            : $conversation->messages()->whereIn('external_message_id', $quotedMids)->get()->keyBy('external_message_id');

        $presenter = app(\App\Services\Ai\Gpt\CommentContextPresenter::class);
        $sourceCards = $presenter->forMessages($items, $conversation);
        $activeSource = app(\App\Services\Ai\Gpt\CommentContextStore::class)->source($conversation);
        $activeSourceCard = $activeSource ? $presenter->forSource($activeSource, $conversation) : null;
        if ($activeSourceCard && isset($activeSource['_message_id'])) $sourceCards[$activeSource['_message_id']] ??= $activeSourceCard;

        $messages = $items->map(function (InboxMessage $m) use ($quoted, $sourceCards, $receipts, $conversation) {
            $ctx = null;
            $c = $m->context;
            if (isset($sourceCards[$m->id])) {
                $ctx = $sourceCards[$m->id];
            } elseif ($c && ($c['type'] ?? '') !== 'gpt_comment') {
                if (($c['type'] ?? '') === 'reply') {
                    $q = $quoted[$c['mid'] ?? ''] ?? null;
                    $qImage = $q ? collect($q->attachments ?? [])
                        ->reject($receipts->isPdfAttachment(...))
                        ->map(fn (array $attachment) => $this->attachmentUrl($attachment, $q->direction === 'in'))
                        ->first(fn ($url) => $url) : null;
                    $ctx = [
                        'type' => 'reply',
                        'text' => $q ? mb_substr((string) ($q->text ?: ($qImage ? 'фото' : 'повідомлення')), 0, 120) : 'повідомлення',
                        'image' => $qImage,
                    ];
                } else {
                    $ctx = [
                        'type' => $c['type'],
                        'image' => !empty($c['local']) ? url($c['local']) : ($c['url'] ?? null),
                        'label' => ($c['type'] ?? '') === 'story' ? 'Відповідь на сторіс' : 'Пересланий пост',
                    ];
                }
            }

            return [
                'id' => $m->id,
                'direction' => $m->direction,
                'sender' => $m->sender,
                'text' => $m->text,
                'attachments' => collect($m->attachments ?? [])->map(function (array $attachment, int $index) use ($m, $conversation, $receipts) {
                    if ($receipts->reference($attachment) !== null) {
                        return [
                            'type' => 'file',
                            'url' => route('inbox.receiptAttachment', [$conversation, $m, $index]),
                        ];
                    }

                    $incoming = $m->direction === 'in';

                    return [
                        'type' => $attachment['type'] ?? null,
                        'url' => $incoming && $receipts->isPdfAttachment($attachment)
                            ? null
                            : $this->attachmentUrl($attachment, $incoming),
                    ];
                })->values()->all(),
                'context' => $ctx,
                'sort_at' => ($m->sent_at ?? $m->created_at)?->getTimestamp() ?? 0,
                'sent_at_human' => ($m->sent_at ?? $m->created_at)?->format('d.m H:i'),
            ];
        });

        // Галочки на ОСТАННЬОМУ нашому повідомленні: прочитане клієнтом (синє) чи ні (сіре).
        $lastOut = $conversation->messages()->where('direction', 'out')->latest('id')->first();
        $lastOutRead = $lastOut && $conversation->last_read_at
            && $conversation->last_read_at->gte($lastOut->sent_at ?? $lastOut->created_at);

        return response()->json([
            'conversation' => [
                'id' => $conversation->id,
                'store' => $conversation->connection?->page_name ?? '—',
                'store_id' => $conversation->connection?->page_id,
                'conn_id' => $conversation->connection?->id,
                'channel' => $conversation->channel,
                'chat_status_id' => $conversation->chat_status_id,
                'ai_enabled' => (bool) $conversation->ai_enabled,
                'ai_active_provider' => app(\App\Services\Ai\Channels\ProviderPolicy::class)->selected(),
                'source_context' => $activeSourceCard,
                'ai_paused_until_human' => ($conversation->ai_paused_until && now()->lt($conversation->ai_paused_until))
                    ? $conversation->ai_paused_until->format('H:i')
                    : null,
                'contact_name' => $this->contactName($conversation->contact?->name, $conversation->contact?->external_id),
                'avatar' => $this->avatarUrl($conversation->contact?->profile_pic),
                'last_out_id' => $lastOut?->id,
                'last_out_read' => (bool) $lastOutRead,
                'ai_summary' => $conversation->ai_summary,
                'ai_summary_human' => $conversation->ai_summary_at?->format('d.m H:i'),
                'ai_order' => ($conversation->ai_order_summary || $conversation->ai_order_items || $conversation->ai_order_needs_iban) ? [
                    'summary' => $conversation->ai_order_summary,
                    'items' => $conversation->ai_order_items ?: [],
                    'customer_name' => $conversation->ai_order_customer_name,
                    'phone' => $conversation->ai_order_phone,
                    'address' => $conversation->ai_order_address,
                    'payment' => $conversation->ai_order_payment,
                    'needs_iban' => (bool) $conversation->ai_order_needs_iban,
                    'handled' => (bool) $conversation->ai_order_handled_at,
                    'handled_human' => $conversation->ai_order_handled_at?->format('d.m H:i'),
                ] : null,
            ],
            'messages' => $messages,
            'pagination' => $pagination,
        ]);
    }

    public function markRead(Request $request, InboxConversation $conversation, MessageHistory $history): JsonResponse
    {
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);

        return response()->json(['unread' => $history->markRead($conversation, (int) $data['message_id'])]);
    }

    /** PDF-квитанція з конкретного повідомлення в чаті. */
    public function receiptAttachment(
        InboxConversation $conversation,
        InboxMessage $message,
        string $attachment,
        InboxReceiptStorage $receipts,
    ): BinaryFileResponse {
        $record = $message->attachments[$attachment] ?? null;
        $reference = is_array($record) ? $receipts->reference($record) : null;
        $path = $reference === null ? null : $receipts->path($reference, allowLegacy: true);
        abort_unless($path !== null && is_readable($path)
            && (new \finfo(FILEINFO_MIME_TYPE))->file($path) === 'application/pdf', 404);

        return new BinaryFileResponse($path, headers: [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename=receipt.pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ], public: false, autoLastModified: false);
    }

    /** Відповісти клієнту (Send API) + зберегти вихідне. */
    public function send(Request $request, InboxConversation $conversation)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);

        $conversation->loadMissing(['connection', 'contact']);
        $conn = $conversation->connection;
        $contact = $conversation->contact;

        if (!$conn || !$contact) {
            return response()->json(['ok' => false, 'error' => 'Немає підключення або контакту'], 422);
        }

        $res = app(MetaSendService::class)->sendText($conn, $contact->external_id, $data['text']);
        if (!($res['ok'] ?? false)) {
            return response()->json(['ok' => false, 'error' => $res['error'] ?? 'Помилка відправки'], 502);
        }

        $messages = $conversation->messages();
        $attributes = ['direction' => 'out', 'sender' => 'agent'];
        $values = ['text' => $data['text'], 'sent_at' => now()];
        $externalId = $res['message_id'] ?? null;
        // Ехо Meta може зберегти цю репліку до завершення запиту на надсилання.
        $msg = $externalId === null
            ? $messages->create($attributes + $values)
            : $messages->createOrFirst($attributes + ['external_message_id' => $externalId], $values);

        $sentAt = $msg->sent_at ?? $msg->created_at;
        if ($sentAt !== null) {
            $comparison = $msg->wasRecentlyCreated ? '<=' : '<';
            InboxConversation::query()->whereKey($conversation->id)
                ->where(fn ($query) => $query->whereNull('last_message_at')->orWhere('last_message_at', $comparison, $sentAt))
                ->update([
                    'last_message_at' => $sentAt,
                    'last_message_text' => mb_substr($msg->text ?? $data['text'], 0, 480),
                    'last_message_direction' => 'out',
                ]);
        }
        $this->pauseAiAfterOperator($conversation);

        return response()->json([
            'ok' => true,
            'message' => [
                'id' => $msg->id,
                'direction' => 'out',
                'sender' => 'agent',
                'text' => $msg->text,
                'attachments' => [],
                'context' => null,
                'sort_at' => $sentAt?->getTimestamp() ?? 0,
                'sent_at_human' => $sentAt?->format('d.m H:i'),
            ],
        ]);
    }

    /** Оператор написав у розмову → ШІ відступає на N хвилин (липка пауза). */
    private function pauseAiAfterOperator(InboxConversation $conversation): void
    {
        // Оператор втрутився → прибираємо прапор «потрібен IBAN» (він уже відповідає сам).
        $data = ['ai_order_needs_iban' => false];
        $minutes = (int) (\App\Models\AiSetting::global()->operator_pause_minutes ?? 3);
        if ($minutes > 0) {
            $data['ai_paused_until'] = now()->addMinutes($minutes);
        }
        $conversation->update($data);
    }

    /** Надіслати щойно завантажений файл (фото/файл) клієнту. */
    public function sendAttachment(Request $request, InboxConversation $conversation)
    {
        // Тільки безпечні типи (інакше можна було б залити shell.php у webroot → RCE).
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,gif,mp4,mov,pdf'],
        ]);

        $file = $request->file('file');
        $mime = (string) $file->getMimeType();
        // Розширення формуємо З СЕРВЕРНОГО визначення (не з імені клієнта) і ще раз
        // звіряємо з allowlist — щоб у webroot не потрапив виконуваний файл.
        $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4', 'mov', 'pdf'];
        $ext = strtolower((string) $file->guessExtension());
        if (!in_array($ext, $allowedExt, true)) {
            return response()->json(['ok' => false, 'error' => 'Недозволений тип файлу'], 422);
        }
        $name = Str::random(24) . '.' . $ext;
        $file->move(public_path('inbox-uploads'), $name);
        $type = str_starts_with($mime, 'image/') ? 'image' : 'file';

        return $this->dispatchAttachment($conversation, $type, url('inbox-uploads/' . $name));
    }

    /** Надіслати зображення з галереї (SavedFile, вже на сервері) клієнту. */
    public function sendGallery(Request $request, InboxConversation $conversation)
    {
        $data = $request->validate(['id' => ['required', 'integer']]);
        $file = SavedFile::find($data['id']);
        if (!$file) {
            return response()->json(['ok' => false, 'error' => 'Зображення не знайдено'], 404);
        }

        $type = $file->type === 'video' ? 'video' : 'image';

        return $this->dispatchAttachment($conversation, $type, url($file->path));
    }

    /** Спільна логіка: відправити вкладення за публічним URL + зберегти вихідне повідомлення. */
    private function dispatchAttachment(InboxConversation $conversation, string $type, string $url)
    {
        $conversation->loadMissing(['connection', 'contact']);
        $conn = $conversation->connection;
        $contact = $conversation->contact;
        if (!$conn || !$contact) {
            return response()->json(['ok' => false, 'error' => 'Немає підключення або контакту'], 422);
        }

        $res = app(MetaSendService::class)->sendAttachment($conn, $contact->external_id, $type, $url);
        if (!($res['ok'] ?? false)) {
            return response()->json(['ok' => false, 'error' => $res['error'] ?? 'Помилка відправки'], 502);
        }

        InboxMessage::create([
            'inbox_conversation_id' => $conversation->id,
            'direction' => 'out',
            'sender' => 'agent',
            'external_message_id' => $res['message_id'] ?? null,
            'text' => null,
            'attachments' => [['type' => $type, 'url' => $url]],
            'sent_at' => now(),
        ]);

        $conversation->update([
            'last_message_at' => now(),
            'last_message_text' => '[вкладення]',
            'last_message_direction' => 'out',
        ]);
        $this->pauseAiAfterOperator($conversation);

        return response()->json(['ok' => true]);
    }

    /** Доповнити локальну історію новими повідомленнями з Meta. */
    public function refresh(InboxConversation $conversation, MetaSyncService $sync)
    {
        $conversation->loadMissing(['connection', 'contact']);
        if (!$conversation->connection || !$conversation->contact) {
            return response()->json(['ok' => false, 'error' => 'Немає підключення або контакту'], 422);
        }

        $imported = $sync->syncContactConversation($conversation->connection, $conversation->contact);
        if ($imported === false) {
            return response()->json(['ok' => false, 'error' => 'Facebook не відповів — чат не чіпали, спробуйте ще раз'], 502);
        }

        return response()->json(['ok' => true, 'imported' => $imported]);
    }

    /** Очистити чат: видалити всі повідомлення розмови з бази. */
    public function clear(InboxConversation $conversation)
    {
        DB::transaction(function () use ($conversation): void {
            $conversation = InboxConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $conversation->messages()->delete();
            $conversation->update([
                'last_message_at' => null,
                'last_message_text' => null,
                'last_message_direction' => null,
                'unread_count' => 0,
            ]);
        });

        return response()->json(['ok' => true]);
    }

    /** Видалити чат повністю: повідомлення + розмова + контакт. */
    public function destroy(InboxConversation $conversation)
    {
        $contact = $conversation->contact;
        $conversation->messages()->delete();
        $conversation->delete();
        $contact?->delete();

        return response()->json(['ok' => true]);
    }

    /** Права панель: привʼязаний клієнт + його замовлення. */
    public function panel(InboxConversation $conversation)
    {
        $conversation->loadMissing('contact');
        $contact = $conversation->contact;
        $customer = $contact?->customer_id ? Customer::find($contact->customer_id) : null;

        $orders = collect();
        if ($customer) {
            $orders = Order::query()
                ->where('customer_id', $customer->id)
                ->with(['statusRef:id,name,color', 'items:id,order_id,product_id,product_title,size,qty', 'items.product:id,title,main_photo_path', 'delivery:id,order_id,ttn'])
                ->withSum('items as items_total', 'total')
                ->orderByDesc('id')
                ->limit(5)
                ->get()
                ->map(fn (Order $o) => [
                    'id' => $o->id,
                    'number' => $o->order_number,
                    'status' => $o->statusRef?->name ?? $o->status,
                    'status_color' => $o->statusRef?->color,
                    'total' => (float) ($o->items_total ?? 0),
                    'date' => $o->created_at?->format('d.m.Y'),
                    'ttn' => $o->delivery?->ttn,
                    'items' => $o->items->map(fn ($it) => [
                        'title' => $it->product_title ?: $it->product?->title,
                        'size' => $it->size,
                        'qty' => (int) $it->qty,
                        'photo' => $it->product?->main_photo_url,
                    ])->values(),
                ]);
        }

        return response()->json([
            'customer' => $customer ? [
                'id' => $customer->id,
                'first_name' => $customer->first_name,
                'last_name' => $customer->last_name,
                'phone' => $customer->phone,
            ] : null,
            'orders' => $orders,
        ]);
    }

    /** Зберегти клієнта (пошук за телефоном або створення) і привʼязати до контакту чату. */
    public function attachCustomer(Request $request, InboxConversation $conversation)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:255', "regex:/^[\p{Cyrillic}'’ʼ\-\s]+$/u"],
            'last_name' => ['nullable', 'string', 'max:255', "regex:/^[\p{Cyrillic}'’ʼ\-\s]+$/u"],
            'phone' => ['required', 'string', 'max:32', 'regex:/^(\+?38)?0\d{9}$/'],
        ], [
            'first_name.regex' => 'Імʼя — лише кирилицею (укр/рос)',
            'last_name.regex' => 'Прізвище — лише кирилицею (укр/рос)',
            'phone.regex' => 'Телефон у форматі 0XXXXXXXXX або +380XXXXXXXXX',
        ]);

        $customer = Customer::firstOrCreate(
            ['phone' => trim($data['phone'])],
            ['first_name' => $data['first_name'] ?? null, 'last_name' => $data['last_name'] ?? null]
        );

        if (!$customer->first_name && !empty($data['first_name'])) {
            $customer->update([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'] ?? $customer->last_name,
            ]);
        }

        $conversation->loadMissing('contact');
        $conversation->contact?->update(['customer_id' => $customer->id]);

        return response()->json(['ok' => true, 'customer_id' => $customer->id]);
    }

    /** Створити замовлення та привʼязати клієнта до вихідного діалогу однією транзакцією. */
    public function storeOrder(StoreOrderRequest $request, InboxConversation $conversation, OrderService $orders): JsonResponse
    {
        $data = $request->validated();
        if (PhoneNormalizer::normalize($data['customer']['phone'] ?? null) === null) {
            throw ValidationException::withMessages(['customer.phone' => 'Вкажіть телефон клієнта.']);
        }

        $order = DB::transaction(function () use ($conversation, $data, $request, $orders): Order {
            $conversation = InboxConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $contact = $conversation->contact()->lockForUpdate()->firstOrFail();
            $data['order']['source'] = $conversation->channel === 'instagram' ? 'instagram' : 'facebook';
            unset($data['order']['source_id']);

            $order = $orders->create($data, $request->user()->id);
            $contact->update(['customer_id' => $order->customer_id]);
            if ($statusId = ChatStatus::where('code', 'order')->value('id')) {
                $conversation->update(['chat_status_id' => $statusId]);
            }

            return $order;
        });

        return response()->json(['data' => ['id' => $order->id]], 201);
    }

    /** Увімкнути/вимкнути AI-агента для цієї розмови. Увімкнення знімає липку паузу. */
    public function setAi(Request $request, InboxConversation $conversation)
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        InboxConversation::whereKey($conversation->id)->update([
            'ai_enabled' => $data['enabled'],
            'ai_provider_version' => \Illuminate\Support\Facades\DB::raw('ai_provider_version + 1'),
            'ai_paused_until' => $data['enabled'] ? null : $conversation->ai_paused_until,
        ]);

        return response()->json(['ok' => true]);
    }

    /** Скинути памʼять ШІ: агент читає розмову лише з цього моменту (повідомлення в чаті лишаються). */
    public function resetAiContext(InboxConversation $conversation)
    {
        $lastId = (int) $conversation->messages()->max('id');
        InboxConversation::whereKey($conversation->id)->update(['ai_context_after_id' => $lastId ?: null, 'ai_checkout_data' => null, 'ai_checkout_active' => false,
            'ai_provider_version' => \Illuminate\Support\Facades\DB::raw('ai_provider_version + 1')]);

        return response()->json(['ok' => true]);
    }

    /** Скласти/оновити підсумок розмови для панелі («Про що тут»). */
    public function aiSummary(InboxConversation $conversation, AiAgentService $agent)
    {
        try {
            $summary = app(\App\Services\Ai\Channels\Dispatcher::class)->summarize($conversation);
        } catch (\App\Services\Ai\Channels\ProviderUnavailable|\App\Services\Ai\Gpt\GptFailure $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AI summary failed', ['conversation' => $conversation->id, 'error' => $e->getMessage()]);
            return response()->json(['ok' => false, 'error' => 'Підсумок не створено. Повторіть спробу.'], 422);
        }
        if ($summary === null) {
            return response()->json(['ok' => false, 'error' => 'Не вдалося скласти підсумок'], 422);
        }

        return response()->json([
            'ok' => true,
            'summary' => $summary,
            'summary_human' => $conversation->ai_summary_at?->format('d.m H:i'),
        ]);
    }

    /** Менеджер обробив замовлення від ШІ — прибрати позначку «нове». */
    public function markAiOrderHandled(InboxConversation $conversation)
    {
        if (!$conversation->ai_order_handled_at) {
            $conversation->update(['ai_order_handled_at' => now()]);
        }

        return response()->json(['ok' => true, 'handled_human' => $conversation->ai_order_handled_at?->format('d.m H:i')]);
    }

    /** Змінити статус чату для розмови. */
    public function setStatus(Request $request, InboxConversation $conversation)
    {
        $data = $request->validate(['chat_status_id' => ['nullable', 'integer', 'exists:chat_statuses,id']]);
        $conversation->update(['chat_status_id' => $data['chat_status_id'] ?? null]);

        return response()->json(['ok' => true]);
    }

    /** Статуси, що показуються на дошці замовлень (лише робочі). */
    private const BOARD_STATUS_CODES = ['needs_human', 'in_progress', 'order', 'ai_order'];

    /** Дані для дошки замовлень: колонки-статуси з картками розмов. */
    public function boardData()
    {
        $statuses = ChatStatus::whereIn('code', self::BOARD_STATUS_CODES)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'code', 'name', 'color']);
        $statusIds = $statuses->pluck('id')->all();

        // Точні лічильники по кожній колонці.
        $counts = [];
        foreach (
            InboxConversation::selectRaw('chat_status_id as sid, COUNT(*) as n')
                ->whereIn('chat_status_id', $statusIds)
                ->groupBy('sid')->get() as $row
        ) {
            $counts[(int) $row->sid] = (int) $row->n;
        }

        $convs = InboxConversation::query()
            ->whereIn('chat_status_id', $statusIds)
            ->with(['connection:id,page_name', 'contact:id,name,external_id,profile_pic'])
            ->orderByDesc('last_message_at')
            ->limit(800)
            ->get();

        $perColumn = 80;
        $grouped = [];
        foreach ($convs as $c) {
            $key = (int) $c->chat_status_id;
            if (count($grouped[$key] ?? []) >= $perColumn) {
                continue;
            }
            $grouped[$key][] = $this->boardCard($c);
        }

        $columns = $statuses->map(fn (ChatStatus $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'color' => $s->color ?: '#94a3b8',
            'count' => $counts[$s->id] ?? 0,
            'cards' => $grouped[$s->id] ?? [],
        ])->values()->all();

        return response()->json(['columns' => $columns]);
    }

    /** Одна картка для дошки. */
    private function boardCard(InboxConversation $c): array
    {
        $isAiOrder = filled($c->ai_order_summary);
        $snippet = $isAiOrder
            ? (string) $c->ai_order_summary
            : (string) ($c->last_message_text ?? '');

        return [
            'id' => $c->id,
            'status_id' => $c->chat_status_id,
            'name' => $this->contactName($c->contact?->name, $c->contact?->external_id),
            'avatar' => $this->avatarUrl($c->contact?->profile_pic),
            'channel' => $c->channel,
            'phone' => $isAiOrder ? $c->ai_order_phone : null,
            'snippet' => Str::limit(trim($snippet), 90),
            'is_ai_order' => $isAiOrder,
            'needs_iban' => (bool) $c->ai_order_needs_iban,
            'handled' => (bool) $c->ai_order_handled_at,
            'time' => $this->shortTime($c->last_message_at),
        ];
    }

    /** Проксі аватара сторінки (Graph picture) — фб не віддає картинку без токена, тому тягнемо з токеном на сервері. */
    public function pageAvatar(MetaConnection $connection)
    {
        $url = Cache::remember("page_pic_{$connection->id}", 3600, function () use ($connection) {
            $ver = config('services.meta.graph_version', 'v21.0');
            $r = Http::get("https://graph.facebook.com/{$ver}/{$connection->page_id}/picture", [
                'redirect' => 'false',
                'type' => 'square',
                'width' => 160,
                'height' => 160,
                'access_token' => $connection->page_access_token,
            ]);

            return $r->ok() ? $r->json('data.url') : null;
        });

        abort_unless($url, 404);

        return redirect()->away($url);
    }

    /** Компактний відносний час як у ФБ: щойно / 8 хв / 2 год / 3 дн / 05.06. */
    private function shortTime($time): ?string
    {
        if (!$time) {
            return null;
        }

        $sec = (int) abs($time->diffInSeconds(now()));

        return match (true) {
            $sec < 60 => 'щойно',
            $sec < 3600 => intdiv($sec, 60) . ' хв',
            $sec < 86400 => intdiv($sec, 3600) . ' год',
            $sec < 604800 => intdiv($sec, 86400) . ' дн',
            default => $time->format('d.m'),
        };
    }

    /** Коментарі під постами (вкладка «Коментарі»). */
    public function comments(Request $request)
    {
        $channel = $request->query('channel');

        $comments = \App\Models\InboxComment::query()
            ->with('connection:id,page_name')
            ->when(in_array($channel, ['facebook', 'instagram'], true), fn ($q) => $q->where('channel', $channel))
            ->orderByDesc('commented_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();
        $sourceCards = app(\App\Services\Ai\Gpt\CommentContextPresenter::class)->forComments($comments);
        $items = $comments->map(fn (\App\Models\InboxComment $c) => [
                'id' => $c->id,
                'channel' => $c->channel,
                'store' => $c->connection?->page_name ?? '—',
                'from_name' => $c->from_name ?: ('Користувач ' . substr($c->from_id, -6)),
                'text' => $c->text,
                'post_excerpt' => $c->post_excerpt,
                'post_image' => $c->post_image ? url($c->post_image) : null,
                'status' => $c->status,
                'matched_group' => $c->matched_group_name,
                'source_context' => $sourceCards[$c->id] ?? null,
                'conversation_id' => $sourceCards[$c->id]['conversation_id'] ?? null,
                'at_human' => ($c->commented_at ?? $c->created_at)?->diffForHumans(),
            ]);

        return response()->json([
            'items' => $items,
            'new_count' => \App\Models\InboxComment::where('status', 'new')->count(),
        ]);
    }

    /** Приватна відповідь на коментар → людині в Messenger/Direct. */
    public function commentDm(Request $request, \App\Models\InboxComment $comment)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:1900']]);

        if ($comment->status === 'dm_sent') {
            return response()->json(['ok' => false, 'error' => 'На цей коментар уже відповідали в директ (Meta дозволяє лише раз)'], 422);
        }

        $conn = $comment->connection;
        if (!$conn) {
            return response()->json(['ok' => false, 'error' => 'Немає підключення'], 422);
        }

        $res = app(MetaSendService::class)->sendPrivateReply($conn, $comment->comment_id, $data['text']);
        if (!($res['ok'] ?? false)) {
            return response()->json(['ok' => false, 'error' => $res['error'] ?? 'Помилка відправки'], 502);
        }

        $comment->update(['status' => 'dm_sent', 'dm_message_id' => $res['message_id'] ?? null]);

        return response()->json(['ok' => true]);
    }

    /** Видалити коментар з CRM (тестовий/видалений в Instagram вручну тощо). */
    public function destroyComment(\App\Models\InboxComment $comment)
    {
        $comment->delete();

        return response()->json(['ok' => true]);
    }

    /** Розмова, де лежить наша приватна відповідь на цей коментар (по mid з еха). */
    public function commentConversation(\App\Models\InboxComment $comment)
    {
        $card = app(\App\Services\Ai\Gpt\CommentContextPresenter::class)->forComments(collect([$comment]));
        $conversationId = $card[$comment->id]['conversation_id'] ?? null;

        return response()->json(['conversation_id' => $conversationId]);
    }

    private function contactName(?string $name, ?string $externalId): string
    {
        if ($name) {
            return $name;
        }

        return $externalId ? ('Клієнт ' . substr($externalId, -6)) : 'Клієнт';
    }

    /** Локальна копія вкладення або посилання на медіа відомого типу. */
    private function attachmentUrl(array $attachment, bool $incoming): ?string
    {
        if (!empty($attachment['local'])) {
            return url($attachment['local']);
        }

        // Поки тип завантажених байтів невідомий, посилання на вхідне вкладення може розкрити квитанцію.
        $type = strtolower(trim((string) ($attachment['type'] ?? '')));
        if ($incoming && in_array($type, ['', 'file', 'application/octet-stream'], true)) {
            return null;
        }

        return $attachment['url'] ?? null;
    }

    /**
     * Аватарка контакта: локальний файл (inbox-avatars/…) → абсолютний url
     * з нашого домену; старий http-лінк CDN Meta віддаємо як є.
     */
    private function avatarUrl(?string $pic): ?string
    {
        if (!$pic) {
            return null;
        }

        return str_starts_with($pic, 'http') ? $pic : url($pic);
    }
}
