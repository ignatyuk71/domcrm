import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { createContext, runInContext } from 'node:vm';
import { Window } from 'happy-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

const view = readFileSync(resolve('resources/views/inbox/index.blade.php'), 'utf8');
const markup = view.slice(view.indexOf('<div class="ib-wrap'), view.indexOf("@push('scripts')"));
const routes = {
    'chatStatuses.list': '/api/chat-statuses',
    'inbox.conversations': '/api/inbox/conversations',
    'inbox.sync': '/api/inbox/sync',
    'orders.store': '/orders',
    'templates.list': '/api/templates',
};
const script = view.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/\{\{\s*route\('([^']+)'\)\s*\}\}/g, (_, name) => routes[name] ?? `/${name}`);

const response = (data, status = 200) => ({ ok: status < 400, status, json: async () => data });
const chat = (id, messages = [], {
    before = null, after = Math.max(0, ...messages.map(item => item.id)), hasOlder = before !== null, hasNewer = false, status = null,
} = {}) => response({
    conversation: { id, contact_name: `Клієнт ${id}`, channel: 'facebook', chat_status_id: status },
    messages,
    pagination: { before, has_more: hasOlder, after, has_newer: hasNewer },
});
const message = (id, text = `Повідомлення №${id}`) => ({
    id, text, direction: 'in', sender: 'contact', attachments: [], context: null,
    sort_at: Date.UTC(2026, 10, 29, 10, 0, id) / 1000,
});
const outgoing = (id, text) => ({ ...message(id, text), direction: 'out', sender: 'agent', sent_at_human: '29.11 10:00' });
const sent = message => response({ ok: true, message });
const panel = id => response({ customer: { first_name: 'Ім’я', last_name: 'Прізвище', phone: `050000000${id}` }, orders: [] });
const product = { id: 11, title: 'Тестовий товар', sale_price: '250.00', variants: [] };
const el = id => document.getElementById(id);
const attachmentCount = () => document.querySelectorAll('#attach-preview .ib-attach-item').length;

function deferred() {
    let resolve;
    const promise = new Promise(resolvePromise => { resolve = resolvePromise; });
    return { promise, resolve };
}

function typeDraft(text) {
    el('reply-input').value = text;
    el('reply-input').dispatchEvent(new browser.Event('input', { bubbles: true }));
}

function submitReply() {
    el('reply-form').dispatchEvent(new browser.Event('submit', { cancelable: true }));
}

function attachment(name) {
    return new browser.File(['Тестовий вміст'], name, { type: 'application/pdf' });
}

function defaultResponse(url) {
    if (/^\/api\/inbox\/conversations\/\d+\/read$/.test(url)) return response({ unread: 0 });
    const messages = url.match(/^\/api\/inbox\/conversations\/(\d+)\/messages$/);
    if (messages) return chat(Number(messages[1]));
    const details = url.match(/^\/api\/inbox\/conversations\/(\d+)\/panel$/);
    if (details) return panel(Number(details[1]));
    if (url === '/api/chat-statuses') return response([{ id: 1, name: 'Новий' }]);
    if (url.startsWith('/api/inbox/conversations?')) return response({ data: [], has_more: false });
    if (url === '/api/inbox/comments') return response({ items: [], new_count: 0 });
    if (url === '/api/templates') return response({ data: [{ title: 'Привітання', content: 'Чернетка першого діалогу' }] });
    if (url === '/products/categories') return response([]);
    if (url.startsWith('/products?')) return response({ data: [product] });
    throw new Error(`Неочікуваний запит у тесті: ${url}`);
}

let page;
let fetchMock;
let browser;
let document;
let polling;
const posts = () => fetchMock.mock.calls.filter(([url, options]) => options?.method === 'POST' && !url.endsWith('/read'));
const readAcks = () => fetchMock.mock.calls.filter(([url]) => url.endsWith('/read'))
    .map(([url, options]) => ({ url, method: options?.method, messageId: JSON.parse(options.body).message_id }));

function threadLayout() {
    const box = el('thread-messages');
    const rows = () => Array.from(box.querySelectorAll('[data-message-id]'));
    const rowHeight = 40;
    let scrollTop = 0;
    // Happy DOM не виконує розкладку, тому задаємо висоту видимої частини і реплік.
    Object.defineProperties(box, {
        clientHeight: { value: 80 },
        scrollHeight: { get: () => Math.max(80, rows().length * rowHeight) },
        scrollTop: {
            get: () => scrollTop,
            set: value => { scrollTop = Math.max(0, Math.min(value, box.scrollHeight - box.clientHeight)); },
        },
    });
    const originalRect = browser.HTMLElement.prototype.getBoundingClientRect;
    vi.spyOn(browser.HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(function () {
        if (this === box || this === el('thread')) return new browser.DOMRect(0, 0, 320, box.clientHeight);
        const index = rows().indexOf(this.closest('[data-message-id]'));
        return index === -1 ? originalRect.call(this) : new browser.DOMRect(0, index * rowHeight - scrollTop, 320, rowHeight);
    });
    return box;
}

const threadMessages = () => Array.from(el('thread-messages').querySelectorAll('[data-message-id]'), row => Number(row.dataset.messageId));

function pollInbox() {
    const [callback] = polling.mock.calls.find(([, interval]) => interval === 6000);
    return callback();
}

function visibleDocument() {
    let hidden = false;
    Object.defineProperties(document, {
        hidden: { get: () => hidden },
        visibilityState: { get: () => hidden ? 'hidden' : 'visible' },
    });
    return value => {
        hidden = !value;
        document.dispatchEvent(new browser.Event('visibilitychange'));
    };
}

const inboxView = () => el('inbox-workspace').dataset.inboxView;
const conversationButton = id => document.querySelector(`[data-inbox-conversation-id="${id}"]`);

async function loadMobileInbox() {
    browser.happyDOM.setViewport({ width: 390, height: 844 });
    fetchMock.mockImplementation(async url => {
        if (url.startsWith('/api/inbox/conversations?')) {
            const data = [1, 2].map(id => ({ id, contact_name: `Клієнт ${id}`, channel: 'facebook', chat_status_id: 1 }));
            return response({ data, has_more: false });
        }
        const messages = url.match(/^\/api\/inbox\/conversations\/(\d+)\/messages$/);
        if (messages) return chat(Number(messages[1]), [], { status: 1 });
        return defaultResponse(url);
    });
    await page.loadConversations();
}

beforeEach(() => {
    browser = new Window({ url: 'http://localhost/inbox', width: 1440, height: 900 });
    document = browser.document;
    document.head.innerHTML = '<meta name="csrf-token" content="test">';
    document.body.innerHTML = markup.replace(/\{\{--[\s\S]*?--\}\}/g, '');
    fetchMock = vi.fn(async url => defaultResponse(url));
    polling = vi.fn();
    page = createContext({
        document, window: browser, location: browser.location, fetch: fetchMock, setInterval: polling,
        Event: browser.Event, CustomEvent: browser.CustomEvent, FileReader: browser.FileReader,
        FormData: browser.FormData, Image: browser.Image, URLSearchParams: browser.URLSearchParams,
        AbortController: browser.AbortController,
    });
    // Виконуємо той самий скрипт, що й сторінка. Мережу й періодичні запити підміняємо.
    runInContext(script, page, { filename: 'inbox/index.blade.php' });
});

afterEach(async () => { await browser.close(); vi.restoreAllMocks(); });

it('на телефоні відкриває діалог зі списку та відновлює його чернетку після повернення', async () => {
    await loadMobileInbox();
    expect(inboxView()).toBe('list');

    conversationButton(1).click();
    await vi.waitFor(() => expect(el('thread-header').textContent).toContain('Клієнт 1'));
    expect(inboxView()).toBe('thread');
    expect(document.activeElement).toBe(el('inbox-mobile-back'));
    typeDraft('Чернетка з телефону');

    el('inbox-mobile-back').click();
    expect(inboxView()).toBe('list');
    expect(document.activeElement).toBe(conversationButton(1));

    await page.openConversation(1);
    expect(inboxView()).toBe('list');
    expect(document.activeElement).toBe(conversationButton(1));

    conversationButton(2).click();
    await vi.waitFor(() => expect(el('thread-header').textContent).toContain('Клієнт 2'));
    expect(el('reply-input').value).toBe('');

    el('inbox-mobile-back').click();
    conversationButton(1).click();
    await vi.waitFor(() => expect(el('reply-input').value).toBe('Чернетка з телефону'));
    expect(inboxView()).toBe('thread');
    expect(document.querySelector('.ib-status-sel').value).toBe('1');
    expect(posts()).toEqual([]);
});

it('на телефоні відкриває діалог за посиланням і повертає фокус після перегляду деталей', async () => {
    browser.happyDOM.setURL('http://localhost/inbox?conv=1');
    await loadMobileInbox();
    await vi.waitFor(() => expect(el('info').textContent).toContain('0500000001'));
    expect(inboxView()).toBe('thread');
    typeDraft('Залишити після перегляду деталей');

    el('inbox-details-open').click();
    expect(inboxView()).toBe('details');
    expect(el('inbox-details-open').getAttribute('aria-expanded')).toBe('true');
    expect(el('info').textContent).toContain('Додати замовлення');
    expect(document.activeElement).toBe(el('inbox-details-back'));

    el('inbox-details-back').click();
    expect(inboxView()).toBe('thread');
    expect(el('inbox-details-open').getAttribute('aria-expanded')).toBe('false');
    expect(document.activeElement).toBe(el('inbox-details-open'));
    expect(el('reply-input').value).toBe('Залишити після перегляду деталей');
    expect(posts()).toEqual([]);
});

it('зберігає окремі текстові чернетки та вкладення для кожного діалогу', async () => {
    await page.openConversation(1);
    await page.toggleTpl();
    page.useTpl(0);
    page.insertText('🙂');
    page.stageFile({ files: [attachment('first.pdf')] });
    expect(attachmentCount()).toBe(1);

    await page.openConversation(2);
    expect(el('reply-input').value).toBe('');
    expect(attachmentCount()).toBe(0);
    typeDraft('Чернетка другого діалогу');
    page.stageFile({ files: [attachment('second.pdf'), attachment('third.pdf')] });

    await page.openConversation(1);
    expect(el('reply-input').value).toBe('Чернетка першого діалогу🙂');
    expect(attachmentCount()).toBe(1);

    await page.openConversation(2);
    expect(el('reply-input').value).toBe('Чернетка другого діалогу');
    expect(attachmentCount()).toBe(2);
});

it('блокує форму та швидку відповідь під час завантаження іншого діалогу', async () => {
    await page.openConversation(1);
    typeDraft('Текст для першого клієнта');
    const delayed = deferred();
    fetchMock.mockImplementation(async url => url.endsWith('/2/messages') ? delayed.promise : defaultResponse(url));

    const switching = page.openConversation(2);
    const disabledWhileLoading = el('reply-input').disabled;
    el('reply-form').dispatchEvent(new browser.Event('submit', { cancelable: true }));
    page.sendLike();
    delayed.resolve(chat(2));
    await switching;

    expect(posts()).toEqual([]);
    expect(disabledWhileLoading).toBe(true);
    expect(el('reply-input').value).toBe('');
    await page.openConversation(1);
    expect(el('reply-input').value).toBe('Текст для першого клієнта');
    expect(el('reply-input').disabled).toBe(false);
});

it('після помилки відкриття зберігає попередній діалог і його чернетку', async () => {
    await page.openConversation(1);
    typeDraft('Залишити в першому діалозі');
    fetchMock.mockImplementation(async url => url.endsWith('/2/messages') ? response({}, 503) : defaultResponse(url));
    const notification = vi.fn();
    browser.addEventListener('inbox-notification', notification);

    await page.openConversation(2);

    expect(el('thread-header').textContent).toContain('Клієнт 1');
    expect(el('reply-input').value).toBe('Залишити в першому діалозі');
    expect(el('reply-input').disabled).toBe(false);
    expect(notification.mock.calls[0][0].detail.type).toBe('error');
    expect(posts()).toEqual([]);
});

it('пізнє оновлення історії першого діалогу зберігає другий відкритим', async () => {
    await page.openConversation(1);
    typeDraft('Перша чернетка');
    const refresh = deferred();
    fetchMock.mockImplementation(async url => url.endsWith('/1/refresh') ? refresh.promise : defaultResponse(url));
    const button = document.querySelector('button[onclick^="refreshConversation("]');
    const updating = page.refreshConversation(button);

    await page.openConversation(2);
    typeDraft('Друга чернетка');
    refresh.resolve(response({ ok: true, imported: 1 }));
    await updating;

    expect(posts().map(([url]) => url)).toEqual(['/api/inbox/conversations/1/refresh']);
    expect(el('thread-header').textContent).toContain('Клієнт 2');
    expect(el('reply-input').value).toBe('Друга чернетка');
    await page.openConversation(1);
    expect(el('reply-input').value).toBe('Перша чернетка');
});

it('залишає надто довге повідомлення в полі, щоб його можна було скоротити', async () => {
    await page.openConversation(1);
    const notification = vi.fn();
    browser.addEventListener('inbox-notification', notification);
    const text = '🙂'.repeat(2001);
    typeDraft(text);
    el('reply-form').dispatchEvent(new browser.Event('submit', { cancelable: true }));

    expect(posts()).toEqual([]);
    expect(el('reply-input').value).toBe(text);
    expect(el('reply-input').disabled).toBe(false);
    expect(notification.mock.calls[0][0].detail.messages[0]).toContain('2000');
});

it('одразу переносить текст у переписку, надсилає репліки послідовно і не пропускає вхідну', async () => {
    threadLayout();
    const first = deferred();
    const second = deferred();
    const history = deferred();
    const firstSent = outgoing(12, 'Перша репліка');
    const secondSent = outgoing(13, 'Друга репліка');
    fetchMock.mockImplementation(async (url, options) => {
        if (url.endsWith('/1/send')) return JSON.parse(options.body).text === firstSent.text ? first.promise : second.promise;
        if (url.endsWith('/1/messages')) return chat(1, [message(10)]);
        if (url.endsWith('/1/messages?after=10')) return history.promise;
        if (url.endsWith('/1/messages?after=13')) return chat(1, [], { after: 13 });
        return defaultResponse(url);
    });

    await page.openConversation(1);
    typeDraft(firstSent.text);
    submitReply();
    expect(el('reply-input').value).toBe('');
    expect(el('reply-input').disabled).toBe(false);
    expect(el('send-btn').querySelector('.spinner-border')).toBeNull();
    expect(document.querySelector('[data-opt]').textContent).toContain(firstSent.text);
    expect(document.querySelector('[data-opt]').textContent).toContain('Надсилається…');

    typeDraft(secondSent.text);
    submitReply();
    expect(el('reply-input').value).toBe('');
    expect(Array.from(document.querySelectorAll('[data-opt]'), row => row.textContent)).toEqual([
        expect.stringContaining(firstSent.text), expect.stringContaining(secondSent.text),
    ]);
    await new Promise(resolve => setImmediate(resolve));
    expect(posts()).toHaveLength(1);
    expect(JSON.parse(posts()[0][1].body).text).toBe(firstSent.text);

    first.resolve(sent(firstSent));
    await vi.waitFor(() => expect(threadMessages()).toEqual([10, 12]));
    await vi.waitFor(() => expect(posts()).toHaveLength(2));
    expect(JSON.parse(posts()[1][1].body).text).toBe(secondSent.text);
    second.resolve(sent(secondSent));
    await vi.waitFor(() => expect(threadMessages()).toEqual([10, 12, 13]));
    expect(document.querySelector('[data-opt]')).toBeNull();

    void pollInbox();
    await vi.waitFor(() => expect(fetchMock.mock.calls.map(([url]) => url)).toContain('/api/inbox/conversations/1/messages?after=10'));
    history.resolve(chat(1, [message(11), firstSent, secondSent]));
    await vi.waitFor(() => expect(threadMessages()).toEqual([10, 11, 12, 13]));
});

it('повторює невдалу репліку в початковому діалозі й зберігає нові чернетки', async () => {
    const first = deferred();
    const retry = deferred();
    let attempts = 0;
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/send')) return ++attempts === 1 ? first.promise : retry.promise;
        if (url.endsWith('/2/send')) return sent(outgoing(22, 'Репліка другого діалогу'));
        return defaultResponse(url);
    });

    await page.openConversation(1);
    typeDraft('Репліка для повтору');
    submitReply();
    await vi.waitFor(() => expect(posts()).toHaveLength(1));
    typeDraft('Свіжа чернетка першого діалогу');

    await page.openConversation(2);
    typeDraft('Репліка другого діалогу');
    submitReply();
    await vi.waitFor(() => expect(threadMessages()).toEqual([22]));
    typeDraft('Свіжа чернетка другого діалогу');
    first.resolve(response({ ok: false, error: 'Не вдалося надіслати' }, 502));
    await new Promise(resolve => setImmediate(resolve));
    expect(el('reply-input').value).toBe('Свіжа чернетка другого діалогу');
    expect(document.querySelector('button[data-retry-text]')).toBeNull();

    await page.openConversation(1);
    await vi.waitFor(() => expect(document.querySelector('button[data-retry-text]')).not.toBeNull());
    expect(document.querySelector('[data-opt]').textContent).toContain('Репліка для повтору');
    expect(el('reply-input').value).toBe('Свіжа чернетка першого діалогу');
    const repeat = document.querySelector('button[data-retry-text]');
    repeat.click();
    repeat.click();
    await vi.waitFor(() => expect(attempts).toBe(2));
    const retries = posts().filter(([url]) => url.endsWith('/1/send'));
    expect(retries.map(([, options]) => JSON.parse(options.body).text)).toEqual(['Репліка для повтору', 'Репліка для повтору']);
    retry.resolve(sent(outgoing(23, 'Репліка для повтору')));
    await vi.waitFor(() => expect(threadMessages()).toEqual([23]));
    expect(el('reply-input').value).toBe('Свіжа чернетка першого діалогу');
    await page.openConversation(2);
    expect(el('reply-input').value).toBe('Свіжа чернетка другого діалогу');
});

