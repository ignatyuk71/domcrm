<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, shallowRef, useId } from 'vue';
import workerUrl from 'pdfjs-dist/legacy/build/pdf.worker.min.mjs?url';
import http from '@/crm/api/http';
import Toast from '@/crm/components/ui/Toast.vue';
import { useToast } from '@/crm/composables/useToast';
import { copyPng, imageAsPng } from '@/crm/utils/clipboardImage';
import { formatCurrency } from '@/crm/utils/orderDisplay';
import { waybillAsPng, waybillViewport } from '@/crm/utils/waybillImage';

const props = defineProps({
  order: { type: Object, required: true },
});
const emit = defineEmits(['close']);
const dialog = shallowRef(null);
const titleId = useId();
const dialogId = `dispatch-dialog-${titleId}`;
const baseUrl = computed(() => `/orders/${props.order.id}/dropshipping`);
const documentUrl = computed(() => `${baseUrl.value}/waybill.pdf`);
const recipient = ref(null);
const editingContact = ref(false);
const contactDraft = ref('');
const contactInvalid = ref(false);
const savingContact = ref(false);
const canvas = shallowRef(null);
const pdfUrl = ref('');
const previewReady = ref(false);
const copying = ref(false);
const failedPhotos = reactive(new Set());
const loading = ref(true);
const controller = new AbortController();
const { toast, showToast, closeToast, runAction } = useToast();
const showContactForm = computed(() => recipient.value?.can_edit && (!recipient.value.contact || editingContact.value));
const chat = computed(() => {
  const contact = recipient.value?.contact;
  if (!contact || showContactForm.value || !/^(?:@[A-Za-z0-9_]+|\+[1-9]\d{1,14})$/.test(contact)) return null;
  const order = props.order;
  const draft = [
    `Замовлення №${order.order_number || order.id}`,
    ...(order.items || []).map(item => `Артикул ${item.sku || '—'} · Розмір ${item.size || '—'} · ${item.qty} шт.`),
    `ТТН ${order.ttn}`,
  ].join('\n');
  const isPhone = contact.startsWith('+');
  const text = encodeURIComponent(draft);
  return {
    app: `tg://resolve?${isPhone ? 'phone' : 'domain'}=${contact.slice(1)}&text=${text}`,
    web: `https://t.me/${isPhone ? contact : contact.slice(1)}?text=${text}`,
  };
});
const items = computed(() => (props.order.items || []).map(item => {
  if (!item.photo) return item;
  try {
    const url = new URL(item.photo, window.location.href);
    if (!['http:', 'https:'].includes(url.protocol)) return { ...item, photo: null };
    return { ...item, externalPhoto: url.origin !== window.location.origin };
  } catch {
    return { ...item, photo: null };
  }
}));
let trigger;
let activePdf;
let waybill;

function purchasePrice(item) {
  const price = item.cost_price ?? item.product?.cost_price;
  if (price == null) return '—';
  return `${formatCurrency(price, item.product?.currency || props.order.currency || 'UAH')} / шт.`;
}

async function copyAttachment(item) {
  if (copying.value || (!item && !previewReady.value)) return;
  copying.value = true;
  const failureTitle = item ? 'Не вдалося скопіювати фото' : 'Не вдалося скопіювати ТТН';
  try {
    await copyPng(() => item
      ? imageAsPng(item.photo, controller.signal)
      : waybillAsPng(waybill, canvas.value, controller.signal));
    if (!controller.signal.aborted && (!toast.show || toast.type !== 'error' || toast.title === failureTitle)) {
      showToast({ type: 'success', title: item ? 'Фото скопійовано' : 'ТТН скопійовано як зображення',
        messages: ['Вставте зображення в чат Telegram.'] });
    }
  } catch (error) {
    if (!controller.signal.aborted) {
      showToast({ type: 'error', title: failureTitle, messages: [error.message || 'Спробуйте ще раз.'],
        actionLabel: 'Повторити', onAction: () => copyAttachment(item) });
    }
  } finally {
    copying.value = false;
  }
}

