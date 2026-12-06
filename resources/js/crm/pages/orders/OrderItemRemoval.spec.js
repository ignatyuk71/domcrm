import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import http from '@/crm/api/http';
import ItemsTable from '@/crm/components/orders/ItemsTable.vue';
import OrderCreatePage from './OrderCreatePage.vue';
import OrderEditPage from './OrderEditPage.vue';

vi.mock('@/crm/api/http', () => ({ default: { get: vi.fn(), post: vi.fn(), put: vi.fn() } }));

const orderId = 45;
const customer = { first_name: 'Олена', last_name: 'Тестова', phone: '380501234567' };
const delivery = { delivery_type: 'warehouse', city_ref: 'city', warehouse_ref: 'warehouse' };
const items = [
  { id: 11, sku: 'A', title: 'Піжама', size: 'M', qty: 2, price: 600 },
  { id: 22, sku: 'B', title: 'Халат', size: 'L', qty: 1, price: 750 },
  { id: 33, sku: 'C', title: 'Футболка', size: 'S', qty: 1, price: 400 },
];
let wrapper;

async function openForm(component, initialOrderId = null) {
  wrapper = mount(component, {
    props: { initialOrderId },
    global: {
      stubs: {
        teleport: true,
        CustomerBlock: true,
        CustomerOrderHistory: true,
        OrderMetaBlock: true,
        OrderStatusHistory: true,
        PaymentBlock: true,
        DeliveryBlock: true,
      },
    },
  });
  await flushPromises();
}

const rows = () => wrapper.findComponent(ItemsTable).findAll('.item-row');
const itemTitles = () => rows().map(row => row.get('input[placeholder="Назва товару"]').element.value);
const confirmButton = () => wrapper.get('.modal .btn-primary-gradient');
const restoreButton = (scope, title) => scope.get(`button[aria-label="Повернути в кошик: ${title}"]`);

async function remove(title) {
  await wrapper.get(`button[aria-label="Видалити: ${title}"]`).trigger('click');
}

async function openConfirmation() {
  await wrapper.get('button.btn-primary-gradient').trigger('click');
}

async function confirmSave() {
  await confirmButton().trigger('click');
  await flushPromises();
}

beforeEach(() => {
  vi.clearAllMocks();
  http.get.mockImplementation(async url => {
    if (url === `/orders/${orderId}`) {
      return { data: { data: { id: orderId, customer, delivery, items } } };
    }
    if (url === '/products') {
      return { data: [{ id: 99, title: 'Светр', sku: 'X', sale_price: 900 }] };
    }
    return { data: [] };
  });
  http.post.mockResolvedValue({});
  http.put.mockResolvedValue({});
  vi.spyOn(window, 'location', 'get').mockReturnValue({ href: '' });
});

afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
});

describe.each([
  ['Форма створення із завантаженим замовленням', OrderCreatePage],
  ['Форма редагування', OrderEditPage],
])('%s', (_name, component) => {
  it('вимикає мінус на одиниці та повертає прибрану позицію з підтвердження', async () => {
    await openForm(component, orderId);
    const firstItem = rows()[0];
    const minus = firstItem.get('button[aria-label="Зменшити кількість"]');
    expect(minus.element.disabled).toBe(false);

    await minus.trigger('click');
    expect(firstItem.get('input[min="1"]').element.value).toBe('1');
    expect(minus.element.disabled).toBe(true);
    await minus.trigger('click');
    expect(itemTitles()).toEqual(['Піжама', 'Халат', 'Футболка']);

    await remove('Піжама');
    expect(itemTitles()).toEqual(['Халат', 'Футболка']);
    await openConfirmation();
    expect(confirmButton().text()).toBe('Зберегти й видалити');
    expect(wrapper.get('.modal li').text()).toContain('Піжама');
    expect(http.put).not.toHaveBeenCalled();

    await restoreButton(wrapper.get('.modal'), 'Піжама').trigger('click');
    expect(itemTitles()).toEqual(['Піжама', 'Халат', 'Футболка']);
    expect(confirmButton().text()).toBe('Так, зберегти');
    await confirmSave();

    const [url, payload] = http.put.mock.lastCall;
    expect(url).toBe(`/orders/${orderId}`);
    expect(payload.items.map(item => item.id)).toEqual([11, 22, 33]);
    expect(payload.items[0].qty).toBe(1);
    expect(payload.deleted_item_ids).toEqual([]);
  });

  it('відновлює порядок рядків і передає лише підтверджені видалення', async () => {
    await openForm(component, orderId);
    const form = wrapper.get('form');
    await remove('Халат');
    await remove('Піжама');
    expect(itemTitles()).toEqual(['Футболка']);
    await restoreButton(form, 'Халат').trigger('click');
    await restoreButton(form, 'Піжама').trigger('click');
    expect(itemTitles()).toEqual(['Піжама', 'Халат', 'Футболка']);

    await remove('Халат');
    await openConfirmation();
    expect(wrapper.get('.modal li').text()).toContain('Халат');
    expect(http.put).not.toHaveBeenCalled();
    await confirmSave();

    const payload = http.put.mock.lastCall[1];
    expect(payload.items.map(item => item.id)).toEqual([11, 33]);
    expect(payload.deleted_item_ids).toEqual([22]);
  });
});

it('дозволяє повернути останній товар у кошик нового замовлення', async () => {
  await openForm(OrderCreatePage);
  wrapper.findComponent({ name: 'CustomerBlock' }).vm.$emit('update:modelValue', customer);
  wrapper.findComponent({ name: 'DeliveryBlock' }).vm.$emit('update:modelValue', delivery);
  const table = wrapper.findComponent(ItemsTable);
  await table.get('button.btn-primary').trigger('click');
  await flushPromises();
  await table.get('.product-group-head').trigger('click');
  await table.get('.product-card').trigger('click');
  await table.get('.offcanvas-backdrop').trigger('click');

  await remove('Светр');
  expect(rows()).toHaveLength(0);
  expect(wrapper.get('form li').text()).toContain('Светр');
  await restoreButton(wrapper.get('form'), 'Светр').trigger('click');
  expect(itemTitles()).toEqual(['Светр']);

  await openConfirmation();
  expect(confirmButton().text()).toBe('Так, зберегти');
  await confirmSave();

  const payload = http.post.mock.lastCall[1];
  expect(payload.items).toMatchObject([{ product_id: 99, title: 'Светр', qty: 1 }]);
  expect(payload).not.toHaveProperty('deleted_item_ids');
});
