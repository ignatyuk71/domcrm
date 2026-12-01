import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import http from '@/crm/api/http';

export function macDispatchSource() {
  const source = document.querySelector('meta[name="dropshipping-mac-helper"]')?.content;
  const platform = navigator.userAgentData?.platform || navigator.platform;
  // iPad у режимі настільного браузера також повідомляє платформу MacIntel.
  if (!/^Mac/i.test(platform) || navigator.maxTouchPoints > 1) return null;
  return source === 'local' || source === 'production' ? source : null;
}

// Зовнішня схема має відкриватися самим кліком по готовому href.
export function useMacDispatchLink(orderId, eligibleOrder, trigger, modalOpen, source) {
  const url = ref('');
  const busy = ref(false);
  const error = ref('');
  const visible = ref(false);
  const pageVisible = ref(!document.hidden);
  let request;
  let observer;
  let timer;
  let validUntil = 0;

  function reset() {
    request?.abort();
    request = undefined;
    clearTimeout(timer);
    url.value = '';
    error.value = '';
    busy.value = false;
    validUntil = 0;
  }

  async function prepare() {
    if (!eligibleOrder.value || !pageVisible.value || busy.value) return;
    reset();
    const controller = new AbortController();
    request = controller;
    busy.value = true;
    const started = Date.now();
    try {
      const { data } = await http.post(`/orders/${orderId.value}/dropshipping/mac-handoff`, {}, { signal: controller.signal });
      if (controller.signal.aborted) return;
      if (!/^[a-f0-9]{64}$/.test(data?.token ?? '') || !Number.isInteger(data.expires_in) || data.expires_in < 2) throw new Error();
      validUntil = started + (Math.min(data.expires_in, 120) - 1) * 1000;
      if (validUntil <= Date.now()) throw new Error();
      url.value = `domcrm-drop://prepare?token=${data.token}${source === 'production' ? '&source=production' : ''}`;
      timer = setTimeout(() => {
        reset();
        if (visible.value && pageVisible.value && !modalOpen.value) prepare();
      }, validUntil - Date.now());
    } catch (reason) {
      if (!controller.signal.aborted) error.value = reason.response?.data?.message || 'Не вдалося підготувати вкладення. Спробуйте ще раз.';
    } finally {
      if (request === controller) busy.value = false;
    }
  }

  function activate(event) {
    if (Date.now() >= validUntil) {
      event.preventDefault();
      prepare();
      return;
    }
    // Одноразове посилання лишається в DOM до завершення стандартної дії браузера.
    const clicked = url.value;
    setTimeout(() => { if (url.value === clicked) reset(); }, 0);
  }

  function updateVisibility() { pageVisible.value = !document.hidden; }
  onMounted(() => {
    document.addEventListener('visibilitychange', updateVisibility);
  });
  watch([trigger, eligibleOrder], ([element, order], _, cleanup) => {
    if (!element || !order) { visible.value = false; return; }
    if (typeof IntersectionObserver !== 'function') { visible.value = true; return; }
    observer = new IntersectionObserver(([entry]) => { visible.value = entry.isIntersecting; }, { rootMargin: '100px' });
    observer.observe(element);
    cleanup(() => observer.disconnect());
  }, { flush: 'post' });
  watch([eligibleOrder, pageVisible, visible, modalOpen], ([order, foreground, inView, opened], [previousOrder]) => {
    if (order !== previousOrder || !foreground || (!inView && !opened)) reset();
    if (order && foreground && inView && !opened && !url.value) prepare();
  });
  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', updateVisibility);
    observer?.disconnect();
    reset();
  });
  return { url, busy, error, prepare, activate, reset };
}