async function errorMessage(error, fallback) {
  let payload = error.response?.data;
  if (payload instanceof Blob && payload.type.includes('json')) {
    try { payload = JSON.parse(await payload.text()); } catch { return fallback; }
  }
  return payload?.message || fallback;
}

async function renderWaybill(blob) {
  const [pdfjs, data] = await Promise.all([import('pdfjs-dist/legacy/build/pdf.mjs'), blob.arrayBuffer()]);
  if (controller.signal.aborted) return;
  pdfjs.GlobalWorkerOptions.workerSrc = workerUrl;
  const task = pdfjs.getDocument({ data, isEvalSupported: false });
  activePdf = task;
  try {
    const pdf = await task.promise;
    const page = await pdf.getPage(1);
    if (controller.signal.aborted) return;
    const viewport = waybillViewport(page);
    const surface = canvas.value;
    surface.width = Math.ceil(viewport.width);
    surface.height = Math.ceil(viewport.height);
    await page.render({ canvas: surface, viewport }).promise;
    if (controller.signal.aborted) return;
    waybill = pdf;
    previewReady.value = true;
  } catch (error) {
    if (activePdf === task) {
      activePdf = null;
      await task.destroy();
    }
    throw error;
  }
}

async function loadPreview() {
  loading.value = true;
  previewReady.value = false;
  waybill = null;
  activePdf?.destroy();
  activePdf = null;
  if (pdfUrl.value) URL.revokeObjectURL(pdfUrl.value);
  pdfUrl.value = '';
  const [partner, pdf] = await Promise.allSettled([
    http.get(`${baseUrl.value}/recipient`, { signal: controller.signal }).then(({ data }) => {
      if (!controller.signal.aborted) recipient.value = data;
    }),
    http.get(documentUrl.value, { signal: controller.signal, responseType: 'blob', headers: { Accept: 'application/pdf, application/json' } }),
  ]);
  if (controller.signal.aborted) return;

  const messages = [];
  if (partner.status === 'rejected') {
    recipient.value = null;
    messages.push(await errorMessage(partner.reason, 'Не вдалося завантажити отримувача.'));
  }

  if (pdf.status === 'fulfilled' && pdf.value.data instanceof Blob && pdf.value.data.type.includes('pdf') && pdf.value.data.size > 0) {
    pdfUrl.value = URL.createObjectURL(pdf.value.data);
    try {
      await renderWaybill(pdf.value.data);
    } catch {
      messages.push('Не вдалося показати першу сторінку ТТН. Відкрийте оригінал PDF або повторіть спробу.');
    }
  } else {
    messages.push(pdf.status === 'rejected'
      ? await errorMessage(pdf.reason, 'Не вдалося завантажити PDF накладної.')
      : 'Сервер повернув некоректний файл накладної.');
  }

  loading.value = false;
  if (messages.length && !controller.signal.aborted) {
    showToast({ type: 'error', title: 'Не вдалося підготувати відправлення', messages, actionLabel: 'Повторити', onAction: loadPreview });
  }
}

function editContact() {
  contactDraft.value = recipient.value?.contact || '';
  contactInvalid.value = false;
  editingContact.value = true;
}

async function saveContact() {
  const contact = contactDraft.value.trim();
  if (!recipient.value?.can_edit || !contact || savingContact.value) return;
  savingContact.value = true;
  try {
    const { data } = await http.put(`${baseUrl.value}/recipient`, { contact }, { signal: controller.signal });
    recipient.value = data;
    editingContact.value = false;
    if (!toast.show || toast.type !== 'error' || contactInvalid.value) {
      showToast({ type: 'success', title: 'Контакт збережено', messages: [data.contact] });
    }
    contactInvalid.value = false;
  } catch (error) {
    if (!controller.signal.aborted) {
      const fieldError = error.response?.data?.errors?.contact?.[0];
      contactInvalid.value = Boolean(fieldError);
      showToast({ type: 'error', title: 'Не вдалося зберегти контакт',
        messages: [fieldError || await errorMessage(error, 'Перевірте з’єднання й повторіть спробу.')] });
    }
  } finally {
    savingContact.value = false;
  }
}

