<template>
  <ul class="list-group text-start" aria-label="Позиції, прибрані з кошика">
    <li
      v-for="entry in entries"
      :key="entry.position"
      class="list-group-item d-flex flex-wrap align-items-center gap-2"
    >
      <div class="me-auto text-break">
        <div class="small fw-semibold">{{ itemName(entry.item) }}</div>
        <small v-if="entry.item.size" class="text-muted">{{ entry.item.size }}</small>
      </div>
      <button
        type="button"
        class="btn btn-sm btn-outline-secondary"
        :aria-label="`Повернути в кошик: ${itemName(entry.item)}`"
        :disabled="disabled"
        @click="$emit('restore', entry)"
      >
        Повернути в кошик
      </button>
    </li>
  </ul>
</template>

<script setup>
defineProps({
  entries: { type: Array, required: true },
  disabled: { type: Boolean, default: false },
});

defineEmits(['restore']);

function itemName(item) {
  return item.title?.trim() || item.sku || 'Товар без назви';
}
</script>