it('не повторює текст автоматично, коли мережа втратила підтвердження', async () => {
    const reply = outgoing(24, 'Повідомлення без підтвердження');
    let attempts = 0;
    fetchMock.mockImplementation(async url => {
        if (!url.endsWith('/1/send')) return defaultResponse(url);
        if (++attempts === 1) throw new TypeError('З’єднання перервалося');
        return sent(reply);
    });

    await page.openConversation(1);
    typeDraft(reply.text);
    submitReply();
    await vi.waitFor(() => expect(document.querySelector('[data-opt]').textContent).toContain('Підтвердження не отримано'));
    expect(posts()).toHaveLength(1);
    expect(el('reply-input').disabled).toBe(false);

    document.querySelector('button[data-retry-text]').click();
    await vi.waitFor(() => expect(threadMessages()).toEqual([24]));
    expect(posts()).toHaveLength(2);
});

it('вкладення з підписом чекає на попередній текст у тому самому діалозі', async () => {
    const first = deferred();
    const upload = deferred();
    fetchMock.mockImplementation(async (url, options) => {
        if (url.endsWith('/1/send-attachment')) return upload.promise;
        if (url.endsWith('/1/send')) {
            const { text } = JSON.parse(options.body);
            return text === 'Попередній текст' ? first.promise : sent(outgoing(32, text));
        }
        return defaultResponse(url);
    });

    await page.openConversation(1);
    typeDraft('Попередній текст');
    submitReply();
    await vi.waitFor(() => expect(posts()).toHaveLength(1));
    typeDraft('Підпис до вкладення');
    page.stageFile({ files: [attachment('receipt.pdf')] });
    submitReply();
    await new Promise(resolve => setImmediate(resolve));
    expect(posts()).toHaveLength(1);

    first.resolve(sent(outgoing(31, 'Попередній текст')));
    await vi.waitFor(() => expect(posts().map(([url]) => url)).toEqual([
        '/api/inbox/conversations/1/send', '/api/inbox/conversations/1/send-attachment',
    ]));
    upload.resolve(response({ ok: true }));
    await vi.waitFor(() => expect(posts().map(([url]) => url)).toEqual([
        '/api/inbox/conversations/1/send', '/api/inbox/conversations/1/send-attachment', '/api/inbox/conversations/1/send',
    ]));
    expect(JSON.parse(posts()[2][1].body).text).toBe('Підпис до вкладення');
    await vi.waitFor(() => expect(el('reply-input').value).toBe(''));
});