function dismiss() {
  if (!savingContact.value) emit('close');
}

onMounted(() => {
  trigger = document.activeElement;
  dialog.value.showModal();
  loadPreview();
});
onBeforeUnmount(() => {
  controller.abort();
  if (pdfUrl.value) URL.revokeObjectURL(pdfUrl.value);
  activePdf?.destroy();
  activePdf = null;
  dialog.value?.close();
  if (trigger?.isConnected) trigger.focus({ preventScroll: true });
});
</script>

<template>
  <Teleport to="body">
    <dialog :id="dialogId" ref="dialog" class="dispatch-dialog" :aria-labelledby="titleId" @cancel.prevent="dismiss" @click.self="dismiss">
      <div class="dispatch-sheet">
        <header class="dispatch-header">
          <div class="heading-copy">
            <span class="order-number">Замовлення №{{ order.order_number || order.id }}</span>
            <h2 :id="titleId">Відправити дроперу</h2>
          </div>
          <button type="button" class="close-dispatch" aria-label="Закрити вікно" :disabled="savingContact" autofocus @click="dismiss">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
          </button>
        </header>

        <div class="dispatch-content">
          <div class="recipient-row">
            <i class="bi bi-telegram recipient-icon" aria-hidden="true"></i>
            <div class="recipient-details">
              <small>Отримувач у Telegram</small>
              <a v-if="chat" class="contact-web" :href="chat.web" target="_blank" rel="noopener noreferrer" title="Відкрити через t.me">{{ recipient.contact }} <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>
              <strong v-else-if="recipient?.contact">{{ recipient.contact }}</strong>
              <strong v-else-if="!recipient">{{ loading ? 'Завантаження…' : 'Контакт недоступний' }}</strong>
              <span v-else-if="!recipient.can_edit">Власник CRM має вказати контакт дропера.</span>
            </div>
            <button v-if="recipient?.contact && recipient.can_edit && !editingContact" type="button" class="edit-contact btn btn-link btn-sm" @click="editContact">Змінити</button>
          </div>
          <form v-if="showContactForm" class="contact-form" @submit.prevent="saveContact">
            <label :for="dialogId + '-contact'">Контакт дропера для всіх дроп-замовлень</label>
            <div class="contact-fields">
              <input :id="dialogId + '-contact'" v-model="contactDraft" class="form-control form-control-sm" :class="{ 'is-invalid': contactInvalid }" :aria-invalid="contactInvalid" placeholder="@username або +380…" :disabled="savingContact" autocapitalize="off" spellcheck="false" required>
              <button type="submit" class="btn btn-outline-primary btn-sm" :disabled="savingContact || !contactDraft.trim()">Зберегти</button>
              <button v-if="recipient.contact" type="button" class="btn btn-light btn-sm" :disabled="savingContact" @click="editingContact = false">Скасувати</button>
            </div>
          </form>

          <section aria-label="Товари замовлення" class="item-list">
            <article v-for="(item, index) in items" :key="item.id ?? index" class="dispatch-item">
              <div class="item-photo">
                <img v-if="item.photo && !failedPhotos.has(item.photo)" :src="item.photo" :alt="item.title" @error="failedPhotos.add(item.photo)">
                <span v-else class="missing-photo"><i class="bi bi-image" aria-hidden="true"></i>Без фото</span>
              </div>
              <div class="item-copy">
                <h3>{{ item.title || 'Товар' }}</h3>
                <dl>
                  <dt>Артикул</dt><dd>{{ item.sku || '—' }}</dd>
                  <dt>Розмір</dt><dd>{{ item.size || '—' }}</dd>
                  <dt>Кількість</dt><dd>{{ item.qty }} шт.</dd>
                  <dt>Закупівельна ціна</dt><dd>{{ purchasePrice(item) }}</dd>
                </dl>
                <div v-if="item.photo && !failedPhotos.has(item.photo)" class="photo-actions">
                  <button type="button" class="btn btn-sm copy-image" :disabled="copying" @click="copyAttachment(item)">
                    <i class="bi bi-clipboard" aria-hidden="true"></i>Скопіювати фото
                  </button>
                  <a v-if="item.externalPhoto" :href="item.photo" target="_blank" rel="noopener noreferrer">Відкрити фото</a>
                </div>
              </div>
            </article>
          </section>

          <section class="waybill-section" aria-label="ТТН у PDF">
            <div class="waybill-heading">
              <h3><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>ТТН у PDF</h3>
              <div v-if="pdfUrl" class="pdf-links">
                <a :href="documentUrl" target="_blank" rel="noopener noreferrer">Відкрити PDF</a>
                <a :href="pdfUrl" :download="`ТТН-${order.ttn || order.id}.pdf`">Завантажити PDF</a>
              </div>
            </div>
            <div v-show="previewReady" class="waybill-viewer">
              <canvas ref="canvas" role="img" aria-label="Перша сторінка ТТН"></canvas>
            </div>
            <div v-if="previewReady" class="waybill-actions">
              <button type="button" class="btn btn-sm copy-image" :disabled="copying" @click="copyAttachment()">
                <i class="bi bi-clipboard" aria-hidden="true"></i>Скопіювати ТТН як зображення
              </button>
            </div>
            <p v-if="!previewReady" class="viewer-message" aria-live="polite">{{ loading ? 'Завантаження накладної…' : 'Перегляд накладної недоступний.' }}</p>
          </section>
        </div>

        <footer class="dispatch-footer">
          <small>Скопіюйте й вставте в чат спочатку фото, потім ТТН.</small>
          <div class="dispatch-actions">
            <button type="button" class="btn btn-light" :disabled="savingContact" @click="dismiss">Закрити</button>
            <a v-if="chat" class="btn dispatch-send" :href="chat.app" rel="noopener noreferrer"><i class="bi bi-telegram" aria-hidden="true"></i>Відкрити чат у Telegram</a>
            <button v-else type="button" class="btn dispatch-send" disabled><i class="bi bi-telegram" aria-hidden="true"></i>Відкрити чат у Telegram</button>
          </div>
        </footer>
      </div>
      <Toast v-if="toast.show" v-bind="toast" :teleport-to="'#' + dialogId" @close="closeToast" @action="runAction" />
    </dialog>
  </Teleport>
