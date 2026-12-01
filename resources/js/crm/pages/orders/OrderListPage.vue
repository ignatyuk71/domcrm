<template>
  <section class="workspace">
    <div class="toast-container position-fixed top-50 start-50 translate-middle p-3" style="z-index: 1080;">
      <div
        v-if="commentNotice.message"
        class="toast show"
        :class="`text-bg-${commentNotice.type}`"
        style="opacity: 0.9;"
        role="alert"
        aria-live="assertive"
        aria-atomic="true"
      >
        <div class="d-flex">
          <div class="toast-body">{{ commentNotice.message }}</div>
          <button
            type="button"
            class="btn-close btn-close-white me-2 m-auto"
            aria-label="Close"
            @click="commentNotice.message = ''"
          ></button>
        </div>
      </div>
    </div>

    <OrdersTopbar
      v-model:search="filters.search"
      :search-invalid="searchInvalid"
      :dropshipping-active="filters.is_dropshipping"
      :status-chips="statusChips"
      :is-status-active="isStatusActive"
      :hold-filter-enabled="true"
      :hold-filter-active="holdFilterActive"
      :hold-filter-days="holdFilterDays"
      :hold-filter-options="holdFilterOptions"
      @search="handleSearch"
      @toggle-dropshipping="toggleDropshippingFilter"
      @toggle-status="toggleStatus"
      @toggle-reservation="toggleReservation"
      @toggle-hold="toggleHoldFilter"
      @update:hold-days="updateHoldDays"
    />

    <Toast v-bind="toast" @close="closeToast" @action="runAction" />

    <div class="card border-0 shadow-sm overflow-hidden">
      <OrdersTable
        :orders="orders"
        :copied-ttn="copiedTtn"
        :expanded-rows="expandedRows"
        :deleting-id="deletingId"
        :loading="loading"
        :hold-filter-days="holdFilterDays"
        :tag-editor="tagEditor"
        @toggle-row="toggleRow"
        @delete="handleDelete"
        :status-editor="statusEditor"
        @copy-ttn="copyTtn"
        @generate-ttn="generateTtn"
        @ttn-blocked="showTtnStatusWarning"
        @print-ttn="printTtn"
        @cancel-ttn="handleCancelTtn"
        @refresh-delivery="refreshDeliveryStatus"
        @open-customer="openCustomer"
        @save-comment="saveComment"
      />

      <OrdersPagination
        :meta="meta"
        :per-page="filters.per_page"
        :per-page-options="perPageOptions"
        @change-page="changePage"
        @update:per-page="updatePerPage"
      />
    </div>


    <CustomerQuickView
      :open="customerPanelOpen"
      :data="customerData"
      :loading="customerLoading"
      :error="customerError"
      @close="closeCustomerPanel"
    />
  </section>
</template>

