<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  type CubeApp,
  type CubeField,
  type CubeMenuNode,
  listCubeApps,
  listCubeMenuFields,
  listCubeMenus,
  previewCubeMenu,
  registerCubeMenuDataset,
} from '../api/cube';

/** UI copy as unicode escapes so this file stays ASCII-safe. */
const ui = {
  eyebrow: 'CUBE \u9B54\u65B9\u5E94\u7528',
  title: '\u4ECE\u680F\u76EE\u63A5\u5165\u6570\u636E\u6E90',
  close: '\u5173\u95ED',
  closeMark: '\u00D7',
  pickApp: '\u9009\u62E9\u5E94\u7528',
  searchApp: '\u641C\u7D22\u5E94\u7528...',
  appsLoading: '\u5E94\u7528\u52A0\u8F7D\u4E2D...',
  noApps: '\u6682\u65E0 CUBE \u5E94\u7528',
  datasetName: '\u6570\u636E\u96C6\u540D\u79F0',
  datasetPlaceholder: '\u9ED8\u8BA4\u4F7F\u7528\u680F\u76EE\u540D\u79F0',
  pickMenu: '\u9009\u62E9\u680F\u76EE',
  searchMenu: '\u641C\u7D22\u680F\u76EE...',
  menusLoading: '\u680F\u76EE\u52A0\u8F7D\u4E2D...',
  pickAppFirst: '\u8BF7\u5148\u9009\u62E9\u5DE6\u4FA7\u5E94\u7528',
  noMenus: '\u8BE5\u5E94\u7528\u6CA1\u6709\u53EF\u63A5\u5165\u7684\u8868\u5355\u680F\u76EE',
  pickFields: '\u52FE\u9009\u5B57\u6BB5',
  searchField: '\u641C\u7D22\u5B57\u6BB5...',
  fieldsLoading: '\u5B57\u6BB5\u52A0\u8F7D\u4E2D...',
  selectAll: '\u5168\u9009',
  mainTable: '\u4E3B\u8868',
  subTable: '\u5B50\u8868',
  subForm: '\u5B50\u8868\u5355',
  noSubform: '\u4E0D\u4F7F\u7528\u5B50\u8868',
  subformOnlyMain: '\u4EC5\u63A5\u5165\u4E3B\u8868\u5B57\u6BB5',
  pickFormMenu: '\u8BF7\u9009\u62E9\u8868\u5355\u6216\u5BA1\u6279\u8868\u5355\u680F\u76EE',
  preview: '\u6570\u636E\u9884\u89C8',
  previewLoading: '\u9884\u89C8\u52A0\u8F7D\u4E2D...',
  previewHint: '\u52FE\u9009\u680F\u76EE\u540E\u663E\u793A\u6837\u4F8B\u884C',
  breadcrumbRoot: 'CUBE \u9B54\u65B9\u5E94\u7528',
  cancel: '\u53D6\u6D88',
  submitting: '\u63A5\u5165\u4E2D...',
  confirm: '\u786E\u8BA4\u63A5\u5165',
  typeForm: '\u8868\u5355',
  typeFlowForm: '\u5BA1\u6279\u8868\u5355',
  typeGroup: '\u5206\u7EC4',
  errApps: 'CUBE \u5E94\u7528\u5217\u8868\u52A0\u8F7D\u5931\u8D25',
  errMenus: 'CUBE \u680F\u76EE\u5217\u8868\u52A0\u8F7D\u5931\u8D25',
  errFields: 'CUBE \u5B57\u6BB5\u52A0\u8F7D\u5931\u8D25',
  errPreview: 'CUBE \u9884\u89C8\u5931\u8D25',
  errNeedPick:
    '\u8BF7\u9009\u62E9\u5E94\u7528\u3001\u680F\u76EE\u5E76\u81F3\u5C11\u52FE\u9009\u4E00\u4E2A\u5B57\u6BB5',
  errRegister: '\u6CE8\u518C\u5931\u8D25',
};

const props = defineProps<{
  visible: boolean;
  appId: number;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'created', payload: { sourceType: 'cube'; datasetCode: string; datasetName: string }): void;
}>();