it('завершення надсилання файлу не зачіпає відкритий діалог та його чернетку', async () => {
    const upload = deferred();
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/send-attachment')) return upload.promise;
        if (url.endsWith('/1/send')) return response({ ok: true, message: { id: 51 } });
        return defaultResponse(url);
    });

    await page.openConversation(1);
    typeDraft('Файл для першого клієнта');
    page.stageFile({ files: [attachment('first.pdf')] });
    el('reply-form').dispatchEvent(new browser.Event('submit', { cancelable: true }));
    await vi.waitFor(() => expect(posts()).toHaveLength(1));

    await page.openConversation(2);
    typeDraft('Файл для другого клієнта');
    page.stageFile({ files: [attachment('second.pdf')] });
    upload.resolve(response({ ok: true }));
    await vi.waitFor(() => expect(posts().map(([url]) => url)).toEqual([
        '/api/inbox/conversations/1/send-attachment', '/api/inbox/conversations/1/send',
    ]));

    expect(posts()[0][1].body.get('file').name).toBe('first.pdf');
    expect(JSON.parse(posts()[1][1].body).text).toBe('Файл для першого клієнта');
    expect(el('reply-input').value).toBe('Файл для другого клієнта');
    expect(attachmentCount()).toBe(1);
    await page.openConversation(1);
    expect(el('reply-input').value).toBe('');
    expect(attachmentCount()).toBe(0);
});