<script setup>
import { paymentSummary } from '@/crm/utils/orderPayment';
import { onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';
import OrdersTable from '@/crm/components/orders/list/OrdersTable.vue';
import OrdersTopbar from '@/crm/components/orders/list/OrdersTopbar.vue';
import OrdersPagination from '@/crm/components/orders/list/OrdersPagination.vue';
import CustomerQuickView from '@/crm/components/orders/list/CustomerQuickView.vue';
import Toast from '@/crm/components/ui/Toast.vue';
import { listOrders, deleteOrder, updateOrderComment } from '@/crm/api/orders';
import { useOrderTags } from '@/crm/composables/useOrderTags';
import { applyOrderStatus, useOrderStatuses } from '@/crm/composables/useOrderStatuses';
import { getCustomer } from '@/crm/api/customers';
import { useTtnCopy } from '@/crm/composables/useTtnCopy';
import { useToast } from '@/crm/composables/useToast';
import { canCreateTtn, ttnErrorMessages, ttnStatusWarning } from '@/crm/utils/orderTtn';
import {
  buildPhotoUrl,
  paymentLabels,
  statusLabels,
} from '@/crm/utils/orderDisplay';

const orders = ref([]);
const statusEditor = useOrderStatuses((id) => orders.value.find((order) => String(order.id) === String(id)), updateStatusCounts);
const tagEditor = useOrderTags((id) => orders.value.find((order) => String(order.id) === String(id)));
const { copiedTtn, copyTtn } = useTtnCopy();
const { toast, showToast, closeToast, runAction } = useToast();
const searchInvalid = ref(false);
const expandedRows = ref(new Set());
const loading = ref(false);
const deletingId = ref(null);
const customerPanelOpen = ref(false);
const customerLoading = ref(false);
const customerError = ref('');
const customerData = ref(null);
const commentNotice = reactive({ type: 'success', message: '' });
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const statusCounts = ref({});
const holdFilterOptions = [3, 4, 5, 6];
const holdFilterDays = ref(3);
const holdFilterActive = ref(false);
const filters = reactive({
  search: '',
  is_dropshipping: false,
  statuses: [],
  payment_status: '',
  delivery_hold_days: null,
  page: 1,
  per_page: 30,
});
const perPageOptions = [15, 30, 60];
let searchTimer;
let listRequestId = 0;
let listController;

const statusChips = ref([{ value: '', label: 'Всі', icon: 'bi-grid', color: null }]);
const countableStatusCodes = new Set(['new', 'in_process', 'confirmed', 'reserved', 'packing', 'packed', 'shipped', 'delivered']);

function buildStatusChips() {
  const hiddenStatusCodes = new Set(['cancelled', 'canceled']);
  const hiddenStatusNames = new Set(['Скасовано']);

  statusChips.value = [
    { value: '', label: 'Всі', icon: 'bi-grid', color: null },
    ...statusEditor.statuses
      .filter((status) => !hiddenStatusCodes.has(status.code) && !hiddenStatusNames.has(status.name))
      .map((status) => {
        const count = countableStatusCodes.has(status.code)
          ? (statusCounts.value[status.id] ?? 0)
          : null;
        const label = countableStatusCodes.has(status.code)
          ? `${status.name} · ${count}`
          : status.name;

        return {
          value: status.id,
          code: status.code,
          label,
          icon: status.icon,
          color: status.color,
        };
      }),
  ];
}

/** ГЕНЕРАЦІЯ ТТН */
function showTtnStatusWarning(order) {
  showToast({ title: 'Створення ТТН недоступне', messages: [ttnStatusWarning(order)], type: 'warning', duration: 0 });
}

function showTtnError(order, payload, fallback) {
  const messages = ttnErrorMessages(payload, fallback);
  const orderId = order.id;
  showToast({
    title: 'Не вдалося створити ТТН', messages, type: 'error', duration: 0,
    actionLabel: 'Повторити', onAction: () => {
      // Повтор використовує актуальні дані після перезавантаження списку.
      const current = orders.value.find((item) => String(item.id) === String(orderId));
      if (current) return generateTtn(current);
      showToast({
        title: 'Повторне створення ТТН недоступне', type: 'error', duration: 0,
        messages: [...messages, 'Замовлення більше не відображається у списку. Оновіть список або відкрийте картку замовлення.'],
      });
    },
  });
}

async function generateTtn(order) {
  if (!order?.id || order.loadingTtn || order.ttn) return;
  if (!canCreateTtn(order)) {
    showTtnStatusWarning(order);
    return;
  }

  order.loadingTtn = true;
  try {
    const deliveryType = order?.delivery?.delivery_type || order?.delivery_type || 'warehouse';
    const endpoint = deliveryType === 'courier'
      ? `/orders/${order.id}/generate-ttn-courier`
      : `/orders/${order.id}/generate-ttn`;
    const response = await fetch(endpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
        Accept: 'application/json',
      },
    });

    const result = await response.json();

    if (response.ok !== false && (result.success || result.ttn)) {
      const ttn = result.ttn || result.data?.[0]?.IntDocNumber;
      const ref = result.ref || result.data?.[0]?.Ref;

      order.ttn = ttn;
      order.ttn_ref = ref;

      showToast({ title: 'ТТН створено', messages: [`ТТН ${ttn} створена успішно!`], type: 'success' });
    } else {
      showTtnError(order, result);
    }
  } catch (error) {
    console.error(error);
    showTtnError(order, error.response?.data, error.message || 'Помилка сервера при створенні ТТН');
  } finally {
    order.loadingTtn = false;
  }
}