type MenuPick = { id: number; name: string; nodeType: string; groupPath: string[] };
type FlatMenu = {
  key: string;
  id: number;
  name: string;
  nodeType: string;
  selectable: boolean;
  depth: number;
  groupPath: string[];
  ancestorKeys: string[];
};

const apps = ref<CubeApp[]>([]);
const appsLoading = ref(false);
const systemId = ref<number | null>(null);
const menus = ref<CubeMenuNode[]>([]);
const menusLoading = ref(false);
const selectedMenu = ref<MenuPick | null>(null);
const fields = ref<CubeField[]>([]);
const fieldsLoading = ref(false);
const selectedKeys = ref<string[]>([]);
const datasetName = ref('');
const formTitle = ref('');
const lastAutoDatasetName = ref('');
const previewColumns = ref<string[]>([]);
const previewRows = ref<Array<Record<string, unknown>>>([]);
const previewLoading = ref(false);
const submitting = ref(false);
const error = ref('');
const appKeyword = ref('');
const menuKeyword = ref('');
const fieldKeyword = ref('');
const collapsedGroupKeys = ref<Set<string>>(new Set());
const activeSubformId = ref('');
let previewTimer: ReturnType<typeof setTimeout> | null = null;

const activeApp = computed(() => apps.value.find((a) => a.id === systemId.value) ?? null);

const filteredApps = computed(() => {
  const kw = appKeyword.value.trim().toLowerCase();
  if (!kw) return apps.value;
  return apps.value.filter(
    (a) => a.name.toLowerCase().includes(kw) || a.code.toLowerCase().includes(kw),
  );
});

const flatMenus = computed(() => flattenMenus(menus.value, 0, [], []));

const visibleMenus = computed(() => {
  const collapsed = collapsedGroupKeys.value;
  const kw = menuKeyword.value.trim().toLowerCase();
  const all = flatMenus.value;
  return all.filter((n) => {
    if (n.ancestorKeys.some((k) => collapsed.has(k))) return false;
    if (!kw) return true;
    if (menuTextMatches(n, kw)) return true;
    if (!n.selectable) {
      return all.some(
        (c) => c.ancestorKeys.includes(n.key) && c.selectable && menuTextMatches(c, kw),
      );
    }
    return false;
  });
});

const visibleFields = computed(() => {
  const kw = fieldKeyword.value.trim().toLowerCase();
  if (!kw) return fields.value;
  return fields.value.filter(
    (f) =>
      f.field_name.toLowerCase().includes(kw) ||
      f.field_code.toLowerCase().includes(kw) ||
      (f.subform_name ?? '').toLowerCase().includes(kw),
  );
});

type SubformOption = { id: string; name: string; fields: CubeField[] };

const subformOptions = computed((): SubformOption[] => {
  const map = new Map<string, SubformOption>();
  for (const f of fields.value) {
    if (f.table_type !== 'sub') continue;
    const id = subformKey(f);
    if (!id) continue;
    const name = f.subform_name || f.subform_code || ui.subTable;
    const g = map.get(id) ?? { id, name, fields: [] };
    g.fields.push(f);
    map.set(id, g);
  }
  return [...map.values()];
});

const hasSubforms = computed(() => subformOptions.value.length > 0);

const mainFields = computed(() => visibleFields.value.filter((f) => f.table_type !== 'sub'));

const activeSubformFields = computed(() => {
  if (!activeSubformId.value) return [];
  const opt = subformOptions.value.find((o) => o.id === activeSubformId.value);
  if (!opt) return [];
  const kw = fieldKeyword.value.trim().toLowerCase();
  if (!kw) return opt.fields;
  return opt.fields.filter(
    (f) => f.field_name.toLowerCase().includes(kw) || f.field_code.toLowerCase().includes(kw),
  );
});

const selectableFields = computed(() => [...mainFields.value, ...activeSubformFields.value]);

const breadcrumb = computed(() => {
  const parts = [ui.breadcrumbRoot];
  if (activeApp.value) parts.push(activeApp.value.name);
  if (selectedMenu.value) {
    for (const g of selectedMenu.value.groupPath) {
      if (g && g !== parts[parts.length - 1]) parts.push(g);
    }
    if (selectedMenu.value.name !== parts[parts.length - 1]) {
      parts.push(selectedMenu.value.name);
    }
  }
  return parts;
});

