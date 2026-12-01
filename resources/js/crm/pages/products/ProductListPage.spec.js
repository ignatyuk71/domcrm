import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import http from '@/crm/api/http';
import ProductListPage from './ProductListPage.vue';

vi.mock('@/crm/api/http', () => ({ default: { get: vi.fn() } }));

const markedProduct = { id: 1, title: 'Кросівки Classic', is_dropshipping: true };
const regularProduct = { id: 2, title: 'Кросівки Street', is_dropshipping: false };
const productsResponse = (products, page = 1) => ({
    data: { data: products, current_page: page, last_page: 2, total: 3, per_page: 2 },
});

let wrapper;

beforeEach(() => {
    http.get.mockReset().mockImplementation((url, { params } = {}) => {
        if (url === '/products/categories') {
            return Promise.resolve({ data: [{ id: 7, name: 'Кросівки' }] });
        }

        const products = params.is_dropshipping === 1 ? [markedProduct] : [markedProduct, regularProduct];
        return Promise.resolve(productsResponse(products, params.page));
    });
});

afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.useRealTimers();
});

describe('Дропшипінг у списку товарів', () => {
    it('показує бейдж і застосовує швидкий фільтр разом із пошуком та категорією', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        wrapper = mount(ProductListPage);
        await flushPromises();

        const [markedRow, regularRow] = wrapper.findAll('.product-row');
        expect(markedRow.get('.product-row__name .product-dropshipping-badge').text()).toBe('Дропшипінг');
        expect(regularRow.find('.product-dropshipping-badge').exists()).toBe(false);

        const filter = wrapper.get('button[aria-pressed]');
        expect(filter.text()).toBe('Дропшипінг');
        expect(filter.attributes('aria-pressed')).toBe('false');

        const search = wrapper.get('input[placeholder="Пошук за назвою або SKU"]');
        const category = wrapper.get('.toolbar-panel select');
        await search.setValue('Classic');
        await vi.advanceTimersByTimeAsync(300);
        await flushPromises();
        await category.setValue('7');
        await flushPromises();
        await wrapper.get('.list-pagination .page-item:last-child button').trigger('click');
        await flushPromises();
        expect(http.get.mock.lastCall[1].params.page).toBe(2);

        await filter.trigger('click');
        await flushPromises();

        expect(filter.attributes('aria-pressed')).toBe('true');
        expect(http.get).toHaveBeenLastCalledWith('/products', expect.objectContaining({
            params: expect.objectContaining({ q: 'Classic', category: '7', page: 1, is_dropshipping: 1 }),
        }));
        expect(wrapper.findAll('.product-row')).toHaveLength(1);

        await wrapper.get('.btn-reset').trigger('click');
        await flushPromises();

        expect(filter.attributes('aria-pressed')).toBe('false');
        expect(search.element.value).toBe('');
        expect(category.element.value).toBe('');
        expect(http.get.mock.lastCall[1].params.page).toBe(1);
        expect(http.get.mock.lastCall[1].params.is_dropshipping).toBeUndefined();
        expect(wrapper.findAll('.product-row')).toHaveLength(2);
    });

    it('залишає актуальний список, коли попередній запит завершується пізніше', async () => {
        wrapper = mount(ProductListPage);
        await flushPromises();

        const filter = wrapper.get('button[aria-pressed]');
        let finishPreviousRequest;
        http.get.mockReturnValueOnce(new Promise((resolve) => {
            finishPreviousRequest = resolve;
        }));

        await filter.trigger('click');
        await filter.trigger('click');
        await flushPromises();
        expect(filter.attributes('aria-pressed')).toBe('false');
        expect(http.get.mock.lastCall[1].params.is_dropshipping).toBeUndefined();

        finishPreviousRequest(productsResponse([markedProduct]));
        await flushPromises();
        expect(wrapper.findAll('.product-row')).toHaveLength(2);
    });
});
