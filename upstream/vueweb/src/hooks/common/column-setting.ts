import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';

export interface ColumnSettingItem {
  key: string;
  label: string;
  checked: boolean;
  fixed?: boolean;
}

export interface UseColumnSettingOptions {
  /** 固定到右侧的列 key */
  rightFixedKeys?: string[];
  /** 至少保留的可见列数，默认 1 */
  minChecked?: number;
  /** 传入后在应用时写入 localStorage，并在初始化时读取 */
  storageKey?: string;
}

interface StoredColumnSettingState {
  items: ColumnSettingItem[];
  showTableBorder: boolean;
}

function cloneColumnSettings<T extends ColumnSettingItem>(items: T[]) {
  return items.map((item) => ({ ...item }));
}

function readStoredColumnSetting(storageKey: string): StoredColumnSettingState | null {
  if (typeof window === 'undefined') return null;

  try {
    const raw = window.localStorage.getItem(storageKey);
    if (!raw) return null;

    const parsed = JSON.parse(raw) as StoredColumnSettingState;
    if (!Array.isArray(parsed.items)) return null;

    return {
      items: parsed.items,
      showTableBorder: Boolean(parsed.showTableBorder),
    };
  } catch {
    return null;
  }
}

function writeStoredColumnSetting(storageKey: string, state: StoredColumnSettingState) {
  if (typeof window === 'undefined') return;

  try {
    window.localStorage.setItem(storageKey, JSON.stringify(state));
  } catch {
    // ignore quota / privacy mode errors
  }
}

function mergeStoredItems<T extends ColumnSettingItem>(
  defaultItems: T[],
  storedItems: ColumnSettingItem[],
) {
  const defaultMap = new Map(defaultItems.map((item) => [item.key, item]));
  const storedKeys = new Set(storedItems.map((item) => item.key));
  const merged: T[] = [];

  storedItems.forEach((stored) => {
    const current = defaultMap.get(stored.key);
    if (!current) return;

    merged.push({
      ...current,
      checked: stored.checked,
      fixed: stored.fixed,
    });
  });

  defaultItems.forEach((item) => {
    if (!storedKeys.has(item.key)) {
      merged.push({ ...item });
    }
  });

  return merged;
}

export function useColumnSetting<T extends ColumnSettingItem>(
  defaultItems: T[],
  options: UseColumnSettingOptions = {},
) {
  const rightFixedKeys = new Set(options.rightFixedKeys ?? []);
  const minChecked = options.minChecked ?? 1;
  const storageKey = options.storageKey;

  const storedState = storageKey ? readStoredColumnSetting(storageKey) : null;
  const initialItems = storedState
    ? mergeStoredItems(defaultItems, storedState.items)
    : cloneColumnSettings(defaultItems);

  const columnSettingOpen = ref(false);
  const columnSettingItems = ref<T[]>(initialItems);
  const draftColumnSettingItems = ref<T[]>(cloneColumnSettings(initialItems));
  const showTableBorder = ref(storedState?.showTableBorder ?? false);
  const draftShowTableBorder = ref(showTableBorder.value);

  watch(
    () => defaultItems,
    (items) => {
      const merged = mergeStoredItems(items, columnSettingItems.value);

      columnSettingItems.value = merged;
      if (!columnSettingOpen.value) {
        draftColumnSettingItems.value = cloneColumnSettings(merged);
      }
    },
    { deep: true },
  );

  const tableBorderEnabled = computed(() =>
    columnSettingOpen.value ? draftShowTableBorder.value : showTableBorder.value,
  );

  const checkAllColumns = computed({
    get: () => draftColumnSettingItems.value.every((item) => item.checked),
    set: (value: boolean) => {
      draftColumnSettingItems.value = draftColumnSettingItems.value.map((item) => ({
        ...item,
        checked: value,
        fixed: value ? item.fixed : false,
      }));
    },
  });

  function getAppliedColumnItems() {
    return columnSettingOpen.value ? draftColumnSettingItems.value : columnSettingItems.value;
  }

  const visibleColumnItems = computed(() => getAppliedColumnItems().filter((item) => item.checked));

  const visibleColumnOrderKey = computed(() =>
    visibleColumnItems.value.map((item) => item.key).join('|'),
  );

  function isColumnVisible(key: T['key']) {
    return getAppliedColumnItems().find((item) => item.key === key)?.checked ?? true;
  }

  function resolveColumnFixed(key: T['key']): 'left' | 'right' | false {
    const item = getAppliedColumnItems().find((column) => column.key === key);
    if (!item?.checked || !item.fixed) return false;
    return rightFixedKeys.has(String(key)) ? 'right' : 'left';
  }

  function onColumnSettingShow() {
    draftColumnSettingItems.value = cloneColumnSettings(columnSettingItems.value);
    draftShowTableBorder.value = showTableBorder.value;
  }

  function resetColumnSettingDraft() {
    draftColumnSettingItems.value = cloneColumnSettings(columnSettingItems.value);
    draftShowTableBorder.value = showTableBorder.value;
  }

  function onColumnSettingHide() {
    resetColumnSettingDraft();
  }

  function onColumnCheckedChange(key: T['key'], checked: boolean) {
    const target = draftColumnSettingItems.value.find((item) => item.key === key);
    if (!target) return;
    target.checked = checked;
    if (!checked) target.fixed = false;
  }

  function onColumnFixedChange(key: T['key'], fixed: boolean) {
    const target = draftColumnSettingItems.value.find((item) => item.key === key);
    if (!target) return;
    target.fixed = target.checked ? fixed : false;
  }

  function applyColumnSetting() {
    const checkedCount = draftColumnSettingItems.value.filter((item) => item.checked).length;
    if (checkedCount < minChecked) {
      ElMessage.warning(minChecked === 1 ? '至少保留一列' : `至少保留 ${minChecked} 列`);
      return false;
    }

    columnSettingItems.value = cloneColumnSettings(draftColumnSettingItems.value);
    showTableBorder.value = draftShowTableBorder.value;
    columnSettingOpen.value = false;

    if (storageKey) {
      writeStoredColumnSetting(storageKey, {
        items: columnSettingItems.value,
        showTableBorder: showTableBorder.value,
      });
    }

    return true;
  }

  function cancelColumnSetting() {
    resetColumnSettingDraft();
    columnSettingOpen.value = false;
  }

  return {
    columnSettingOpen,
    columnSettingItems,
    draftColumnSettingItems,
    showTableBorder,
    draftShowTableBorder,
    tableBorderEnabled,
    checkAllColumns,
    visibleColumnItems,
    visibleColumnOrderKey,
    isColumnVisible,
    resolveColumnFixed,
    onColumnSettingShow,
    onColumnSettingHide,
    onColumnCheckedChange,
    onColumnFixedChange,
    applyColumnSetting,
    cancelColumnSetting,
    resetColumnSettingDraft,
  };
}