const pickedSelectable = computed(() =>
  fields.value.filter((f) => selectedKeys.value.includes(f.field_code) && isSelectableField(f)),
);

const canSubmit = computed(
  () =>
    systemId.value !== null &&
    selectedMenu.value !== null &&
    datasetName.value.trim() !== '' &&
    pickedSelectable.value.length > 0,
);

const allChecked = computed(() => {
  if (selectableFields.value.length === 0) return false;
  return selectableFields.value.every((f) => selectedKeys.value.includes(f.field_code));
});

const mainAllChecked = computed(() => {
  if (mainFields.value.length === 0) return false;
  return mainFields.value.every((f) => selectedKeys.value.includes(f.field_code));
});

const subAllChecked = computed(() => {
  if (activeSubformFields.value.length === 0) return false;
  return activeSubformFields.value.every((f) => selectedKeys.value.includes(f.field_code));
});

const fieldsTitle = computed(() => {
  const n = pickedSelectable.value.length;
  if (selectedMenu.value) {
    return `${ui.pickFields} \u00B7 ${selectedMenu.value.name}(${n})`;
  }
  return `${ui.pickFields}(${n})`;
});

const visiblePreviewColumns = computed(() => {
  const picked = new Set(pickedSelectable.value.map((f) => f.field_code));
  return previewColumns.value.filter((col) => picked.has(col));
});

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    resetWizard();
    void loadApps();
  },
);

watch(systemId, (id) => {
  selectedMenu.value = null;
  fields.value = [];
  selectedKeys.value = [];
  datasetName.value = '';
  formTitle.value = '';
  lastAutoDatasetName.value = '';
  previewColumns.value = [];
  previewRows.value = [];
  menus.value = [];
  menuKeyword.value = '';
  fieldKeyword.value = '';
  collapsedGroupKeys.value = new Set();
  activeSubformId.value = '';
  if (id && id > 0) void loadMenus(id);
});

function menuTextMatches(n: FlatMenu, kw: string): boolean {
  if (n.name.toLowerCase().includes(kw)) return true;
  return n.groupPath.some((g) => g.toLowerCase().includes(kw));
}

function flattenMenus(
  nodes: CubeMenuNode[],
  depth: number,
  groupPath: string[],
  ancestorKeys: string[],
): FlatMenu[] {
  const out: FlatMenu[] = [];
  for (const n of nodes) {
    const selectable = Boolean(n.selectable);
    const isGroup = !selectable || n.node_type === 'group';
    const key = `${n.node_type}-${n.id}`;
    out.push({
      key,
      id: n.id,
      name: n.name,
      nodeType: n.node_type,
      selectable,
      depth,
      groupPath,
      ancestorKeys,
    });
    if (Array.isArray(n.children) && n.children.length > 0) {
      const nextPath = isGroup ? [...groupPath, n.name] : groupPath;
      const nextAncestors = isGroup ? [...ancestorKeys, key] : ancestorKeys;
      out.push(...flattenMenus(n.children, depth + 1, nextPath, nextAncestors));
    }
  }
  return out;
}

function toggleGroup(node: FlatMenu): void {
  const next = new Set(collapsedGroupKeys.value);
  if (next.has(node.key)) next.delete(node.key);
  else next.add(node.key);
  collapsedGroupKeys.value = next;
}

function isGroupCollapsed(node: FlatMenu): boolean {
  return collapsedGroupKeys.value.has(node.key);
}

function nodeTypeLabel(t: string): string {
  if (t === 'form') return ui.typeForm;
  if (t === 'flow_form') return ui.typeFlowForm;
  if (t === 'group') return ui.typeGroup;
  return t;
}

function subformKey(f: CubeField): string {
  return (f.subform_id || f.subform_code || '').trim();
}

function isSelectableField(f: CubeField): boolean {
  if (f.table_type !== 'sub') return true;
  return subformKey(f) === activeSubformId.value;
}

function defaultSelectedKeys(list: CubeField[], subId: string): string[] {
  return list
    .filter((f) => f.table_type !== 'sub' || subformKey(f) === subId)
    .map((f) => f.field_code);
}