/** АНУЛЮВАННЯ ТТН */
async function handleCancelTtn(order) {
  if (!order.ttn) return;
  if (!confirm('Ви впевнені, що хочете анулювати ТТН у системі Нової Пошти?')) return;

  order.loadingTtn = true;
  try {
    const response = await axios.post(`/orders/${order.id}/cancel-ttn`);

    if (response.data.success) {
      order.ttn = null;
      order.ttn_ref = null;
      alert('ТТН успішно анульовано');
    }
  } catch (error) {
    console.error(error);
    alert(error.response?.data?.message || 'Помилка при анулюванні ТТН');
  } finally {
    order.loadingTtn = false;
  }
}

/** ДРУК ТТН */
async function printTtn(order) {
  if (!order.ttn) return;
  try {
    const response = await axios.get(`/orders/${order.id}/print-ttn`);
    if (response.data.success && response.data.print_url) {
      window.open(response.data.print_url, '_blank');
    } else {
      alert('Не вдалося отримати посилання на друк');
    }
  } catch (error) {
    console.error(error);
    alert('Помилка при спробі друку');
  }
}

async function refreshDeliveryStatus(order) {
  if (!order?.id || order.refreshingDelivery) return;
  order.refreshingDelivery = true;
  try {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const response = await axios.post(
      `/orders/${order.id}/track-delivery`,
      {},
      csrf ? { headers: { 'X-CSRF-TOKEN': csrf } } : undefined
    );
    const data = response.data || {};
    if (data.order_status) applyOrderStatus(order, data.order_status);
    order.delivery_status = data.delivery_status_label || order.delivery_status;
    order.delivery_status_code = data.delivery_status_code || order.delivery_status_code;
    if (Object.hasOwn(data, 'delivery_status_description')) {
      order.delivery_status_description = data.delivery_status_description || '';
    }
    order.delivery_status_color = data.delivery_status_color ?? order.delivery_status_color;
    order.delivery_status_icon = data.delivery_status_icon ?? order.delivery_status_icon;
    order.delivery_status_updated_at = data.delivery_status_updated_at || order.delivery_status_updated_at;
    order.last_tracked_at = data.last_tracked_at || order.last_tracked_at;
    if (data.warehouse_entered_at) {
      order.delivery_status_entered_at = data.warehouse_entered_at;
      order.delivery_hold_days = calcHoldDays(data.warehouse_entered_at);
    } else if (order.delivery_status_code !== 'at_warehouse') {
      order.delivery_hold_days = null;
      order.delivery_status_entered_at = '';
    }
  } catch (error) {
    console.error('Не вдалося оновити статус доставки', error);
    alert(error.response?.data?.message || 'Не вдалося оновити статус доставки');
  } finally {
    order.refreshingDelivery = false;
  }
}