it('після перемикання завершує замовлення в початковому діалозі та зберігає відкриту форму', async () => {
    const delayed = deferred();
    fetchMock.mockImplementation(async url => url.endsWith('/orders') ? delayed.promise : defaultResponse(url));

    await page.openConversation(1);
    await vi.waitFor(() => expect(el('info').textContent).toContain('0500000001'));
    page.toggleOrderForm();
    await page.openProductModal();
    await vi.waitFor(() => expect(el('prod-body').textContent).toContain(product.title));
    page.addVariant(product.id, null);
    page.closeProductModal();
    const save = page.saveOrderFromChat(document.querySelector('button[onclick^="saveOrderFromChat("]'));

    await page.openConversation(2);
    await vi.waitFor(() => expect(el('info').textContent).toContain('0500000002'));
    page.toggleOrderForm();
    page.addVariant(product.id, null);
    typeDraft('Повідомлення для другого клієнта');
    delayed.resolve(response({ ok: true, data: { id: 79 } }, 201));
    await save;

    expect(posts().map(([url]) => url)).toEqual(['/api/inbox/conversations/1/orders']);
    expect(JSON.parse(posts()[0][1].body)).toMatchObject({
        customer: { phone: '0500000001' }, items: [{ product_id: product.id, qty: 1 }],
    });
    expect(el('thread-header').textContent).toContain('Клієнт 2');
    expect(el('info').textContent).toContain(product.title);
    expect(el('reply-input').value).toBe('Повідомлення для другого клієнта');
});