function composeDatasetName(subId: string): string {
  const title = (formTitle.value || selectedMenu.value?.name || '').trim();
  if (!subId) return title;
  const opt = subformOptions.value.find((o) => o.id === subId);
  const subName = (opt?.name ?? '').trim();
  return subName ? `${title} / ${subName}` : title;
}

function applyAutoDatasetName(subId: string): void {
  const next = composeDatasetName(subId);
  if (datasetName.value === '' || datasetName.value === lastAutoDatasetName.value) {
    datasetName.value = next;
  }
  lastAutoDatasetName.value = next;
}

function resetWizard(): void {
  apps.value = [];
  systemId.value = null;
  menus.value = [];
  selectedMenu.value = null;
  fields.value = [];
  selectedKeys.value = [];
  datasetName.value = '';
  formTitle.value = '';
  lastAutoDatasetName.value = '';
  previewColumns.value = [];
  previewRows.value = [];
  error.value = '';
  submitting.value = false;
  appKeyword.value = '';
  menuKeyword.value = '';
  fieldKeyword.value = '';
  collapsedGroupKeys.value = new Set();
  activeSubformId.value = '';
}

async function loadApps(): Promise<void> {
  appsLoading.value = true;
  error.value = '';
  try {
    apps.value = await listCubeApps(props.appId);
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : ui.errApps;
    apps.value = [];
  } finally {
    appsLoading.value = false;
  }
}

async function loadMenus(id: number): Promise<void> {
  menusLoading.value = true;
  try {
    menus.value = await listCubeMenus(props.appId, id);
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : ui.errMenus;
    menus.value = [];
  } finally {
    menusLoading.value = false;
  }
}

async function onPickMenu(node: FlatMenu): Promise<void> {
  if (!node.selectable) return;
  selectedMenu.value = {
    id: node.id,
    name: node.name,
    nodeType: node.nodeType,
    groupPath: node.groupPath,
  };
  formTitle.value = node.name;
  lastAutoDatasetName.value = node.name;
  datasetName.value = node.name;
  fields.value = [];
  selectedKeys.value = [];
  previewColumns.value = [];
  previewRows.value = [];
  if (!systemId.value) return;
  fieldsLoading.value = true;
  try {
    const meta = await listCubeMenuFields(props.appId, systemId.value, node.id);
    fields.value = meta.fields;
    const firstSub = meta.fields.find((f) => f.table_type === 'sub');
    activeSubformId.value = firstSub ? subformKey(firstSub) : '';
    selectedKeys.value = defaultSelectedKeys(meta.fields, activeSubformId.value);
    formTitle.value = (meta.form_title && meta.form_title.trim()) || node.name;
    applyAutoDatasetName(activeSubformId.value);
    await loadPreview();
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : ui.errFields;
  } finally {
    fieldsLoading.value = false;
  }
}

async function loadPreview(): Promise<void> {
  if (!systemId.value || !selectedMenu.value) return;
  previewLoading.value = true;
  try {
    const out = await previewCubeMenu(
      props.appId,
      systemId.value,
      selectedMenu.value.id,
      pickedSelectable.value.map((f) => f.field_code),
    );
    previewColumns.value = out.columns;
    previewRows.value = out.rows.slice(0, 8);
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : ui.errPreview;
    previewColumns.value = [];
    previewRows.value = [];
  } finally {
    previewLoading.value = false;
  }
}

function onToggleField(code: string, checked: boolean): void {
  const set = new Set(selectedKeys.value);
  if (checked) set.add(code);
  else set.delete(code);
  selectedKeys.value = [...set];
  schedulePreview();
}

function onSelectAll(checked: boolean): void {
  selectedKeys.value = checked ? selectableFields.value.map((f) => f.field_code) : [];
  schedulePreview();
}

function onSelectPane(pane: CubeField[], checked: boolean): void {
  const set = new Set(selectedKeys.value);
  for (const f of pane) {
    if (checked) set.add(f.field_code);
    else set.delete(f.field_code);
  }
  selectedKeys.value = [...set];
  schedulePreview();
}

