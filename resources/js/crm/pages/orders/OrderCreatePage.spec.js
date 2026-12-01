import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { createOrder, getOrder, updateOrder } from '@/crm/api/orders';
import { fetchOrderSources } from '@/crm/api/orderSources';
import { fetchStatuses } from '@/crm/api/statuses';
import { fetchTags } from '@/crm/api/tags';
import OrderCreatePage from './OrderCreatePage.vue';
import OrderEditPage from './OrderEditPage.vue';

vi.mock('@/crm/api/orders', () => ({ createOrder: vi.fn(), getOrder: vi.fn(), updateOrder: vi.fn() }));
vi.mock('@/crm/api/orderSources', () => ({ fetchOrderSources: vi.fn() }));
vi.mock('@/crm/api/statuses', () => ({ fetchStatuses: vi.fn() }));
vi.mock('@/crm/api/tags', () => ({ fetchTags: vi.fn() }));

const customer = { first_name: 'Олена', phone: '0500000001' };
const delivery = { delivery_type: 'warehouse', city_ref: 'city', warehouse_ref: 'warehouse' };
const items = [{ product_id: 1, title: 'Піжама', qty: 1, price: 600 }];

let wrapper;

function renderOrderForm(initialOrderId = null) {
  return shallowMount(initialOrderId ? OrderEditPage : OrderCreatePage, {
    props: { initialOrderId },
    global: { stubs: { OrderMetaBlock: false, teleport: true } },
  });
}

async function saveOrder() {
  await wrapper.get('form').trigger('submit');
  const confirmButton = wrapper.findAll('.modal button').find(button => button.text() === 'Так, зберегти');
  await confirmButton.trigger('click');
  await flushPromises();
}

beforeEach(() => {
  vi.clearAllMocks();
  for (const fetchOptions of [fetchOrderSources, fetchStatuses, fetchTags]) {
    fetchOptions.mockResolvedValue({ data: { data: [] } });
  }
  createOrder.mockResolvedValue({});
  updateOrder.mockResolvedValue({});
  vi.spyOn(window, 'location', 'get').mockReturnValue({ href: '' });
});

afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
});

describe('Дропшипінг у формі замовлення', () => {
  it.each([false, true])('створює замовлення зі значенням %s', async (enabled) => {
    wrapper = renderOrderForm();
    const toggle = wrapper.get('input[role="switch"]');
    expect(toggle.element.checked).toBe(false);
    await toggle.setValue(enabled);

    wrapper.findComponent({ name: 'CustomerBlock' }).vm.$emit('update:modelValue', customer);
    wrapper.findComponent({ name: 'DeliveryBlock' }).vm.$emit('update:modelValue', delivery);
    wrapper.findComponent({ name: 'ItemsTable' }).vm.$emit('update:modelValue', items);
    await saveOrder();

    expect(createOrder).toHaveBeenCalledWith(expect.objectContaining({
      order: expect.objectContaining({ is_dropshipping: enabled }),
    }));
  });

  it('показує збережену ознаку і дозволяє вимкнути її', async () => {
    getOrder.mockResolvedValue({ data: { data: { is_dropshipping: true, customer, delivery, items } } });
    wrapper = renderOrderForm(17);
    await flushPromises();

    const toggle = wrapper.get('input[role="switch"]');
    expect(toggle.element.checked).toBe(true);
    await toggle.setValue(false);
    await saveOrder();

    expect(updateOrder).toHaveBeenCalledWith(17, expect.objectContaining({
      order: expect.objectContaining({ is_dropshipping: false }),
    }));
  });
});
