import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import http from '@/crm/api/http';
import OrderDetails from './OrderDetails.vue';
import FiscalBlock from './FiscalBlock.vue';
import DropshippingDispatchModal from './DropshippingDispatchModal.vue';

const dropOrder = { id: 21, items: [], is_dropshipping: true, status_key: 'confirmed', ttn: '20450000000001', phone: '+380000000021' };

function enableMacPreview(source = 'local', platform = 'MacIntel', maxTouchPoints = 0) {
  vi.stubGlobal('navigator', { platform, maxTouchPoints });
  const flag = document.createElement('meta');
  flag.name = 'dropshipping-mac-helper';
  flag.content = source;
  document.head.append(flag);
  vi.stubGlobal('IntersectionObserver', undefined);
}
afterEach(() => {
  document.head.querySelector('meta[name="dropshipping-mac-helper"]')?.remove();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

it.each(['local', 'production'])('готує href для першого кліку по видимому замовленню (%s)', async (source) => {
  enableMacPreview(source);
  const launch = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
  const token = 'ab'.repeat(32);
  const issue = vi.spyOn(http, 'post').mockResolvedValue({ data: { token, expires_in: 120 } });
  let intersect;
  vi.stubGlobal('IntersectionObserver', class {
    constructor(callback) { intersect = callback; }
    observe() {}
    disconnect() {}
  });
  const wrapper = shallowMount(OrderDetails, { props: { order: dropOrder } });
  try {
    await flushPromises();
    expect(issue).not.toHaveBeenCalled();
    intersect([{ isIntersecting: true }]);
    await flushPromises();
    const link = wrapper.get('a.drop-dispatch-button');
    expect(link.attributes('href')).toBe('domcrm-drop://prepare?token=' + token + (source === 'production' ? '&source=production' : ''));
    expect(link.text()).toContain('Відправити дроперу');
    expect(launch).not.toHaveBeenCalled();
    // У тесті перехоплюємо лише стандартну навігацію, щоб не відкривати системну схему.
    let defaultAllowed = false;
    link.element.addEventListener('click', event => { defaultAllowed = !event.defaultPrevented; event.preventDefault(); });
    await link.trigger('click');
    expect(defaultAllowed).toBe(true);
    expect(wrapper.findComponent(DropshippingDispatchModal).exists()).toBe(true);
    expect(issue).toHaveBeenCalledTimes(1);
    expect(launch).not.toHaveBeenCalled();
  } finally { wrapper.unmount(); }
});

it.each([['Win32', 0], ['MacIntel', 5]])('відкриває звичайний перегляд на інших пристроях (%s, %i)', async (platform, points) => {
  enableMacPreview('production', platform, points);
  const issue = vi.spyOn(http, 'post');
  const wrapper = shallowMount(OrderDetails, { props: { order: dropOrder } });
  try {
    await flushPromises();
    expect(issue).not.toHaveBeenCalled();
    await wrapper.get('button.drop-dispatch-button').trigger('click');
    expect(wrapper.findComponent(DropshippingDispatchModal).exists()).toBe(true);
  } finally { wrapper.unmount(); }
});

it('відкидає застарілу відповідь та хибний ключ і залишає доступ до попереднього перегляду', async () => {
  enableMacPreview();
  let resolveFirst;
  vi.spyOn(http, 'post').mockImplementationOnce(() => new Promise(resolve => { resolveFirst = resolve; }))
    .mockResolvedValueOnce({ data: { token: 'https://other.invalid/example', expires_in: 120 } });
  const wrapper = shallowMount(OrderDetails, { props: { order: dropOrder } });
  try {
    await flushPromises();
    expect(wrapper.get('.drop-dispatch-button').element.disabled).toBe(true);
    await wrapper.setProps({ order: { ...dropOrder, id: 22 } });
    await flushPromises();
    resolveFirst({ data: { token: 'a'.repeat(64), expires_in: 120 } });
    await flushPromises();
    expect(wrapper.find('a.drop-dispatch-button').exists()).toBe(false);
    await wrapper.get('button.drop-dispatch-button').trigger('click');
    expect(wrapper.getComponent(DropshippingDispatchModal).props('macError')).toContain('Не вдалося');
  } finally { wrapper.unmount(); }
});

it('поновлює ключ видимого замовлення до закінчення терміну дії й зупиняється після втрати ТТН', async () => {
  enableMacPreview();
  vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] });
  const issue = vi.spyOn(http, 'post')
    .mockResolvedValueOnce({ data: { token: 'a'.repeat(64), expires_in: 120 } })
    .mockResolvedValueOnce({ data: { token: 'b'.repeat(64), expires_in: 120 } });
  const wrapper = shallowMount(OrderDetails, { props: { order: dropOrder } });
  try {
    await flushPromises();
    expect(wrapper.get('a.drop-dispatch-button').attributes('href')).toContain('a'.repeat(64));
    await vi.advanceTimersByTimeAsync(119_000);
    expect(wrapper.get('a.drop-dispatch-button').attributes('href')).toContain('b'.repeat(64));
    await wrapper.setProps({ order: { ...dropOrder, ttn: '' } });
    await vi.advanceTimersByTimeAsync(120_000);
    expect(issue).toHaveBeenCalledTimes(2);
    expect(wrapper.get('button.drop-dispatch-button').element.disabled).toBe(true);
  } finally { wrapper.unmount(); }
});

