import { computed, ref } from 'vue';

export function useOrderItemRemoval(form) {
  const removedItems = ref([]);
  const savedRemovedItems = computed(() => removedItems.value.filter(({ item }) => item.id != null));

  function removeItem(item) {
    const index = form.items.indexOf(item);
    if (index === -1) return;

    // Враховуємо прибрані рядки, щоб відновлювати початковий порядок.
    let position = index;
    for (const entry of removedItems.value) {
      if (entry.position > position) break;
      position++;
    }

    removedItems.value.push({ item, position });
    removedItems.value.sort((left, right) => left.position - right.position);
    form.items.splice(index, 1);
  }

  function restoreItem(entry) {
    const index = removedItems.value.indexOf(entry);
    if (index === -1) return;

    form.items.splice(entry.position - index, 0, entry.item);
    removedItems.value.splice(index, 1);
  }

  return { removedItems, savedRemovedItems, removeItem, restoreItem };
}
