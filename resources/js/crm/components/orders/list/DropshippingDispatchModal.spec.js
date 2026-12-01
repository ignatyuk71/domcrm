import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils';
import Modal from './DropshippingDispatchModal.vue';
import Toast from '@/crm/components/ui/Toast.vue';
import http from '@/crm/api/http';

vi.mock('@/crm/api/http', () => ({ default: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }));
const { renderPage, getPage } = vi.hoisted(() => ({ renderPage: vi.fn(), getPage: vi.fn() }));
vi.mock('pdfjs-dist/legacy/build/pdf.mjs', () => ({
  GlobalWorkerOptions: {},
  getDocument: () => ({ promise: Promise.resolve({ getPage }), destroy: async () => {} }),
}));

const order = { id: 2, order_number: '102', ttn: '59000000000001', items: [{ id: 7, photo: '/demo/photo.jpg', title: 'Домашні капці', sku: '10-10', size: 'S', qty: 1 }] };
const recipient = { contact: '@my_partner', can_edit: true };
const pdf = new Blob(['%PDF-1.4'], { type: 'application/pdf' });
let wrapper;
let view;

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
  document.head.querySelector('meta[name="dropshipping-mac-helper"]')?.remove();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function enableMacHelper() {
  vi.stubGlobal('navigator', { platform: 'MacIntel', maxTouchPoints: 0 });
  const flag = document.createElement('meta');
  flag.name = 'dropshipping-mac-helper';
  flag.content = 'local';
  document.head.append(flag);
  return vi.spyOn(window.location, 'assign').mockImplementation(() => {});
}

describe('Відправити дроперу', () => {
  it('зберігає явний клік для відкриття застосунку й дозволяє підготувати наступну чернетку', async () => {
    const launch = enableMacHelper();
    await open();
    expect(http.post).not.toHaveBeenCalled();
    await view.get('.dispatch-send').trigger('click');
    expect(wrapper.emitted('prepare-mac')).toHaveLength(1);
    const macUrl = 'domcrm-drop://prepare?token=' + 'e'.repeat(64);
    await wrapper.setProps({ macUrl });
    expect(view.get('a.dispatch-send').attributes('href')).toBe(macUrl);
    expect(launch).not.toHaveBeenCalled();
    await view.get('.edit-contact').trigger('click');
    expect(view.find('a.dispatch-send').exists()).toBe(false);
  });

  it('пропонує повторити підготовку після помилки', async () => {
    enableMacHelper();
    await open();
    await wrapper.setProps({ macError: 'Не вдалося підготувати вкладення.' });
    expect(view.get('[role="alert"]').text()).toContain('Повторити');
    wrapper.getComponent(Toast).vm.$emit('action');
    expect(wrapper.emitted('prepare-mac')).toHaveLength(1);
  });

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
    expect(view.get('.photo-file').attributes('href')).toBe('/orders/2/dropshipping/items/7/photo');
    expect(view.get('.photo-file').attributes('download')).toBeDefined();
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
    expect(view.get('.photo-file').attributes('href')).toBe('https://shop.example/photo.jpg');
    expect(view.get('.photo-file').attributes('target')).toBe('_blank');
    expect(view.get('.photo-file').attributes('download')).toBeUndefined();
    expect(view.get('.recipient-details').text()).toContain('Власник CRM');
  });
});