async function fetchData() {
  clearTimeout(searchTimer);
  const requestId = ++listRequestId;
  listController?.abort();
  const controller = new AbortController();
  listController = controller;
  const params = {
    page: filters.page,
    per_page: filters.per_page,
    search: filters.search || undefined,
    is_dropshipping: filters.is_dropshipping ? 1 : undefined,
    // Статуси передаємо рядком, щоб серіалізація масиву не впливала на фільтрацію.
    status_ids: filters.statuses?.length ? filters.statuses.join(',') : undefined,
    payment_status: filters.payment_status || undefined,
    delivery_hold_days: filters.delivery_hold_days || undefined,
  };
  loading.value = true;
  try {
    const { data } = await listOrders(params, { signal: controller.signal });
    // Навіть якщо запит уже завершився на сервері, його стара відповідь не змінює новий пошук.
    if (requestId !== listRequestId) return;

    const payload = data.data || data?.data?.data || [];
    orders.value = payload.map(mapOrder);

    const metaPayload = data.meta || data?.data?.meta || data || {};
    meta.value = {
      current_page: metaPayload.current_page ?? 1,
      last_page: metaPayload.last_page ?? 1,
      total: metaPayload.total ?? orders.value.length,
      from: metaPayload.from ?? 0,
      to: metaPayload.to ?? 0,
    };

    const countsPayload = data.status_counts || data?.data?.status_counts || {};
    statusCounts.value = countsPayload || {};
    if (statusEditor.statuses.length) {
      buildStatusChips();
    }
  } catch (error) {
    if (requestId !== listRequestId || controller.signal.aborted || axios.isCancel(error)) return;
    const details = error.response?.data;
    searchInvalid.value = Boolean(details?.errors?.search);
    const messages = Object.values(details?.errors || {}).flat();
    showToast({
      type: 'error',
      title: 'Не вдалося оновити список замовлень',
      messages: [
        params.search ? `Пошук: «${params.search}». Попередні результати не оновлено.` : 'Список не оновлено. Спробуйте ще раз.',
        ...(messages.length ? messages : [details?.message || error.message || 'Перевірте з’єднання та повторіть запит.']),
      ],
      actionLabel: 'Повторити',
      onAction: fetchData,
    });
  } finally {
    if (requestId === listRequestId) {
      loading.value = false;
      listController = null;
    }
  }
}

function mapOrder(order) {
  const customer = order.customer || {};
  const delivery = order.delivery || {};
  let payment = order.payment;
  if (Array.isArray(payment)) payment = payment[0];
  payment = payment || {};
  const statusRef = order.statusRef || order.status_ref || {};
  const sourceRef = order.source || {};
  const latestReceipt = order.latest_fiscal_receipt || order.latestFiscalReceipt || null;
  const deliveryStatusUpdatedAt = delivery.delivery_status_updated_at || '';
  const warehouseStatus = delivery.active_warehouse_status || delivery.latest_warehouse_status || null;
  const warehouseEnteredAt = warehouseStatus?.entered_at || '';
  const fallbackEnteredAt = deliveryStatusUpdatedAt;
  const holdFrom = warehouseEnteredAt || fallbackEnteredAt;
  const deliveryHoldDays = holdFrom ? calcHoldDays(holdFrom) : null;

  return {
    ...order,
    customer_id: order.customer_id || customer.id || null,
    order_number: order.order_number || order.id,
    client: customer.full_name || [customer.first_name, customer.last_name].filter(Boolean).join(' ') || 'Гість',
    customer_orders_count: Number(customer.orders_count ?? 1),
    phone: customer.phone || '',
    email: customer.email || '',
    source_name: sourceRef.name || order.source || '—',
    source_icon: sourceRef.icon ? `bi ${sourceRef.icon}` : '',
    source_color: sourceRef.color || '',
    status_id: order.status_id || statusRef.id || null,
    status_key: statusRef.code || order.status || 'new',
    status: statusRef.name || statusLabels[order.status] || order.status || '—',
    status_icon: statusRef.icon || '',
    status_color: statusRef.color || '',
    payment_status: order.payment_status,
    payment_status_label: paymentLabels[order.payment_status] || '—',
    tags: order.tags || [],
    items: (order.items || []).map((item) => ({
      ...item,
      title: item.product_title || item.title || 'Товар',
      size: item.size || '',
      photo: buildPhotoUrl(
        item.product?.main_photo_url ||
          item.product?.main_photo_path
      ),
      total: Number(item.total ?? Number(item.qty || 0) * Number(item.price || 0)),
    })),
    total: Number(order.items_sum_total ?? order.total_sum ?? 0),
    currency: order.currency || 'UAH',
    ttn: delivery.ttn || '',
    loadingTtn: false,
    refreshingDelivery: false,
    address: (delivery.delivery_type === 'courier'
      ? [delivery.city_name, delivery.street_name].filter(Boolean).join(', ')
      : delivery.warehouse_name) || '—',
    city_name: delivery.city_name || '',
    delivery_status: delivery.delivery_status_label || '',
    delivery_status_description: delivery.delivery_status_description || '',
    delivery_status_code: delivery.delivery_status_code || '',
    delivery_status_updated_at: deliveryStatusUpdatedAt,
    delivery_status_entered_at: delivery.active_warehouse_status?.entered_at || '',
    last_tracked_at: delivery.last_tracked_at || '',
    delivery_status_color: delivery.delivery_status_color || '',
    delivery_status_icon: delivery.delivery_status_icon || '',
    delivery_carrier: delivery.carrier === 'nova_poshta' ? 'Нова Пошта' : delivery.carrier || '',
    delivery_payer: delivery.delivery_payer === 'sender' ? 'Відправник' : 'Отримувач',
    delivery_type: delivery.delivery_type || 'warehouse',
    street_name: delivery.street_name || '',
    building: delivery.building || '',
    apartment: delivery.apartment || '',
    prepay_amount: Number(
      order.prepay_amount ??
      payment.prepay_amount ??
      payment.prepayment ??
      0
    ),
    ...paymentSummary(order, order.items_sum_total ?? order.total_sum ?? 0),
    comment: order.comment_internal || '',
    created_at: order.created_at,
    latestFiscalReceipt: latestReceipt,
    delivery_hold_days: deliveryHoldDays,
  };
}