</template>

<style scoped>
.dispatch-dialog { position: fixed; inset: 0; width: min(568px, calc(100vw - 24px)); max-width: none; max-height: calc(100dvh - 24px); margin: auto; padding: 0; border: 0; border-radius: 18px; color: #17243b; background: #fff; box-shadow: 0 22px 80px #101b3c38; overflow: hidden; }
.dispatch-dialog::backdrop { background: rgb(15 23 42 / 48%); }
.dispatch-sheet { display: flex; flex-direction: column; max-height: calc(100dvh - 24px); }
.dispatch-header, .dispatch-footer { display: flex; flex: none; align-items: center; justify-content: space-between; gap: 12px; padding: 16px 22px; }
.dispatch-header { border-bottom: 1px solid #e6eaf0; }
.heading-copy { min-width: 0; }
.order-number, .recipient-details small { color: #64748b; font-size: .77rem; }
.dispatch-header h2 { margin: 3px 0 0; font-size: 1.28rem; font-weight: 720; }
.close-dispatch { width: 32px; height: 32px; border: none; border-radius: 8px; background: #f3f5f8; color: #475569; }
.dispatch-content { display: grid; gap: 14px; padding: 16px 22px; min-height: 0; overflow-y: auto; }
.recipient-row { display: flex; align-items: center; gap: 10px; }
.recipient-icon { display: grid; place-items: center; width: 36px; height: 36px; flex: none; border-radius: 10px; color: #087baa; background: #e7f6fc; font-size: 1.1rem; }
.recipient-details { display: grid; min-width: 0; overflow-wrap: anywhere; }
.recipient-details strong { font-size: .9rem; }
.contact-web { font-size: .9rem; font-weight: 650; color: #155e85; }
.contact-web i { font-size: .65rem; }
.recipient-details span { color: #475569; font-size: .83rem; }
.edit-contact { margin-left: auto; }
.contact-form { display: grid; gap: 5px; font-size: .8rem; }
.contact-fields { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.contact-fields input { flex: 1 1 160px; min-width: 0; }
.photo-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; margin-top: 6px; }
.photo-actions a, .pdf-links a { font-size: .78rem; font-weight: 600; color: #4f46c7; }
.copy-image { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #dcd9f5; border-radius: 7px; color: #4438a4; background: #f7f6ff; font-size: .8rem; font-weight: 600; }
.copy-image:hover, .copy-image:focus-visible { color: #372b88; border-color: #b7afe9; background: #efedff; }
.waybill-actions { padding: 8px 12px; }
.pdf-links { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 4px 12px; }
.item-list { display: grid; gap: 8px; }
.dispatch-item { display: flex; align-items: center; gap: 14px; padding: 10px; border: 1px solid #dfe5ec; border-radius: 12px; }
.item-photo { display: grid; place-items: center; flex: 0 0 auto; width: 92px; height: 92px; border-radius: 8px; overflow: hidden; background: #f3f5f8; }
.item-photo img { width: 100%; height: 100%; object-fit: contain; }
.missing-photo { display: grid; gap: 2px; text-align: center; color: #64748b; font-size: .72rem; }
.missing-photo i { font-size: 1.25rem; }
.item-copy { min-width: 0; overflow-wrap: anywhere; }
.item-copy h3, .waybill-heading h3 { margin: 0; font-size: .98rem; font-weight: 700; }
.item-copy dl { display: grid; grid-template-columns: auto 1fr; gap: 1px 12px; margin: 5px 0 0; font-size: .83rem; }
.item-copy dt { font-weight: 400; color: #64748b; }
.item-copy dd { margin: 0; font-weight: 600; }
.waybill-section { border: 1px solid #dfe5ec; border-radius: 12px; overflow: hidden; }
.waybill-heading { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 12px; }
.waybill-heading h3 { display: flex; align-items: center; gap: 7px; }
.waybill-heading h3 i { color: #c34649; }
.waybill-heading a { color: #4f46c7; font-size: .78rem; font-weight: 600; }
.waybill-viewer { display: grid; place-items: center; padding: 10px; background: #eef1f5; }
.waybill-viewer canvas { display: block; max-width: 100%; max-height: clamp(210px, 34dvh, 335px); width: auto; height: auto; background: #fff; box-shadow: 0 1px 5px #18283a28; }
.viewer-message { margin: 0; padding: 18px; background: #f5f7fa; color: #475569; font-size: .86rem; }
.dispatch-footer { flex-wrap: wrap; padding-block: 12px; border-top: 1px solid #e6eaf0; }
.dispatch-footer small { color: #64748b; font-size: .72rem; }
.dispatch-actions { display: flex; justify-content: flex-end; gap: 8px; margin-left: auto; }
.dispatch-actions .btn { border-radius: 8px; font-size: .86rem; font-weight: 600; }
.dispatch-send { display: inline-flex; align-items: center; gap: 8px; background: #5146ce; color: #fff; }
.dispatch-send:hover, .dispatch-send:focus-visible { background: #4338ae; color: #fff; }
.dispatch-send:disabled { background: #e8ebf1; color: #5c687b; opacity: 1; }
@media (max-width: 520px) {
  .dispatch-header, .dispatch-footer, .dispatch-content { padding-inline: 14px; }
  .item-photo { width: 76px; height: 76px; }
}
</style>