it('показує відправку під месенджерами лише для дропу й відкриває її у модальному вікні', async () => {
  const wrapper = shallowMount(OrderDetails, { props: { order: { ...dropOrder, is_dropshipping: false } } });
  expect(wrapper.find('.drop-dispatch').exists()).toBe(false);
  await wrapper.setProps({ order: dropOrder });
  const button = wrapper.get('.drop-dispatch-button');
  expect(wrapper.get('.social-row').element.nextElementSibling).toBe(button.element.parentElement);
  expect(button.element.disabled).toBe(false);
  await button.trigger('click');
  expect(wrapper.getComponent(DropshippingDispatchModal).props('order').id).toBe(21);
  await wrapper.setProps({ order: { ...dropOrder, ttn: '' } });
  expect(wrapper.findComponent(DropshippingDispatchModal).exists()).toBe(false);
  wrapper.unmount();
});

it.each([
  ['new', '', 'Підтвердьте замовлення та створіть ТТН.'],
  ['in_process', '20450000000001', 'Підтвердьте замовлення.'],
  ['confirmed', '  ', 'Створіть ТТН.'],
  ['cancelled', '20450000000001', 'Відправлення недоступне для поверненого або скасованого замовлення.'],
])('пояснює блокування відправлення для статусу %s і ТТН «%s»', (status_key, ttn, reason) => {
  const wrapper = shallowMount(OrderDetails, { props: { order: { ...dropOrder, status_key, ttn } } });
  expect(wrapper.get('.drop-dispatch-button').element.disabled).toBe(true);
  expect(wrapper.get('.drop-dispatch-reason').text()).toBe(reason);
  wrapper.unmount();
});

it('відображає сплачену суму окремо й залишає фіскальні параметри незмінними', () => {
  const wrapper = shallowMount(OrderDetails, { props: { order: {
    id: 6527, order_number: '6527', external_id: '4987', total: 5, currency: 'UAH',
    items: [], tags: [], payment_status: 'paid', payment_status_label: 'Оплачено',
    payment_method_label: 'Карткою онлайн · WayForPay', paid_amount: 5, prepay_amount: 0,
    payment_transaction_id: 'txn-test',
  } } });
  expect(wrapper.text()).toContain('На сайті: #4987');
  expect(wrapper.text()).toContain('Карткою онлайн · WayForPay');
  expect(wrapper.get('.calc-group').text()).toContain('Сплачено');
  expect(wrapper.get('.total-box').text()).toContain('0,00');
  expect(wrapper.findComponent(FiscalBlock).props()).toMatchObject({ prepayAmount: 0, totalAmount: 5 });
  wrapper.unmount();
});

it.each(['new', 'in_process', 'returned', 'cancelled', 'unknown', undefined])('у деталях блокує створення ТТН для %s', async (code) => {
  const wrapper = shallowMount(OrderDetails, { props: { order: {
    id: 5980, status_key: code, status: 'В обробці', items: [], tags: [],
  } } });
  const button = wrapper.get('.btn-create-ttn');
  expect(button.attributes('aria-disabled')).toBe('true');
  expect(button.attributes('disabled')).toBeUndefined();
  expect(button.classes()).toContain('ttn-unavailable');
  await button.trigger('click');
  expect(wrapper.emitted('ttn-blocked')).toHaveLength(1);
  expect(wrapper.emitted('generate-ttn')).toBeUndefined();
  wrapper.unmount();
});

it.each(['confirmed', 'reserved', 'packing', 'packed', 'shipped', 'delivered', 'delivered_paid'])('у деталях дозволяє створення ТТН для %s', async (code) => {
  const wrapper = shallowMount(OrderDetails, { props: { order: {
    id: 5980, status_key: code, status: 'Підтверджено', items: [], tags: [],
  } } });
  expect(wrapper.get('.btn-create-ttn').attributes('aria-disabled')).toBe('false');
  await wrapper.get('.btn-create-ttn').trigger('click');
  expect(wrapper.emitted('generate-ttn')).toHaveLength(1);
  expect(wrapper.emitted('ttn-blocked')).toBeUndefined();
  wrapper.unmount();
});

it('зберігає копіювання, друк та анулювання вже наявної ТТН у статусі Новий', async () => {
  const wrapper = shallowMount(OrderDetails, { props: { order: {
    id: 5980, status_key: 'new', status: 'Новий', items: [], tags: [], ttn: '20450000000001',
  } } });
  await wrapper.get('.btn-copy').trigger('click');
  const actions = wrapper.findAll('.btn-action-light');
  await actions[0].trigger('click');
  await actions[1].trigger('click');
  expect(wrapper.emitted('copy-ttn')).toHaveLength(1);
  expect(wrapper.emitted('print-ttn')).toHaveLength(1);
  expect(wrapper.emitted('cancel-ttn')).toHaveLength(1);
  expect(wrapper.find('.btn-create-ttn').exists()).toBe(false);
  wrapper.unmount();
});