function calcHoldDays(dateValue) {
  const parsed = new Date(dateValue);
  if (Number.isNaN(parsed.getTime())) return null;
  const now = new Date();
  const startNow = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const startThen = new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate());
  const diffMs = startNow.getTime() - startThen.getTime();
  return Math.max(0, Math.floor(diffMs / (1000 * 60 * 60 * 24)));
}

function updateHoldDays(value) {
  holdFilterDays.value = value;
  if (holdFilterActive.value) {
    filters.delivery_hold_days = value;
    filters.page = 1;
    fetchData();
  }
}

function updatePerPage(value) {
  filters.per_page = value;
  filters.page = 1;
  fetchData();
}

function toggleHoldFilter() {
  holdFilterActive.value = !holdFilterActive.value;
  filters.delivery_hold_days = holdFilterActive.value ? holdFilterDays.value : null;
  filters.page = 1;
  fetchData();
}

function toggleDropshippingFilter() {
  filters.is_dropshipping = !filters.is_dropshipping;
  filters.page = 1;
  fetchData();
}

function handleSearch(value) {
  clearTimeout(searchTimer);
  if (typeof value === 'string') filters.search = value;
  // Скасовуємо попередній запит одразу, ще до затримки нового запиту.
  invalidateListRequest();
  filters.page = 1;
  searchInvalid.value = false;
  loading.value = true;
  searchTimer = setTimeout(fetchData, 300);
}

function invalidateListRequest() {
  listRequestId++;
  listController?.abort();
  listController = null;
}

function isStatusActive(val) {
  if (!val) return !filters.statuses.length;
  const values = Array.isArray(val) ? val : [val];
  return values.some((item) => filters.statuses.includes(item));
}

function toggleStatus(value) {
  if (!value) {
    filters.statuses = [];
  } else {
    const next = new Set(filters.statuses);
    const values = Array.isArray(value) ? value : [value];
    const allSelected = values.every((item) => next.has(item));
    if (allSelected) {
      values.forEach((item) => next.delete(item));
    } else {
      values.forEach((item) => next.add(item));
    }
    filters.statuses = Array.from(next);
  }
  filters.page = 1;
  fetchData();
}

function toggleReservation(value) {
  if (!value) return;
  filters.statuses = filters.statuses.length === 1 && filters.statuses[0] === value ? [] : [value];
  // Бронювання до відправлення не має перетинатися з фільтром зберігання на пошті.
  holdFilterActive.value = false;
  filters.delivery_hold_days = null;
  filters.page = 1;
  fetchData();
}

function changePage(page) {
  if (page < 1 || page > meta.value.last_page) return;
  filters.page = page;
  fetchData();
}

