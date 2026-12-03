import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import Modal from './DropshippingDispatchModal.vue';
import Toast from '@/crm/components/ui/Toast.vue';
import http from '@/crm/api/http';

vi.mock('@/crm/api/http', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }));
const { renderPage, getPage } = vi.hoisted(() => ({ renderPage: vi.fn(), getPage: vi.fn() }));
vi.mock('pdfjs-dist/legacy/build/pdf.mjs', () => ({
  GlobalWorkerOptions: {},
  getDocument: () => ({ promise: Promise.resolve({ numPages: 1, getPage }), destroy: async () => {} }),
}));

const order = { id: 2, order_number: '102', ttn: '59000000000001', items: [{ id: 7, photo: '/demo/photo.jpg', title: 'Домашні капці', sku: '10-10', size: 'S', qty: 1 }] };
const recipient = { contact: '@my_partner', can_edit: true };
const pdf = new Blob(['%PDF-1.4'], { type: 'application/pdf' });
let wrapper;
let view;

function button(text) {
  return view.findAll('button').find(element => element.text() === text);
}

async function open(data = order) {
  wrapper = mount(Modal, { props: { order: data }, attachTo: document.body });
  await flushPromises();
  view = new DOMWrapper(document.body);
}

beforeEach(() => {
  vi.resetAllMocks();
  vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:label');
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
  renderPage.mockReturnValue({ promise: Promise.resolve() });
  getPage.mockResolvedValue({ getViewport: ({ scale }) => ({ width: 400 * scale, height: 200 * scale }), render: renderPage });
  http.get.mockImplementation(async url => ({ data: url.endsWith('/recipient') ? recipient : pdf }));
});
afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('Відправити дроперу', () => {
  it('показує фото й PDF як вкладення та готує прямий чат з чернеткою', async () => {
    await open();
    expect(view.get('dialog').attributes('open')).toBeDefined();
    expect(view.get('.dispatch-item img').attributes('src')).toBe('/demo/photo.jpg');
    expect(view.get('.dispatch-item').text()).toContain('10-10');
    expect(view.get('.dispatch-item').text()).toContain('РозмірS');
    await vi.waitFor(() => expect(renderPage).toHaveBeenCalled());
    expect(getPage).toHaveBeenCalledWith(1);
    expect(view.get('.waybill-viewer').isVisible()).toBe(true);
    expect(view.get('.waybill-heading a').attributes('href')).toBe('/orders/2/dropshipping/waybill.pdf');
    expect(view.get('.waybill-heading [download]').attributes('href')).toBe('blob:label');
    expect(view.get('.waybill-heading [download]').attributes('download')).toBe('ТТН-59000000000001.pdf');
    expect(button('Скопіювати фото')).toBeDefined();
    expect(button('Скопіювати ТТН як зображення')).toBeDefined();
    const app = new URL(view.get('a.dispatch-send').attributes('href'));
    const web = new URL(view.get('.contact-web').attributes('href'));
    expect(app.protocol).toBe('tg:');
    expect(app.host).toBe('resolve');
    expect(app.searchParams.get('domain')).toBe('my_partner');
    expect(app.href).toContain('%20');
    expect(app.href).not.toContain('+');
    expect(web.origin + web.pathname).toBe('https://t.me/my_partner');
    expect(app.searchParams.has('profile')).toBe(false);
    expect(app.searchParams.get('text')).toBe('Замовлення №102\nАртикул 10-10 · Розмір S · 1 шт.\nТТН 59000000000001');
    expect(web.searchParams.get('text')).toBe(app.searchParams.get('text'));
    expect(web.searchParams.get('text')).not.toContain('http');
    expect(http.post).not.toHaveBeenCalled();
    wrapper.unmount();
    wrapper = null;
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:label');
  });

  it('показує закупівельну ціну кожного товару за одиницю, включно з нульовою', async () => {
    const prices = [
      { cost_price: '378.50', product: { cost_price: 400, currency: 'UAH' } },
      { cost_price: null, product: { cost_price: '12.75', currency: 'EUR' } },
      { cost_price: 0, product: { cost_price: 15 } },
      { cost_price: null },
    ];
    await open({ ...order, currency: 'USD', items: prices.map((price, index) => ({
      ...order.items[0], id: index + 1, price: 799, qty: 3, ...price,
    })) });

    const shown = view.findAll('.dispatch-item').map(item => {
      const label = item.findAll('dt').find(term => term.text() === 'Закупівельна ціна');
      return label.element.nextElementSibling.textContent.trim().replace(/\s+/gu, ' ');
    });
    const unitPrice = (value, currency) => value.toLocaleString('uk-UA', { style: 'currency', currency }).replace(/\s+/gu, ' ') + ' / шт.';
    expect(shown).toEqual([unitPrice(378.50, 'UAH'), unitPrice(12.75, 'EUR'), unitPrice(0, 'USD'), '—']);
    const draft = new URL(view.get('a.dispatch-send').attributes('href')).searchParams.get('text');
    expect(draft).not.toContain('378');
  });

  it('копіює фото в оригінальному розмірі, а потім зображення ТТН окремим натисканням', async () => {
    const write = vi.spyOn(navigator.clipboard, 'write').mockImplementation(async ([item]) => {
      await item.getType('image/png');
    });
    const drawImage = vi.fn();
    vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage });
    vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(function (callback) {
      const png = new Blob([`${this.width}×${this.height}`], { type: 'image/png' });
      queueMicrotask(() => callback(png));
    });
    vi.stubGlobal('Image', class {
      naturalWidth = 1200;
      naturalHeight = 800;
      set src(value) {
        expect(value).toContain('/demo/photo.jpg');
      }
      async decode() {}
    });
    await open();
    await vi.waitFor(() => expect(view.get('.waybill-viewer').isVisible()).toBe(true));

    // Safari потребує виклику clipboard.write у межах самого натискання.
    button('Скопіювати фото').element.click();
    expect(write).toHaveBeenCalledTimes(1);
    const [[photo]] = write.mock.calls[0];
    expect(photo.types).toEqual(['image/png']);
    expect(await (await photo.getType('image/png')).text()).toBe('1200×800');
    expect(drawImage).toHaveBeenCalledOnce();
    await flushPromises();

    button('Скопіювати ТТН як зображення').element.click();
    expect(write).toHaveBeenCalledTimes(2);
    const [[waybill]] = write.mock.calls[1];
    expect(waybill.types).toEqual(['image/png']);
    expect(await (await waybill.getType('image/png')).text()).toBe('1152×576');
    expect(view.get('.waybill-heading [download]').attributes('href')).toBe('blob:label');
  });

  it.each(['відсутнє API', 'відмову в доступі'])('пояснює %s і залишає оригінальний PDF доступним', async reason => {
    if (reason === 'відсутнє API') {
      vi.spyOn(navigator, 'clipboard', 'get').mockReturnValue(undefined);
    } else {
      vi.spyOn(navigator.clipboard, 'write').mockRejectedValue(new DOMException('Denied', 'NotAllowedError'));
      vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation(callback => callback(new Blob(['PNG'], { type: 'image/png' })));
    }
    await open();
    await vi.waitFor(() => expect(view.get('.waybill-viewer').isVisible()).toBe(true));
    await button('Скопіювати ТТН як зображення').trigger('click');
    await vi.waitFor(() => expect(view.get('[role="alert"]').text()).toMatch(/копію|буфер/i));
    expect(view.get('.waybill-heading [download]').attributes('href')).toBe('blob:label');
  });

  it('повідомляє про помилку PDF і пропонує повторне завантаження', async () => {
    http.get.mockResolvedValueOnce({ data: recipient }).mockRejectedValueOnce({ response: { data: { message: 'ТТН ще не готова.' } } });
    await open();
    expect(view.find('.waybill-heading [download]').exists()).toBe(false);
    expect(wrapper.getComponent(Toast).props('messages')).toContain('ТТН ще не готова.');
    wrapper.getComponent(Toast).vm.$emit('action');
    await flushPromises();
    await vi.waitFor(() => expect(view.get('.waybill-heading [download]').attributes('href')).toBe('blob:label'));
  });

  it('залишає посилання на оригінал PDF, коли не вдалося промалювати сторінку', async () => {
    renderPage.mockImplementation(() => ({ promise: Promise.reject(new Error('render')) }));
    await open();
    await vi.waitFor(() => expect(view.get('[role="alert"]').text()).toContain('Не вдалося показати першу сторінку ТТН'));
    expect(view.get('.waybill-heading a').attributes('href')).toBe('/orders/2/dropshipping/waybill.pdf');
    expect(view.get('.waybill-viewer').isVisible()).toBe(false);
    expect(button('Скопіювати ТТН як зображення')?.element.disabled ?? true).toBe(true);
  });

  it('зберігає контакт власником і відкриває за номером саме чат', async () => {
    http.get.mockResolvedValueOnce({ data: { contact: null, can_edit: true } });
    await open();
    expect(view.get('button.dispatch-send').element.disabled).toBe(true);
    await view.get('.contact-fields input').setValue('+380 44 000 00 01');
    http.put.mockResolvedValue({ data: { contact: '+380440000001', can_edit: true } });
    await view.get('.contact-form').trigger('submit');
    await flushPromises();
    expect(http.put).toHaveBeenCalledWith('/orders/2/dropshipping/recipient', { contact: '+380 44 000 00 01' }, expect.anything());
    const app = new URL(view.get('a.dispatch-send').attributes('href'));
    expect(app.searchParams.get('phone')).toBe('380440000001');
    expect(view.get('.contact-web').attributes('href')).toContain('https://t.me/+380440000001?');
    await view.get('.edit-contact').trigger('click');
    expect(view.get('.contact-fields input').element.value).toBe('+380440000001');
    expect(view.find('a.dispatch-send').exists()).toBe(false);
    expect(http.post).not.toHaveBeenCalled();
  });

  it('зберігає введений контакт і показує помилку валідації', async () => {
    http.get.mockResolvedValueOnce({ data: { contact: null, can_edit: true } });
    await open();
    await view.get('.contact-fields input').setValue('некоректний');
    http.put.mockRejectedValue({ response: { data: { errors: { contact: ['Введіть контакт Telegram.'] } } } });
    await view.get('.contact-form').trigger('submit');
    await flushPromises();
    expect(view.get('.contact-fields input').element.value).toBe('некоректний');
    expect(view.get('.contact-fields input').attributes('aria-invalid')).toBe('true');
    expect(view.get('[role="alert"]').text()).toContain('Введіть контакт Telegram.');
  });

  it('показує оператору зовнішнє фото без форми редагування контакту', async () => {
    http.get.mockResolvedValueOnce({ data: { contact: null, can_edit: false } });
    await open({ ...order, items: [{ ...order.items[0], photo: 'https://shop.example/photo.jpg' }] });
    expect(view.find('.contact-form').exists()).toBe(false);
    expect(view.get('.dispatch-item img').attributes('src')).toBe('https://shop.example/photo.jpg');
    expect(button('Скопіювати фото')).toBeDefined();
    expect(view.get('a[href="https://shop.example/photo.jpg"]').attributes('target')).toBe('_blank');
    expect(view.get('.recipient-details').text()).toContain('Власник CRM');
  });
});
