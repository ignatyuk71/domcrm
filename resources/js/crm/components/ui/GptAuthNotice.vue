<script setup>
import { onBeforeUnmount, onMounted } from 'vue';
import Toast from './Toast.vue';
import { useToast } from '../../composables/useToast';

const props = defineProps({
  statusUrl: { type: String, required: true },
  settingsUrl: { type: String, required: true },
});

const { toast, showToast, closeToast } = useToast();
const requests = new AbortController();
let timer;
let pending = false;
let observedBlock = null;

async function refreshStatus() {
  if (document.hidden || pending) return;

  pending = true;
  try {
    const response = await fetch(props.statusUrl, {
      headers: { Accept: 'application/json' },
      signal: requests.signal,
    });
    if (!response.ok) return;

    const { blocked_at: blockedAt } = await response.json();
    if (blockedAt === observedBlock) return;

    observedBlock = blockedAt;
    if (!blockedAt) {
      closeToast();
      return;
    }

    showToast({
      type: 'error',
      title: 'Відповіді GPT призупинено',
      messages: ['OpenAI відхилив ключ API. Збережіть новий ключ у налаштуваннях AI-агента, щоб відновити відповіді.'],
      actionLabel: 'Відкрити налаштування GPT',
    });
  } catch {
    // Помилка оновлення статусу не закриває повідомлення про відхилений ключ.
  } finally {
    pending = false;
  }
}

function openSettings() {
  window.location.assign(props.settingsUrl);
}

onMounted(() => {
  refreshStatus();
  timer = setInterval(refreshStatus, 45_000);
  document.addEventListener('visibilitychange', refreshStatus);
  window.addEventListener('gpt-auth-status-refresh', refreshStatus);
});

onBeforeUnmount(() => {
  clearInterval(timer);
  document.removeEventListener('visibilitychange', refreshStatus);
  window.removeEventListener('gpt-auth-status-refresh', refreshStatus);
  requests.abort();
});
</script>

<template>
  <Toast v-bind="toast" teleport-to="[data-gpt-auth-notice]" @close="closeToast" @action="openSettings" />
</template>

<style scoped>
:global([data-gpt-auth-notice] .app-toast) {
  top: auto;
  bottom: 16px;
}
</style>