async function saveComment({ order, comment }) {
  if (!order?.id) return;
  const trimmed = typeof comment === 'string' ? comment.trim() : '';
  const nextValue = trimmed === '' ? null : trimmed;
  try {
    const { data } = await updateOrderComment(order.id, nextValue);
    const saved = data?.comment_internal ?? nextValue ?? '';
    order.comment = saved || '';
    const idx = orders.value.findIndex((o) => o.id === order.id);
    if (idx !== -1) orders.value[idx].comment = order.comment;
    commentNotice.type = 'success';
    commentNotice.message = 'Нотатку збережено';
    setTimeout(() => { commentNotice.message = ''; }, 2500);
  } catch (e) {
    console.error('Не вдалося зберегти нотатку', e);
    commentNotice.type = 'danger';
    commentNotice.message = 'Не вдалося зберегти нотатку';
  }
}

async function handleDelete(order) {
  if (!order?.id) return;
  const confirmed = window.confirm(`Видалити замовлення #${order.order_number || order.id}?`);
  if (!confirmed) return;
  deletingId.value = order.id;
  try {
    await deleteOrder(order.id);
    orders.value = orders.value.filter((o) => o.id !== order.id);
    meta.value.total = Math.max(0, (meta.value.total || 1) - 1);
    if (!orders.value.length && meta.value.current_page > 1) {
      filters.page = Math.max(1, filters.page - 1);
      await fetchData();
    }
  } catch (error) {
    console.error('Не вдалося видалити замовлення', error);
    alert('Не вдалося видалити замовлення');
  } finally {
    deletingId.value = null;
  }
}

function updateStatusCounts(previousId, status) {
  if (String(previousId) === String(status.id)) return;
  if (previousId != null) statusCounts.value[previousId] = Math.max(0, Number(statusCounts.value[previousId] || 0) - 1);
  statusCounts.value[status.id] = Number(statusCounts.value[status.id] || 0) + 1;
  buildStatusChips();
}

async function openCustomer(order) {
  if (!order?.customer_id) return;
  customerPanelOpen.value = true;
  customerLoading.value = true;
  customerError.value = '';
  customerData.value = null;
  try {
    const { data } = await getCustomer(order.customer_id);
    customerData.value = data?.data || data || null;
  } catch (e) {
    console.error('Не вдалося завантажити клієнта', e);
    customerError.value = e.response?.data?.message || 'Не вдалося завантажити дані клієнта';
  } finally {
    customerLoading.value = false;
  }
}

function closeCustomerPanel() {
  customerPanelOpen.value = false;
}

function toggleRow(id) {
  if (expandedRows.value.has(id)) {
    expandedRows.value = new Set();
    return;
  }

  expandedRows.value = new Set([id]);
}

onMounted(fetchData);
watch(() => statusEditor.statuses, buildStatusChips);
onMounted(statusEditor.loadStatuses);
onMounted(tagEditor.loadTags);
onBeforeUnmount(() => {
  clearTimeout(searchTimer);
  invalidateListRequest();
});
</script>

<style scoped>
.workspace {
  --bg: #f6f7fb;
  --card: #ffffff;
  --ink: #111827;
  --muted: rgba(17, 24, 39, 0.6);
  --line: rgba(17, 24, 39, 0.1);
  --line2: rgba(17, 24, 39, 0.07);
  --shadow: 0 18px 55px rgba(17, 24, 39, 0.1);
  --shadow2: 0 10px 26px rgba(17, 24, 39, 0.08);
  --r16: 16px;
  --r22: 22px;
  --accent: #6d5efc;
  --mint: #27c2a0;
  --warn: #ffb020;
  --danger: #ff4d6d;
  background: radial-gradient(1200px 450px at 8% 0%, rgba(109, 94, 252, 0.12), transparent 60%),
    radial-gradient(900px 360px at 92% 10%, rgba(39, 194, 160, 0.1), transparent 55%),
    var(--bg);
  color: var(--ink);
  -webkit-font-smoothing: antialiased;
  -moz-osx-font-smoothing: grayscale;
  min-height: 100vh;
  font-size: 14.5px;
}
</style>