function onActiveSubformChange(id: string): void {
  const mainKeep = selectedKeys.value.filter((code) => {
    const f = fields.value.find((x) => x.field_code === code);
    return f ? f.table_type !== 'sub' : false;
  });
  activeSubformId.value = id;
  if (id) {
    const opt = subformOptions.value.find((o) => o.id === id);
    selectedKeys.value = [...mainKeep, ...(opt?.fields.map((f) => f.field_code) ?? [])];
  } else {
    selectedKeys.value = mainKeep;
  }
  applyAutoDatasetName(id);
  schedulePreview();
}

function schedulePreview(): void {
  if (previewTimer) clearTimeout(previewTimer);
  previewTimer = setTimeout(() => {
    previewTimer = null;
    void loadPreview();
  }, 200);
}

async function onConfirm(): Promise<void> {
  error.value = '';
  if (!canSubmit.value || !systemId.value || !selectedMenu.value) {
    error.value = ui.errNeedPick;
    return;
  }
  submitting.value = true;
  try {
    const picked = pickedSelectable.value;
    const result = await registerCubeMenuDataset(props.appId, {
      system_id: systemId.value,
      column_id: selectedMenu.value.id,
      dataset_name: datasetName.value.trim(),
      app_name: activeApp.value?.name,
      app_code: activeApp.value?.code,
      menu_name: selectedMenu.value.name,
      group_path: selectedMenu.value.groupPath,
      fields: picked.map((f) => ({
        field_code: f.field_code,
        field_name: f.field_name,
        field_type: f.field_type,
      })),
    });
    emit('created', {
      sourceType: 'cube',
      datasetCode: result.source_code,
      datasetName: result.source_name || datasetName.value.trim(),
    });
    emit('close');
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : ui.errRegister;
  } finally {
    submitting.value = false;
  }
}

function cellText(row: Record<string, unknown>, col: string): string {
  const v = row[col];
  if (v === null || v === undefined) return '';
  return String(v);
}

