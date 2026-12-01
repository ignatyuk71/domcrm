<script setup>
  import { ref, computed, watch } from 'vue';
  import { paymentSummary } from '@/crm/utils/orderPayment';
  import { canCreateTtn, ttnStatusWarning } from '@/crm/utils/orderTtn';
  import {
    formatCurrency,
    formatDate,
  } from '@/crm/utils/orderDisplay';
  import FiscalBlock from '@/crm/components/orders/list/FiscalBlock.vue';
  import DeliveryStatusLabel from '@/crm/components/orders/list/DeliveryStatusLabel.vue';
  import ProductPhotoModal from '@/crm/components/ui/ProductPhotoModal.vue';
  import DropshippingDispatchModal from './DropshippingDispatchModal.vue';
  import { macDispatchSource, useMacDispatchLink } from '@/crm/composables/useMacDispatchLink';
  import OrderTagPicker from '@/crm/components/orders/list/OrderTagPicker.vue';
  import OrderStatusPicker from '@/crm/components/orders/list/OrderStatusPicker.vue';
  import OrderPaymentStatusPicker from '@/crm/components/orders/list/OrderPaymentStatusPicker.vue';

  const selectedPhoto = ref(null);
  
  const props = defineProps({
    order: { type: Object, required: true },
    copiedTtn: { type: String, default: '' },
    tagEditor: { type: Object, default: null },
    statusEditor: { type: Object, default: null },
  });
  
  const emit = defineEmits([
    'copy-ttn',
    'generate-ttn',
    'ttn-blocked',
    'print-ttn',
    'cancel-ttn',
    'refresh-delivery',
    'save-comment',
  ]);

  const paymentTotals = computed(() => paymentSummary(props.order));
  const dispatchOpen = ref(false);
  const dispatchTrigger = ref(null);
  const macSource = macDispatchSource();
  const dispatchBlockedReason = computed(() => {
    const order = props.order;
    if (['returned', 'cancelled'].includes(order.status_key)) {
      return 'Відправлення недоступне для поверненого або скасованого замовлення.';
    }
    const hasTtn = Boolean(String(order.ttn || '').trim());
    if (!canCreateTtn(order)) {
      return hasTtn ? 'Підтвердьте замовлення.' : 'Підтвердьте замовлення та створіть ТТН.';
    }
    return hasTtn ? '' : 'Створіть ТТН.';
  });
  watch([() => props.order.id, () => props.order.ttn, () => props.order.is_dropshipping, dispatchBlockedReason], () => {
    dispatchOpen.value = false;
  });
  const macOrder = computed(() => macSource && props.order.is_dropshipping && !dispatchBlockedReason.value
    ? `${props.order.id}:${props.order.ttn}` : '');
  const { url: macUrl, busy: macBusy, error: macError, prepare: prepareMac, activate: activateMac, reset: resetMac } =
    useMacDispatchLink(computed(() => props.order.id), macOrder, dispatchTrigger, dispatchOpen, macSource);

  const requestTtn = () => {
    if (props.order.loadingTtn || props.order.ttn) return;
    emit(canCreateTtn(props.order) ? 'generate-ttn' : 'ttn-blocked');
  };

  const localComment = ref(props.order.comment || '');
  const isCommentDirty = computed(() => {
    const current = (props.order.comment || '').trim();
    const local = (localComment.value || '').trim();
    return current !== local;
  });

  const saveComment = () => {
    const trimmed = (localComment.value || '').trim();
    emit('save-comment', trimmed === '' ? null : trimmed);
  };

  watch(
    () => props.order.comment,
    (value) => {
      localComment.value = value || '';
    }
  );
  
  // --- LOGIC FOR PHONE COPY & SOCIALS ---
  const isPhoneCopied = ref(false);
  const isAddressCopied = ref(false);
  
  // Очищаємо номер від зайвих символів (+, дужки, пробіли) для посилань
  const cleanPhone = computed(() => {
    const phone = props.order.phone || '';
    return phone.replace(/\D/g, ''); // Залишає тільки цифри
  });
  
  const copyPhone = async () => {
    if (!props.order.phone) return;
    try {
      await navigator.clipboard.writeText(props.order.phone);
      isPhoneCopied.value = true;
      setTimeout(() => {
        isPhoneCopied.value = false;
      }, 2000); // Повідомлення зникне через 2 сек
    } catch (err) {
      console.error('Failed to copy', err);
    }
  };

  const copyAddress = async () => {
    const city = props.order.city_name || '';
    const address = props.order.address || '';
    const text = [city, address].filter(Boolean).join('\n').trim();
    if (!text) return;
    try {
      await navigator.clipboard.writeText(text);
      isAddressCopied.value = true;
      setTimeout(() => {
        isAddressCopied.value = false;
      }, 2000);
    } catch (err) {
      console.error('Failed to copy address', err);
    }
  };
  </script>
  
  <template>
    <div class="details-wrapper">
      <div class="order-summary-bar">
        <div class="order-summary-top">
          <div class="order-summary-info">
            <div class="order-id-line">
              <span class="summary-label">Замовлення</span>
              <span class="summary-number font-monospace">#{{ order.order_number }}</span>
              <span v-if="order.external_id" class="summary-external">На сайті: #{{ order.external_id }}</span>
            </div>

            <div class="order-meta-line">
              <span class="meta-item">
                <i class="bi bi-clock-history text-muted" aria-hidden="true"></i>
                {{ formatDate(order.created_at) }}
              </span>

              <span
                v-if="order.source_name"
                class="meta-item summary-source"
                :title="order.source_name"
              >
                <i :class="order.source_icon || 'bi bi-globe2'" aria-hidden="true"></i>
                <span>{{ order.source_name }}</span>
              </span>
            </div>
          </div>

          <OrderPaymentStatusPicker :key="order.id" :order="order" variant="buttons" />
        </div>

        <OrderStatusPicker v-if="statusEditor" :key="order.id" :order="order" :editor="statusEditor" />
      </div>
  
      <div class="order-tags-bar">
        <div class="tags-col">
          <span class="label-text">Теги</span>
          <OrderTagPicker
            v-if="tagEditor"
            :key="order.id"
            :tags="tagEditor.tags"
            :selected="order.tags"
            :loading="tagEditor.loading"
            :saving="!!tagEditor.saving[order.id]"
            :load-error="tagEditor.loadError"
            :error="tagEditor.errors[order.id] || ''"
            @toggle="tagEditor.toggleTag(order, $event)"
            @retry="tagEditor.loadTags()"
          />
        </div>

        <div class="notes-col">
          <span class="label-text">Нотатки</span>
          <div class="notes-row">
            <input
              v-model="localComment"
              class="note-input"
              type="text"
              placeholder="Нотатка для менеджера..."
              @click.stop
              @keydown.enter.stop.prevent="saveComment"
            >
            <button
              class="btn-save-note"
              type="button"
              :disabled="!isCommentDirty"
              @click.stop="saveComment"
            >
              OK
            </button>
          </div>
        </div>
      </div>
  
      <div class="row gx-3 gy-3 mt-1 mt-md-2">
        <div class="col-12 col-lg-4">
          <div class="panel-card h-100">
            <div class="panel-section">
              <div class="section-header">
                <div class="d-flex align-items-center gap-2">
                  <span class="section-title">Покупець</span>
                </div>
                <button class="btn-icon-soft" title="Профіль клієнта">
                  <i class="bi bi-box-arrow-up-right"></i>
                </button>
              </div>
  
              <div class="client-card">
                <div class="avatar-box">
                  {{ order.client ? order.client.charAt(0).toUpperCase() : '?' }}
                </div>
                <div class="overflow-hidden">
                  <div class="fw-bold text-dark text-truncate client-name">
                    {{ order.client || '—' }}
                  </div>
                  <div class="small text-muted" style="font-size: 0.75rem;">Одержувач</div>
                </div>
              </div>
  
              <div class="contact-list">
                <div class="contact-item phone-row">
                  <div class="d-flex align-items-center gap-2">
                     <i class="bi bi-telephone"></i>
                     <span class="font-monospace fw-medium text-dark">
                       {{ order.phone || '—' }}
                     </span>
                  </div>
                  
                  <div class="d-flex align-items-center">
                    <span v-if="isPhoneCopied" class="copy-feedback">Скопійовано!</span>
                    <button 
                      class="btn-copy-sm" 
                      @click="copyPhone" 
                      title="Копіювати номер"
                    >
                      <i class="bi bi-clipboard"></i>
                    </button>
                  </div>
                </div>
  
                <div class="social-row mt-1" v-if="order.phone">
                  <a :href="`viber://chat?number=%2B${cleanPhone}`" class="btn-social btn-viber" target="_blank">
                    <i class="bi bi-telephone-fill"></i> Viber
                  </a>
                  <a :href="`tg://resolve?phone=${cleanPhone}`" class="btn-social btn-telegram"> 
                    <i class="bi bi-telegram"></i> Telegram
                  </a>
                </div>

                <div v-if="order.is_dropshipping" ref="dispatchTrigger" class="drop-dispatch">
                  <a v-if="macUrl && !dispatchBlockedReason" class="drop-dispatch-button" :href="macUrl"
                    aria-haspopup="dialog" rel="noreferrer" @click.stop="activateMac($event); dispatchOpen = true">
                    <i class="bi bi-send" aria-hidden="true"></i> Відправити дроперу
                  </a>
                  <button
                    v-else
                    type="button"
                    class="drop-dispatch-button"
                    aria-haspopup="dialog"
                    :disabled="Boolean(dispatchBlockedReason) || macBusy"
                    :aria-describedby="dispatchBlockedReason ? `drop-dispatch-reason-${order.id}` : undefined"
                    @click.stop="dispatchOpen = true"
                  >
                    <i :class="dispatchBlockedReason ? 'bi bi-lock' : 'bi bi-send'" aria-hidden="true"></i>
                    {{ macBusy ? 'Готуємо вкладення…' : 'Відправити дроперу' }}
                  </button>
                  <small v-if="dispatchBlockedReason" :id="`drop-dispatch-reason-${order.id}`" class="drop-dispatch-reason">
                    {{ dispatchBlockedReason }}
                  </small>
                </div>
  
                <div class="contact-item" v-if="order.email">
                  <i class="bi bi-envelope"></i>
                  <span class="text-truncate">{{ order.email }}</span>
                </div>
              </div>
  
              <div v-if="order.comment" class="comment-box mt-2">
                <i class="bi bi-chat-left-text-fill text-warning me-2 mt-1"></i>
                <span class="fst-italic text-dark small comment-text">
                  {{ order.comment }}
                </span>
              </div>
            </div>
  
            <div class="section-divider"></div>
  
            <div class="panel-section">
              <div class="section-header">
                <div class="d-flex align-items-center gap-2">
                  <span class="section-title">Доставка</span>
                  <span class="carrier-badge">
                    <i class="bi bi-truck me-1"></i>
                    {{ order.delivery_carrier || 'Самовивіз' }}
                  </span>
                </div>
              </div>
  
              <div class="delivery-status-box mb-2">
                <div class="d-flex justify-content-between align-items-center mb-1">
                  <DeliveryStatusLabel :order="order" />
                  <button
                    class="btn-refresh"
                    :disabled="order.refreshingDelivery"
                    @click.stop="$emit('refresh-delivery')"
                    title="Оновити"
                  >
                    <i class="bi bi-arrow-clockwise" :class="{ spin: order.refreshingDelivery }"></i>
                  </button>
                </div>
                <div v-if="order.delivery_status_updated_at" class="extra-small text-muted">
                  Оновлено: {{ formatDate(order.delivery_status_updated_at) }}
                </div>
              </div>
  
              <div class="address-block">
                <div class="copy-anchor">
                  <button class="btn-copy-icon" type="button" @click="copyAddress" title="Копіювати адресу">
                  <i class="bi bi-clipboard"></i>
                  </button>
                  <transition name="fade-pop">
                    <span v-if="isAddressCopied" class="copy-toast-bubble">Скопійовано</span>
                  </transition>
                </div>
                <div class="address-row">
                  <i class="bi bi-geo-alt-fill text-muted"></i>
                  <span class="text-dark fw-medium">
                    {{ order.city_name || '—' }}
                  </span>
                </div>
                <div class="address-row align-items-start">
                  <i class="bi bi-building text-muted mt-1"></i>
                  <span class="text-secondary small">
                    {{ order.address || '—' }}
                  </span>
                </div>
                <div v-if="order.delivery_type === 'courier'" class="address-row align-items-start">
                  <i class="bi bi-house-door text-muted mt-1"></i>
                  <span class="text-secondary small">
                    Курʼєрська доставка
                    <span v-if="order.building"> • буд. {{ order.building }}</span>
                    <span v-if="order.apartment">, кв. {{ order.apartment }}</span>
                  </span>
                </div>
                <div class="address-row mt-2 pt-2 border-top">
                  <span class="text-muted small me-1">Платник:</span>
                  <span class="text-dark small fw-bold">
                    {{ order.delivery_payer || '—' }}
                  </span>
                </div>
                <div class="address-row">
                  <span class="text-muted small me-1">Спосіб оплати:</span>
                  <span class="text-dark small fw-bold">
                    {{ order.payment_method_label || '—' }}
                  </span>
                </div>
              </div>
  
              <div class="ttn-section mt-3">
                <template v-if="order.ttn">
                  <div class="ttn-display">
                    <i class="bi bi-upc-scan text-muted ms-2"></i>
                    <span
                      class="font-monospace fw-bold text-dark flex-grow-1 text-center ttn-number"
                    >
                      {{ order.ttn }}
                    </span>
                    <button type="button" class="btn-copy" :class="{ 'is-copied': copiedTtn === String(order.ttn) }" @click.stop="$emit('copy-ttn')" :title="copiedTtn === String(order.ttn) ? 'ТТН скопійовано' : 'Копіювати ТТН'" :aria-label="`Копіювати ТТН ${order.ttn}`">
                      <i class="bi" :class="copiedTtn === String(order.ttn) ? 'bi-check-lg' : 'bi-clipboard'" aria-hidden="true"></i>
                      <span class="visually-hidden" aria-live="polite">{{ copiedTtn === String(order.ttn) ? 'ТТН скопійовано' : '' }}</span>
                    </button>
                  </div>
  
                  <div class="d-flex gap-2">
                    <button
                      class="btn-action-light flex-grow-1"
                      @click.stop="$emit('print-ttn')"
                    >
                      <i class="bi bi-printer"></i> Друк
                    </button>
                    <button
                      class="btn-action-light text-danger flex-grow-1"
                      @click.stop="$emit('cancel-ttn')"
                      :disabled="order.loadingTtn"
                    >
                      <i class="bi bi-trash"></i> Видалити
                    </button>
                  </div>
                </template>
  
                <template v-else>
                  <button
                    class="btn-create-ttn"
                    :class="{ 'ttn-unavailable': !canCreateTtn(order) }"
                    :aria-disabled="!canCreateTtn(order) || order.loadingTtn ? 'true' : 'false'"
                    :title="canCreateTtn(order) ? 'Створити ТТН' : ttnStatusWarning(order)"
                    @click.stop="requestTtn"
                    :disabled="order.loadingTtn"
                  >
                    <span
                      v-if="order.loadingTtn"
                      class="spinner-border spinner-border-sm me-2"
                    ></span>
                    <i v-else class="bi bi-magic me-2"></i>
                    Створити ТТН
                  </button>
                </template>
              </div>
            </div>
          </div>
        </div>
  
        <div class="col-12 col-lg-8">
          <div class="panel-card h-100 p-0 d-flex flex-column">
            <div
              class="products-header d-flex justify-content-between align-items-center border-bottom"
            >
              <div class="d-flex align-items-center gap-2">
                <i class="bi bi-bag-check text-primary"></i>
                <span class="products-title">Товари</span>
              </div>
              <span class="badge bg-secondary bg-opacity-10 text-secondary count-badge">
                {{ order.items?.length || 0 }} шт.
              </span>
            </div>
  
            <div class="table-responsive">
              <table class="table align-middle mb-0 clean-table">
                <thead>
                  <tr>
                    <th class="ps-3 ps-md-4" style="width: 56px;">Фото</th>
                    <th style="min-width: 160px;">Товар</th>
                    <th class="text-center">Розмір</th>
                    <th class="text-center">К-сть</th>
                    <th class="text-end">Ціна</th>
                    <th class="text-end pe-3 pe-md-4">Сума</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="item in order.items" :key="item.id">
                    <td class="ps-3 ps-md-4">
                      <button v-if="item.photo" type="button" class="product-thumb-lg product-photo-trigger" :aria-label="`Збільшити фото: ${item.title || item.sku || 'товар'}`" @click.stop="selectedPhoto = { src: item.photo, alt: item.title || item.sku || 'Фото товару' }">
                        <img :src="item.photo" :alt="item.title || item.sku || 'Фото товару'" />
                      </button>
                      <div v-else class="product-thumb-lg">
                        <i class="bi bi-image text-muted fs-6"></i>
                      </div>
                    </td>
                    <td>
                      <div class="fw-bold text-dark text-break item-sku">
                        {{ item.sku }}
                      </div>
                      <div class="small text-muted text-break item-title">
                        {{ item.title }}
                      </div>
                    </td>
                    <td class="text-center">
                      <span
                        class="badge bg-light text-dark border fw-normal size-badge"
                        v-if="item.size"
                      >
                        {{ item.size }}
                      </span>
                      <span class="text-muted small" v-else>—</span>
                    </td>
                    <td class="text-center fw-bold text-dark small">
                      {{ item.qty }}
                    </td>
                    <td class="text-end text-muted small">
                      {{ formatCurrency(item.price, order.currency) }}
                    </td>
                    <td class="text-end fw-bold pe-3 pe-md-4 text-dark small">
                      {{ formatCurrency(item.total, order.currency) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
  
            <div class="products-footer mt-auto">
              <div class="fiscal-block-wrapper">
                <div class="sub-section-header">
                  <span class="sub-section-title">
                    <i class="bi bi-receipt-cutoff me-2"></i>Фіскалізація
                  </span>
                </div>
                <div class="fiscal-scale">
                  <FiscalBlock
                    :order-id="order.id"
                    :receipt="order.latestFiscalReceipt"
                    :prepay-amount="order.prepay_amount"
                    :total-amount="order.total"
                  />
                </div>
              </div>
  
              <div class="totals-wrapper">
                <div class="sub-section-header">
                  <span class="sub-section-title">
                    <i class="bi bi-calculator me-2"></i>Підсумок
                  </span>
                </div>
  
                <div class="calc-group">
                  <div class="calc-row">
                    <span class="text-muted label-small">Вартість товарів</span>
                    <span class="fw-bold text-dark value-small">
                      {{ formatCurrency(order.total, order.currency) }}
                    </span>
                  </div>
  
                  <div v-if="paymentTotals.paid_amount" class="calc-row mt-1">
                    <span class="text-success label-small d-flex align-items-center">
                      <i class="bi bi-check-all me-1"></i>Сплачено
                    </span>
                    <span class="fw-bold text-success value-small">
                      {{ formatCurrency(paymentTotals.paid_amount, order.currency) }}
                    </span>
                  </div>
                  <div v-if="order.payment_paid_at" class="calc-row mt-1 small text-muted">
                    Оплачено: {{ formatDate(order.payment_paid_at) }}
                  </div>
                  <div v-if="order.payment_transaction_id" class="small text-muted text-break mt-1">
                    Транзакція: {{ order.payment_transaction_id }}
                  </div>
                </div>
  
                <div class="total-box mt-2">
                  <div class="d-flex justify-content-between align-items-end w-100">
                    <span class="total-label text-muted text-uppercase fw-bold">
                      До сплати
                    </span>
                    <span class="total-amount text-primary fw-800 lh-1">
                      {{
                        formatCurrency(
                          paymentTotals.amount_due,
                          order.currency
                        )
                      }}
                    </span>
                  </div>
                </div>
              </div>
            </div> 
          </div>
        </div>
      </div>
    </div>
    <ProductPhotoModal v-if="selectedPhoto" :key="selectedPhoto.src" :src="selectedPhoto.src" :alt="selectedPhoto.alt" @close="selectedPhoto = null" />
    <DropshippingDispatchModal
      v-if="dispatchOpen && order.is_dropshipping && !dispatchBlockedReason"
      :key="order.id"
      :order="order"
      :mac-url="macUrl"
      :mac-busy="macBusy"
      :mac-error="macError"
      @prepare-mac="prepareMac"
      @activate-mac="activateMac"
      @contact-changed="resetMac"
      @close="dispatchOpen = false"
    />
  </template>
  
  <style scoped>
  /* BASE WRAPPER */
  .details-wrapper {
    padding: 14px 16px;
    background: #f8fafc;
    border-top: 1px solid #e2e8f0;
    width: 100%;
    max-width: 100%;
    overflow-x: hidden;
    box-sizing: border-box;
  }
  
  /* Компактна шапка: дані й оплата зверху, статуси окремим рядком. */
  .order-summary-bar {
    min-width: 0;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    color: #1e293b;
    box-shadow: 0 1px 3px rgba(0,0,0,0.02);
  }
  
  .order-summary-top { display: flex; align-items: center; justify-content: space-between; gap: 12px 16px; min-height: 44px; padding: 7px 12px; }
  .order-summary-info { display: flex; align-items: center; gap: 12px; min-width: 0; overflow-x: auto; scrollbar-width: thin; }
  .order-id-line { display: flex; align-items: center; gap: 8px; flex-shrink: 0; white-space: nowrap; }
  .summary-label { font-size: 0.68rem; text-transform: uppercase; letter-spacing: 0.12em; font-weight: 700; color: #94a3b8; }
  .summary-number { font-size: 0.95rem; font-weight: 800; padding: 1px 8px; border-radius: 6px; background: #f1f5f9; color: #0f172a; border: 1px solid #e2e8f0; line-height: 22px; }
  .summary-external { margin-left: 4px; padding-left: 12px; border-left: 1px solid #e2e8f0; font-size: 0.75rem; color: #64748b; }
  .order-meta-line { display: flex; align-items: center; gap: 12px; min-width: 0; font-size: 0.75rem; }
  .meta-item { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; padding-left: 12px; border-left: 1px solid #e2e8f0; color: #64748b; white-space: nowrap; }
  .summary-source { font-weight: 600; color: #475569; }
  .order-summary-bar :deep(.status-picker) { border-top: 1px solid #e2e8f0; }

  @media (max-width: 1199.98px) {
    .order-summary-top { flex-wrap: wrap; gap: 6px 12px; }
    .order-summary-info { flex: 1 1 100%; }
    .order-summary-top :deep(.payment-status-picker) { margin-left: auto; max-width: 100%; }
  }
  
  /* TAGS */
  .order-tags-bar { margin-top: 8px; padding: 8px 12px; background: rgba(255, 255, 255, 0.6); border-radius: 10px; border: 1px dashed #cbd5e1; display: grid; grid-template-columns: minmax(0, 2fr) minmax(230px, 1fr); gap: 10px 16px; }
  .label-text { font-size: 0.7rem; color: #94a3b8; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; }
  .tags-col, .notes-col { display: flex; flex-direction: column; gap: 6px; min-width: 0; }

  .notes-row { display: flex; align-items: center; gap: 6px; }
  .note-input { flex: 1; min-width: 160px; height: 32px; border-radius: 8px; border: 1px solid #cbd5e1; padding: 4px 10px; font-size: 0.8rem; color: #334155; background: #fff; }
  .note-input:focus { outline: none; border-color: #6366f1; box-shadow: 0 0 0 3px rgba(99, 102, 241, 0.15); }
  .btn-save-note { height: 32px; padding: 0 12px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; font-size: 0.75rem; font-weight: 700; color: #334155; cursor: pointer; transition: all 0.15s; }
  .btn-save-note:hover:not(:disabled) { border-color: #6366f1; color: #4f46e5; background: #eef2ff; }
  .btn-save-note:disabled { opacity: 0.6; cursor: not-allowed; }

  @media (max-width: 991px) {
    .order-tags-bar { grid-template-columns: 1fr; }
  }
  
  /* PANEL CARDS */
  .panel-card { background: #ffffff; border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.02); padding: 12px; display: flex; flex-direction: column; }
  .panel-section { display: flex; flex-direction: column; gap: 10px; }
  .section-header { display: flex; align-items: center; justify-content: space-between; }
  .section-title { font-size: 0.8rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #0f172a; }
  .section-divider { height: 1px; background: linear-gradient(to right, transparent, rgba(148, 163, 184, 0.4), transparent); margin: 10px 0; }
  .btn-icon-soft { width: 26px; height: 26px; border-radius: 8px; border: 1px solid #e2e8f0; background: #ffffff; color: #64748b; display: flex; align-items: center; justify-content: center; transition: all 0.15s; font-size: 0.85rem; }
  .btn-icon-soft:hover { background: #eef2ff; color: #4f46e5; border-color: #c7d2fe; }
  
  /* CUSTOMER CARD */
  .client-card { display: flex; align-items: center; gap: 12px; }
  .avatar-box { width: 40px; height: 40px; background: radial-gradient(circle at 0 0, #e0f2fe, #dbeafe); color: #1d4ed8; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1rem; flex-shrink: 0; }
  .contact-list { display: flex; flex-direction: column; gap: 8px; background: #f8fafc; padding: 8px 10px; border-radius: 8px; }
  
  /* NEW PHONE & SOCIAL STYLES */
  .phone-row { display: flex; justify-content: space-between; align-items: center; width: 100%; font-size: 0.85rem; color: #334155; }
  .contact-item { display: flex; align-items: center; gap: 8px; font-size: 0.8rem; color: #334155; }
  .contact-item i.bi-envelope { color: #94a3b8; font-size: 0.9rem; }
  .contact-item i.bi-telephone { color: #94a3b8; font-size: 0.9rem; }
  
  .btn-copy-sm {
    background: transparent; border: none; color: #94a3b8; cursor: pointer; padding: 2px 6px; font-size: 0.9rem; transition: color 0.2s;
  }
  .btn-copy-sm:hover { color: #3b82f6; }
  .copy-feedback { font-size: 0.7rem; color: #10b981; font-weight: 600; margin-right: 4px; animation: fadeInOut 2s forwards; }
  @keyframes fadeInOut { 0% { opacity: 0; } 10% { opacity: 1; } 80% { opacity: 1; } 100% { opacity: 0; } }
  
  .social-row { display: flex; gap: 8px; margin-top: 4px; }
  .btn-social {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 4px 10px; border-radius: 6px;
    font-size: 0.75rem; font-weight: 600; text-decoration: none;
    transition: opacity 0.2s; flex: 1; justify-content: center;
  }
  .btn-social:hover { opacity: 0.85; }
  
  /* VIBER */
  .btn-viber { background: #ede9f6; color: #675dae; border: 1px solid #dcd6ef; }
  /* TELEGRAM */
  .btn-telegram { background: #e0f2fe; color: #0284c7; border: 1px solid #bae6fd; }

  .drop-dispatch { display: grid; gap: 5px; }
  .drop-dispatch-button {
    display: flex;
    justify-content: center;
    align-items: center;
    gap: 8px;
    min-height: 36px;
    padding: 6px 12px;
    border: 1px solid #4338ca;
    border-radius: 7px;
    background: #4f46e5;
    color: #fff;
    text-decoration: none;
    font-size: .82rem;
    font-weight: 600;
  }
  .drop-dispatch-button:not(:disabled):hover { background: #4338ca; color: #fff; }
  .drop-dispatch-button:focus-visible { outline: 2px solid #4338ca; outline-offset: 2px; }
  .drop-dispatch-button:disabled { background: #e9edf3; border-color: #dce2e9; color: #58667b; }
  .drop-dispatch-reason { font-size: .75rem; line-height: 1.4; color: #526174; }
  
  
  /* COMMENT */
  .comment-box { background: #fffbeb; border-radius: 8px; border: 1px solid #fef3c7; padding: 8px 10px; font-size: 0.75rem; display: flex; }
  
  /* DELIVERY */
  .carrier-badge { background: #0f172a; color: #ffffff; font-size: 0.7rem; font-weight: 600; padding: 3px 8px; border-radius: 999px; }
  .delivery-status-box { background: #f8fafc; border-radius: 8px; border-left: 3px solid #cbd5e1; padding: 8px 10px; }
  .btn-refresh { border: none; background: #ffffff; width: 22px; height: 22px; border-radius: 999px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.12); display: flex; align-items: center; justify-content: center; color: #3b82f6; cursor: pointer; font-size: 0.8rem; transition: transform 0.15s; }
  .btn-refresh:hover { transform: translateY(-1px); }
  .spin { animation: spin 1s linear infinite; }
  @keyframes spin { 100% { transform: rotate(360deg); } }
  
  /* ADDRESS */
.address-block { position: relative; display: flex; flex-direction: column; gap: 6px; padding-right: 36px; }
.address-row { display: flex; align-items: center; gap: 8px; font-size: 0.85rem; }
.copy-anchor {
  position: absolute;
  top: 0;
  right: 0;
}
.btn-copy-icon {
  position: absolute;
  top: 0;
  right: 0;
  width: 28px;
  height: 28px;
  border-radius: 8px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  color: #64748b;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all 0.2s;
}
.btn-copy-icon:hover {
  background: #f8fafc;
  border-color: #cbd5e1;
  color: #1f2937;
}
.copy-toast-bubble {
  position: absolute;
  top: -36px;
  right: 0;
  background: #111827;
  color: #fff;
  font-size: 0.7rem;
  font-weight: 600;
  padding: 4px 8px;
  border-radius: 8px;
  white-space: nowrap;
  box-shadow: 0 6px 16px rgba(15, 23, 42, 0.2);
}
.fade-pop-enter-active,
.fade-pop-leave-active {
  transition: opacity 0.2s ease, transform 0.2s ease;
}
.fade-pop-enter-from,
.fade-pop-leave-to {
  opacity: 0;
  transform: translateY(4px);
}
  
  /* TTN */
  .ttn-display { background: #ffffff; border-radius: 8px; border: 1px solid #e2e8f0; padding: 4px; display: flex; align-items: center; margin-bottom: 8px; }
  .ttn-number { font-size: 0.85rem; }
  .btn-copy { background: #f8fafc; border: none; border-left: 1px solid #e2e8f0; width: 32px; height: 26px; color: #64748b; display: flex; align-items: center; justify-content: center; border-radius: 6px; cursor: default; font-size: 0.85rem; transition: all 0.15s; }
  .btn-copy:hover { color: #2563eb; background: #e0f2fe; }
  .btn-copy.is-copied { background: #16a34a; color: #fff; border-color: transparent; }
  
  .btn-action-light { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 6px; font-size: 0.75rem; font-weight: 600; color: #475569; cursor: pointer; transition: all 0.15s; }
  .btn-action-light:hover { background: #f8fafc; border-color: #cbd5e1; }
  .btn-create-ttn { width: 100%; background: #3b82f6; color: #ffffff; border: none; padding: 8px; border-radius: 8px; font-weight: 600; font-size: 0.85rem; cursor: pointer; transition: background 0.15s, transform 0.1s; }
  .btn-create-ttn:hover { background: #2563eb; transform: translateY(-1px); }
  .btn-create-ttn.ttn-unavailable { background: #e2e8f0; color: #64748b; cursor: not-allowed; }
  .btn-create-ttn.ttn-unavailable:hover { background: #e2e8f0; transform: none; }
  
  /* PRODUCTS */
  .products-header { padding: 10px 12px; background: #f9fafb; }
  .products-title { font-size: 0.82rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #0f172a; }
  .clean-table th { font-size: 0.7rem; text-transform: uppercase; color: #64748b; font-weight: 700; padding: 8px 12px; border-bottom: 1px solid #e2e8f0; background: #fcfcfc; }
  .clean-table td { padding: 8px 12px; border-bottom: 1px solid #f8fafc; font-size: 0.85rem; }
  .product-thumb-lg { width: 50px; height: 50px; border-radius: 8px; background: #ffffff; border: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
  .product-thumb-lg img { width: 100%; height: 100%; object-fit: cover; }
  .product-photo-trigger { padding: 0; cursor: zoom-in; }
  .product-photo-trigger:hover { border-color: #3b82f6; }
  .product-photo-trigger:focus-visible { outline: 2px solid #3b82f6; outline-offset: 2px; }
  
  /* FOOTER */
  .products-footer { display: grid; grid-template-columns: minmax(180px, 0.65fr) 1.35fr; gap: 16px; padding: 10px 12px 12px; border-top: 1px solid #e2e8f0; background: #ffffff; align-items: start; }
  .fiscal-block-wrapper { min-width: 0; width: 100%; overflow: hidden; }
  .fiscal-scale { font-size: 0.9em; }
  .totals-wrapper { display: flex; flex-direction: column; justify-content: space-between; }
  .sub-section-header { margin-bottom: 4px; }
  .sub-section-title { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #94a3b8; }
  .calc-group { padding-top: 2px; padding-bottom: 4px; }
  .calc-row { display: flex; justify-content: space-between; align-items: center; font-size: 0.85rem; }
  .label-small { font-size: 0.76rem; }
  .total-box { background: #f8fafc; border-radius: 10px; padding: 8px 10px; }
  .total-label { font-size: 0.7rem; letter-spacing: 0.08em; }
  .total-amount { font-size: 1.1rem; }
  .fw-800 { font-weight: 800; }
  
  /* RESPONSIVE */
  @media (max-width: 991.98px) { .products-footer { grid-template-columns: 1fr; } }
  @media (max-width: 767.98px) {
    .details-wrapper { padding: 0; margin-top: -1px; }
    .order-summary-bar { border-radius: 0; border: none; border-bottom: 1px solid #e2e8f0; }
    .order-summary-top { padding-inline: 10px; }
    .order-summary-info { gap: 8px; }
    .summary-label { display: none; }
    .order-meta-line { gap: 8px; }
    .meta-item, .summary-external { padding-left: 8px; }
    .panel-card { border-radius: 0; border-left: none; border-right: none; box-shadow: none; }
    .clean-table th, .clean-table td { padding: 6px 6px; font-size: 0.75rem; }
    .product-thumb-lg { width: 42px; height: 42px; }
    .products-footer { padding: 8px 10px 10px; gap: 10px; }
  }
  </style>