it('починає з найновішої сторінки і підвантажує історію зі збереженням прокрутки', async () => {
    const box = threadLayout();
    const historyCursor = 'opaque/+=cursor';
    const requestedCursors = [];
    fetchMock.mockImplementation(async url => {
        if (url === '/api/inbox/conversations/1/messages') return chat(1, [151, 152, 153].map(id => message(id)), { before: historyCursor });
        if (url.startsWith('/api/inbox/conversations/1/messages?before=')) {
            requestedCursors.push(new URL(url, 'http://localhost').searchParams.get('before'));
            return chat(1, [148, 149, 150].map(id => message(id)));
        }
        return defaultResponse(url);
    });

    await page.openConversation(1);
    expect(threadMessages()).toEqual([151, 152, 153]);
    expect(box.scrollTop).toBe(box.scrollHeight - box.clientHeight);

    box.scrollTop = 0;
    const previousHeight = box.scrollHeight;
    el('thread-load-older').click();
    await vi.waitFor(() => expect(threadMessages()).toEqual([148, 149, 150, 151, 152, 153]));

    expect(requestedCursors).toEqual([historyCursor]);
    expect(box.scrollTop).toBe(box.scrollHeight - previousHeight);
    const olderButton = el('thread-load-older');
    expect(olderButton === null || olderButton.hidden || olderButton.classList.contains('d-none')).toBe(true);
});