function previewHeader(col: string): string {
  const f = fields.value.find((x) => x.field_code === col);
  return f?.field_name || col;
}
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="drawer-mask" @click.self="emit('close')">
      <aside class="drawer" role="dialog" aria-modal="true" aria-labelledby="cube-dataset-title">
        <header class="drawer__header">
          <div>
            <p class="drawer__eyebrow">{{ ui.eyebrow }}</p>
            <h2 id="cube-dataset-title" class="drawer__title">{{ ui.title }}</h2>
            <nav class="crumb" aria-label="breadcrumb">
              <span v-for="(c, i) in breadcrumb" :key="`${i}-${c}`">
                <span v-if="i > 0" class="crumb__sep">/</span>
                <span :class="{ crumb__cur: i === breadcrumb.length - 1 }">{{ c }}</span>
              </span>
            </nav>
          </div>
          <button type="button" class="drawer__close" :aria-label="ui.close" @click="emit('close')">
            {{ ui.closeMark }}
          </button>
        </header>

        <div class="drawer__layout">
          <aside class="drawer__pane drawer__left">
            <h4 class="section-title">{{ ui.pickApp }}</h4>
            <input
              v-model.trim="appKeyword"
              class="pane-search"
              type="search"
              :placeholder="ui.searchApp"
            />
            <p v-if="appsLoading" class="mini-hint">{{ ui.appsLoading }}</p>
            <ul v-else class="pick-list">
              <li
                v-for="app in filteredApps"
                :key="app.id"
                class="pick-list__item"
                :class="{ 'pick-list__item--active': systemId === app.id }"
                @click="systemId = app.id"
              >
                <div class="pick-list__name">{{ app.name }}</div>
                <div class="pick-list__code">{{ app.code }}</div>
              </li>
            </ul>
            <p v-if="!appsLoading && filteredApps.length === 0" class="mini-hint">
              {{ ui.noApps }}
            </p>
          </aside>

          <section class="drawer__pane drawer__center no-scrollbar">
            <h4 class="section-title">{{ ui.pickMenu }}</h4>
            <input
              v-if="systemId"
              v-model.trim="menuKeyword"
              class="pane-search"
              type="search"
              :placeholder="ui.searchMenu"
            />
            <p v-if="menusLoading" class="mini-hint">{{ ui.menusLoading }}</p>
            <p v-else-if="!systemId" class="mini-hint">{{ ui.pickAppFirst }}</p>
            <ul v-else class="menu-tree">
              <li
                v-for="node in visibleMenus"
                :key="node.key"
                class="menu-tree__item"
                :class="{
                  'menu-tree__item--active': selectedMenu?.id === node.id && node.selectable,
                  'menu-tree__item--group': !node.selectable,
                }"
                :style="{ paddingLeft: `${12 + node.depth * 14}px` }"
                @click="node.selectable ? onPickMenu(node) : toggleGroup(node)"
              >
                <span v-if="!node.selectable" class="menu-tree__twist" aria-hidden="true">
                  {{ isGroupCollapsed(node) ? '\u25B6' : '\u25BC' }}
                </span>
                <span class="menu-tree__name">{{ node.name }}</span>
                <span class="menu-tree__type">{{ nodeTypeLabel(node.nodeType) }}</span>
              </li>
            </ul>
            <p v-if="systemId && !menusLoading && visibleMenus.length === 0" class="mini-hint">
              {{ ui.noMenus }}
            </p>
          </section>

          <section class="drawer__pane drawer__right drawer__pane--grow no-scrollbar">
            <h4 class="section-title">{{ fieldsTitle }}</h4>
            <p v-if="fieldsLoading" class="mini-hint">{{ ui.fieldsLoading }}</p>
            <template v-else-if="fields.length > 0">
              <input
                v-model.trim="fieldKeyword"
                class="pane-search"
                type="search"
                :placeholder="ui.searchField"
              />
              <label class="check-all">
                <input
                  type="checkbox"
                  :checked="allChecked"
                  @change="onSelectAll(($event.target as HTMLInputElement).checked)"
                />
                {{ ui.selectAll }}
              </label>
              <div v-if="hasSubforms" class="field-split">
                <div class="field-pane">
                  <div class="field-group__head">
                    <span class="field-group__title">
                      {{
                        selectedMenu ? `${ui.mainTable} \u00B7 ${selectedMenu.name}` : ui.mainTable
                      }}
                    </span>
                    <label class="field-group__all">
                      <input
                        type="checkbox"
                        :checked="mainAllChecked"
                        @change="
                          onSelectPane(mainFields, ($event.target as HTMLInputElement).checked)
                        "
                      />
                      {{ ui.selectAll }}
                    </label>
                  </div>
                  <ul class="field-list field-list--nested">
                    <li v-for="f in mainFields" :key="f.field_code" class="field-item">
                      <label>
                        <input
                          type="checkbox"
                          :checked="selectedKeys.includes(f.field_code)"
                          @change="
                            onToggleField(f.field_code, ($event.target as HTMLInputElement).checked)
                          "
                        />
                        <span class="field-item__name">{{ f.field_name }}</span>
                        <span class="field-item__code">{{ f.field_code }}</span>
                      </label>
                    </li>
                  </ul>
                </div>
                <div class="field-pane">
                  <div class="field-group__head field-group__head--sub">
                    <span class="field-group__title">{{ ui.subForm }}</span>
                    <select
                      class="subform-select"
                      :value="activeSubformId"
                      @change="onActiveSubformChange(($event.target as HTMLSelectElement).value)"
                    >
                      <option value="">{{ ui.noSubform }}</option>
                      <option v-for="opt in subformOptions" :key="opt.id" :value="opt.id">
                        {{ opt.name }}
                      </option>
                    </select>
                    <label v-if="activeSubformId" class="field-group__all">
                      <input
                        type="checkbox"
                        :checked="subAllChecked"
                        @change="
                          onSelectPane(
                            activeSubformFields,
                            ($event.target as HTMLInputElement).checked,
                          )
                        "
                      />
                      {{ ui.selectAll }}
                    </label>
                  </div>
                  <ul v-if="activeSubformId" class="field-list field-list--nested">
                    <li v-for="f in activeSubformFields" :key="f.field_code" class="field-item">
                      <label>
                        <input
                          type="checkbox"
                          :checked="selectedKeys.includes(f.field_code)"
                          @change="
                            onToggleField(f.field_code, ($event.target as HTMLInputElement).checked)
                          "
                        />
                        <span class="field-item__name">{{ f.field_name }}</span>
                        <span class="field-item__code">{{ f.field_code }}</span>
                      </label>
                    </li>
                  </ul>
                  <p v-else class="mini-hint pane-hint">{{ ui.subformOnlyMain }}</p>
                </div>
              </div>
              <ul v-else class="field-list">
                <li v-for="f in visibleFields" :key="f.field_code" class="field-item">
                  <label>
                    <input
                      type="checkbox"
                      :checked="selectedKeys.includes(f.field_code)"
                      @change="
                        onToggleField(f.field_code, ($event.target as HTMLInputElement).checked)
                      "
                    />
                    <span class="field-item__name">{{ f.field_name }}</span>
                    <span class="field-item__code">{{ f.field_code }}</span>
                  </label>
                </li>
              </ul>
            </template>
            <p v-else class="mini-hint">{{ ui.pickFormMenu }}</p>

            <h4 class="section-title preview-title">{{ ui.preview }}</h4>
            <p v-if="previewLoading" class="mini-hint">{{ ui.previewLoading }}</p>
            <div v-else-if="visiblePreviewColumns.length > 0" class="preview-wrap">
              <table class="preview-table">
                <thead>
                  <tr>
                    <th v-for="col in visiblePreviewColumns" :key="col">
                      {{ previewHeader(col) }}
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, idx) in previewRows" :key="idx">
                    <td v-for="col in visiblePreviewColumns" :key="col">
                      {{ cellText(row, col) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <p v-else class="mini-hint">{{ ui.previewHint }}</p>
          </section>
        </div>

        <p v-if="error" class="drawer__error">{{ error }}</p>
        <footer class="drawer__footer">
          <label class="footer-name">
            <span>{{ ui.datasetName }}</span>
            <input v-model.trim="datasetName" type="text" :placeholder="ui.datasetPlaceholder" />
          </label>
          <div class="footer-actions">
            <button type="button" class="btn ghost" @click="emit('close')">{{ ui.cancel }}</button>
            <button
              type="button"
              class="btn primary"
              :disabled="!canSubmit || submitting"
              @click="onConfirm"
            >
              {{ submitting ? ui.submitting : ui.confirm }}
            </button>
          </div>
        </footer>
      </aside>
    </div>
  </Teleport>
</template>

<style scoped>
.drawer-mask {
  position: fixed;
  inset: 0;
  z-index: 60;
  display: flex;
  justify-content: flex-end;
  background: rgba(15, 23, 42, 0.35);
}
.drawer {
  width: min(1320px, 98vw);
  height: 100%;
  display: flex;
  flex-direction: column;
  background: #fff;
  box-shadow: -10px 0 30px rgba(15, 23, 42, 0.16);
  overflow: hidden;
}
.drawer__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  padding: 18px 20px;
  border-bottom: 1px solid #e5e7eb;
  flex-shrink: 0;
}
.drawer__eyebrow {
  margin: 0 0 4px;
  font-size: 12px;
  color: #1677ff;
  font-weight: 600;
}
.drawer__title {
  margin: 4px 0 0;
  font-size: 20px;
  font-weight: 600;
  color: #0f172a;
}
.crumb {
  margin-top: 8px;
  font-size: 12px;
  color: #64748b;
  line-height: 1.45;
}
.crumb__sep {
  margin: 0 6px;
  color: #cbd5e1;
}
.crumb__cur {
  color: #0f172a;
  font-weight: 600;
}
.drawer__close {
  width: 36px;
  height: 36px;
  border: 1px solid #d1d5db;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  font-size: 22px;
  color: #64748b;
  flex-shrink: 0;
}
.drawer__layout {
  display: flex;
  flex: 1;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
}
.drawer__pane {
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  min-height: 0;
  min-width: 0;
  padding: 14px 16px;
  overflow: hidden;
}
.drawer__pane--grow {
  flex: 1 1 auto;
  min-width: 380px;
}
.drawer__left {
  width: 260px;
  background: #f8fafc;
}
.drawer__center {
  width: 280px;
  border-left: 1px solid #e5e7eb;
  border-right: 1px solid #e5e7eb;
  overflow: auto;
}
.drawer__right {
  overflow: auto;
}
.section-title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}
.pane-search {
  width: 100%;
  height: 32px;
  margin-bottom: 10px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
  box-sizing: border-box;
  font-size: 12px;
  flex-shrink: 0;
}
.preview-title {
  margin-top: 18px;
}
.mini-hint {
  margin: 4px 0 0;
  font-size: 12px;
  color: #94a3b8;
}
.form-row {
  margin-top: 14px;
}
.form-row label {
  display: block;
  margin-bottom: 6px;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.form-row input {
  width: 100%;
  height: 34px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 8px;
  box-sizing: border-box;
}
.pick-list,
.menu-tree,
.field-list {
  list-style: none;
  margin: 0;
  padding: 0;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
}
.pick-list__item,
.menu-tree__item {
  padding: 10px 12px;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  margin-bottom: 8px;
  background: #fff;
  cursor: pointer;
}
.pick-list__item--active,
.menu-tree__item--active {
  border-color: #1677ff;
  background: #eff6ff;
  box-shadow: 0 0 0 1px #1677ff;
}
.menu-tree__item--group {
  cursor: pointer;
  background: transparent;
  border-color: transparent;
  font-weight: 600;
  color: #64748b;
}
.menu-tree__twist {
  width: 12px;
  flex-shrink: 0;
  font-size: 10px;
  color: #94a3b8;
}
.pick-list__name,
.menu-tree__name {
  font-size: 13px;
  font-weight: 600;
  color: #0f172a;
}
.pick-list__code,
.menu-tree__type,
.field-item__code {
  margin-top: 4px;
  font-size: 11px;
  color: #94a3b8;
}
.menu-tree__item {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.check-all {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 8px;
  font-size: 13px;
  color: #334155;
}
.field-split {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  min-height: 180px;
  flex: 1;
}
.field-pane {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  background: #fafbfc;
  overflow: hidden;
}
.field-group__head {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  background: #f8fafc;
  border-bottom: 1px solid #eef2f6;
  flex-shrink: 0;
}
.field-group__head--sub {
  flex-wrap: wrap;
}
.field-group__title {
  font-size: 12px;
  font-weight: 700;
  color: #334155;
}
.field-group__all {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-left: auto;
  font-size: 12px;
  color: #64748b;
}
.subform-select {
  flex: 1;
  min-width: 120px;
  height: 28px;
  border: 1px solid #dbe2ea;
  border-radius: 6px;
  padding: 0 8px;
  font-size: 12px;
  color: #0f172a;
  background: #fff;
}
.pane-hint {
  padding: 8px 10px;
}
.field-list--nested {
  flex: 1;
  padding: 8px 10px 4px;
  min-height: 0;
  overflow-y: auto;
}
.field-item {
  margin-bottom: 6px;
}
.field-item label {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
.field-item__name {
  font-weight: 600;
  color: #0f172a;
}
.preview-wrap {
  overflow: auto;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  max-height: 240px;
}
.preview-table {
  border-collapse: collapse;
  width: 100%;
  font-size: 12px;
}
.preview-table th,
.preview-table td {
  border-bottom: 1px solid #eef2f6;
  padding: 6px 8px;
  text-align: left;
  white-space: nowrap;
}
.preview-table th {
  background: #f8fafc;
  color: #475569;
}
.drawer__error {
  margin: 0;
  padding: 8px 20px;
  font-size: 13px;
  color: #dc2626;
  background: #fef2f2;
  flex-shrink: 0;
}
.drawer__footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 14px 20px;
  border-top: 1px solid #e5e7eb;
  flex-shrink: 0;
  background: #fff;
}
.footer-name {
  display: flex;
  align-items: center;
  gap: 8px;
  flex: 1;
  min-width: 0;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.footer-name input {
  flex: 1;
  max-width: 360px;
  height: 36px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
  box-sizing: border-box;
  font-size: 13px;
  font-weight: 400;
  color: #0f172a;
}
.footer-actions {
  display: flex;
  gap: 10px;
  flex-shrink: 0;
}
.btn {
  height: 36px;
  padding: 0 16px;
  border-radius: 8px;
  font-size: 14px;
  cursor: pointer;
  border: 1px solid transparent;
}
.btn.primary {
  background: #1677ff;
  color: #fff;
}
.btn.ghost {
  background: #fff;
  border-color: #dbe2ea;
  color: #475569;
}
.btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
.no-scrollbar {
  scrollbar-width: none;
}
.no-scrollbar::-webkit-scrollbar {
  display: none;
}
</style>
