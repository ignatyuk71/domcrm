import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import http from '@/crm/api/http'
import ProductFormPage from './ProductFormPage.vue'

vi.mock('@/crm/api/http', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

describe('Перемикач дропшипінгу у формі товару', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    http.get.mockResolvedValue({ data: [] })
  })

  it.each([
    { initialProduct: null, checked: false, value: '1', path: '/products', method: null },
    { initialProduct: { id: 12, title: 'Кросівки', is_dropshipping: true }, checked: true, value: '0', path: '/products/12', method: 'PUT' },
  ])('передає значення $value у формі $path і зберігає його після помилки', async ({ initialProduct, checked, value, path, method }) => {
    const message = 'Перевірте позначку дропшипінгу.'
    http.post.mockRejectedValue({ response: { data: { errors: { is_dropshipping: [message] } } } })
    const form = mount(ProductFormPage, { props: { initialProduct }, global: { stubs: { teleport: true } } })

    try {
      await form.get('input[placeholder="Наприклад: Кросівки Nike Air Max"]').setValue('Кросівки')
      const toggle = form.get('[role="switch"]')
      expect(toggle.element.checked).toBe(checked)
      await toggle.setValue(!checked)

      await form.get('button.btn-primary-gradient').trigger('click')
      await form.get('.modal button.btn-primary-gradient').trigger('click')
      await flushPromises()

      const [url, body, config] = http.post.mock.calls[0]
      expect(url).toBe(path)
      expect(body.get('_method')).toBe(method)
      expect(body.get('is_dropshipping')).toBe(value)
      expect(config.headers['X-Product-Form']).toBe('1')
      expect(toggle.element.checked).toBe(!checked)
      expect(toggle.attributes('aria-invalid')).toBe('true')
      expect(form.get('[role="alert"]').text()).toContain(message)
    } finally {
      form.unmount()
    }
  })
})