it('відкидає старішу сторінку, що надійшла після переходу до іншого діалогу', async () => {
    const delayed = deferred();
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/messages')) return chat(1, [message(151)], { before: 'earlier' });
        if (url.endsWith('/1/messages?before=earlier')) return delayed.promise;
        if (url.endsWith('/2/messages')) return chat(2, [message(251)]);
        return defaultResponse(url);
    });

    await page.openConversation(1);
    const loading = page.loadOlderMessages();
    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledWith(
        '/api/inbox/conversations/1/messages?before=earlier', expect.any(Object),
    ));
    await page.openConversation(2);
    delayed.resolve(chat(1, [message(150)]));
    await loading;

    expect(el('thread-header').textContent).toContain('Клієнт 2');
    expect(threadMessages()).toEqual([251]);
});

it('опитування зливає всі нові пакети з підвантаженою історією за часом і ID', async () => {
    const box = threadLayout();
    const olderIds = [145, 146, 147, 148, 149, 150];
    const delayedOlder = { ...message(154), sort_at: message(145).sort_at };
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/messages')) return chat(1, [151, 152, 153].map(id => message(id)), { before: 'earlier' });
        if (url.endsWith('/messages?before=earlier')) return chat(1, olderIds.map(id => message(id)));
        if (url.endsWith('/messages?after=153')) return chat(1, [delayedOlder], { after: 154, hasNewer: true });
        if (url.endsWith('/messages?after=154')) return chat(1, [message(155)]);
        return defaultResponse(url);
    });

    await page.openConversation(1);
    el('thread-load-older').click();
    await vi.waitFor(() => expect(threadMessages()).toEqual([...olderIds, 151, 152, 153]));
    box.scrollTop = 40;
    const olderReply = el('thread-messages').querySelector('[data-message-id="146"]');
    const visibleOffset = olderReply.getBoundingClientRect().top;

    await pollInbox();
    await vi.waitFor(() => expect(threadMessages()).toEqual([145, 154, 146, 147, 148, 149, 150, 151, 152, 153, 155]));

    expect(fetchMock.mock.calls.map(([url]) => url).filter(url => url.includes('?after='))).toEqual([
        '/api/inbox/conversations/1/messages?after=153', '/api/inbox/conversations/1/messages?after=154',
    ]);
    expect(el('thread-messages').querySelector('[data-message-id="146"]').getBoundingClientRect().top).toBe(visibleOffset);
});

it('підтверджує прочитання тільки видимої вхідної репліки у відкритому чаті', async () => {
    const box = threadLayout();
    const setVisible = visibleDocument();
    setVisible(false);
    const initial = Array.from({ length: 8 }, (_, i) => message(201 + i));
    const arrivals = [209, 210, 211].map(id => message(id)).concat({ ...message(212), direction: 'out', sender: 'agent' });
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/messages')) return chat(1, initial);
        if (url.endsWith('/messages?after=208')) return chat(1, arrivals);
        if (url.endsWith('/messages?after=212')) return chat(1, [], { after: 212 });
        return defaultResponse(url);
    });

    await page.openConversation(1);
    expect(readAcks()).toEqual([]);

    page.setTab('comments');
    setVisible(true);
    box.dispatchEvent(new browser.Event('scroll'));
    await Promise.resolve();
    expect(readAcks()).toEqual([]);

    page.setTab('msgs');
    box.dispatchEvent(new browser.Event('scroll'));
    await vi.waitFor(() => expect(readAcks()).toEqual([
        { url: '/api/inbox/conversations/1/read', method: 'POST', messageId: 208 },
    ]));

    box.scrollTop = 0;
    await pollInbox();
    await vi.waitFor(() => expect(threadMessages().at(-1)).toBe(212));
    expect(readAcks().map(({ messageId }) => messageId)).toEqual([208]);

    box.scrollTop = box.scrollHeight;
    box.dispatchEvent(new browser.Event('scroll'));
    await vi.waitFor(() => expect(readAcks().map(({ messageId }) => messageId)).toEqual([208, 211]));
});

it('після запізнілої репліки підтверджує новішу за часом репліку з меншим ID', async () => {
    const box = threadLayout();
    const initial = Array.from({ length: 9 }, (_, i) => message(145 + i));
    const delayedOlder = { ...message(157), sort_at: initial[0].sort_at };
    fetchMock.mockImplementation(async url => {
        if (url.endsWith('/1/messages')) return chat(1, initial);
        if (url.endsWith('/messages?after=153')) return chat(1, [delayedOlder, message(156)]);
        return defaultResponse(url);
    });

    await page.openConversation(1);
    await vi.waitFor(() => expect(readAcks().map(({ messageId }) => messageId)).toEqual([153]));

    box.scrollTop = 0;
    await pollInbox();
    await vi.waitFor(() => expect(readAcks().map(({ messageId }) => messageId)).toEqual([153, 157]));

    box.scrollTop = box.scrollHeight;
    box.dispatchEvent(new browser.Event('scroll'));
    await vi.waitFor(() => expect(readAcks().map(({ messageId }) => messageId)).toEqual([153, 157, 156]));
});
