<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import axios from 'axios';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { http } from '../api/http';
import { formatApiErrorMessage } from '../utils/fileImportParse';
import FileImportDrawer from './FileImportDrawer.vue';
import DatabaseDatasetDialog from './data-factory/dataset/DatabaseDatasetDialog.vue';
import CubeDatasetDialog from './CubeDatasetDialog.vue';
import SourceTypeMenu from './SourceTypeMenu.vue';

const props = withDefaults(
  defineProps<{
    visible: boolean;
    /** 与编排页、保存接口一致的应用 ID；不传则读 VITE_DF_APP_ID / 默认 1 */
    appId?: number;
  }>(),
  { appId: undefined },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'confirm', payload: { sourceType: string; datasetCode: string; datasetName: string }): void;
}>();

type SourceOption = {
  code: string;
  name: string;
  originPath?: string;
  appName?: string;
  menuName?: string;
};

const sourceType = ref('cube');
const keyword = ref('');
const selectedCode = ref('');
const drawerVisible = ref(false);
const fileSourceOptions = ref<SourceOption[]>([]);
const fileLoading = ref(false);
const fileError = ref('');
const deletingFileCode = ref('');
const dbSourceOptions = ref<SourceOption[]>([]);
const dbLoading = ref(false);
const dbError = ref('');
const dbWizardVisible = ref(false);
const cubeSourceOptions = ref<SourceOption[]>([]);
const cubeLoading = ref(false);
const cubeError = ref('');
const cubeWizardVisible = ref(false);
/** 当前套餐不能新建外部数据源（基础版起可用）；查不到按可用处理，服务端还会再拦 */
const externalLocked = ref(false);

async function loadExternalAccess(): Promise<void> {
  try {
    const { data } = await http.get('/api/v1/connections/access');
    externalLocked.value = data?.data?.allowed === false;
  } catch {
    externalLocked.value = false;
  }
}

const currentOptions = computed(() => {
  const rows =
    sourceType.value === 'file'
      ? fileSourceOptions.value
      : sourceType.value === 'database'
        ? dbSourceOptions.value
        : sourceType.value === 'cube'
          ? cubeSourceOptions.value
          : [];
  const kw = keyword.value.trim().toLowerCase();
  if (!kw) return rows;
  return rows.filter((x) => sourceMatchesKeyword(x, kw));
});

type CubeGroup = { key: string; title: string; items: SourceOption[] };

const cubeGrouped = computed((): CubeGroup[] => {
  const rows = currentOptions.value;
  const map = new Map<string, SourceOption[]>();
  for (const item of rows) {
    const title = (item.appName || '').trim();
    const key = title || '__none__';
    const list = map.get(key) ?? [];
    list.push(item);
    map.set(key, list);
  }
  const out: CubeGroup[] = [];
  for (const [key, items] of map) {
    out.push({
      key,
      title: key === '__none__' ? '\u5176\u4ED6\u7CFB\u7EDF' : key,
      items,
    });
  }
  out.sort((a, b) => {
    if (a.key === '__none__') return 1;
    if (b.key === '__none__') return -1;
    return a.title.localeCompare(b.title, 'zh-CN');
  });
  return out;
});

const cubeHasNamedGroups = computed(
  () =>
    cubeGrouped.value.length > 1 ||
    (cubeGrouped.value[0]?.key !== '__none__' && cubeGrouped.value.length === 1),
);

function sourceMatchesKeyword(item: SourceOption, kw: string): boolean {
  return [item.name, item.code, item.originPath, item.appName, item.menuName].some(
    (s) => typeof s === 'string' && s.toLowerCase().includes(kw),
  );
}

function resolveAppId(): number {
  if (typeof props.appId === 'number' && Number.isInteger(props.appId) && props.appId > 0) {
    return props.appId;
  }
  const raw = import.meta.env.VITE_DF_APP_ID;
  const parsed = Number(raw);
  if (Number.isInteger(parsed) && parsed > 0) return parsed;
  return 1;
}

type FileSourceRow = {
  source_code?: string;
  source_name?: string;
  origin_path?: string | null;
  app_name?: string | null;
  menu_name?: string | null;
};

async function loadDataSourcesByType(
  sourceTypeFilter: 'file' | 'mysql' | 'cube_menu',
): Promise<SourceOption[]> {
  const appId = resolveAppId();
  const perPage = 200;
  const maxPages = 100;
  const merged: SourceOption[] = [];
  const seen = new Set<string>();
  let page = 1;
  let lastPage = 1;
  do {
    const { data } = await http.get('/api/v1/data-sources', {
      params: {
        app_id: appId,
        source_type: sourceTypeFilter,
        status: 1,
        per_page: perPage,
        page,
      },
    });
    const body = data as
      | {
          data?: unknown;
          meta?: { last_page?: number; current_page?: number; total?: number; per_page?: number };
        }
      | undefined;
    const raw = body?.data;
    const rows: FileSourceRow[] = Array.isArray(raw) ? (raw as FileSourceRow[]) : [];
    for (const x of rows) {
      const code = String(x.source_code ?? '');
      if (code === '' || seen.has(code)) continue;
      seen.add(code);
      const originPath = typeof x.origin_path === 'string' ? x.origin_path.trim() : '';
      const appName = typeof x.app_name === 'string' ? x.app_name.trim() : '';
      const menuName = typeof x.menu_name === 'string' ? x.menu_name.trim() : '';
      merged.push({
        code,
        name: String(x.source_name ?? code),
        originPath: originPath || undefined,
        appName: appName || undefined,
        menuName: menuName || undefined,
      });
    }
    const meta = body?.meta;
    if (typeof meta?.last_page === 'number' && meta.last_page >= 1) {
      lastPage = meta.last_page;
    } else if (typeof meta?.total === 'number' && meta.total >= 0) {
      const pp = typeof meta?.per_page === 'number' && meta.per_page > 0 ? meta.per_page : perPage;
      lastPage = Math.max(1, Math.ceil(meta.total / pp));
    } else {
      lastPage = rows.length < perPage ? page : page + 1;
    }
    page += 1;
  } while (page <= lastPage && page <= maxPages);
  return merged;
}

async function loadFileSources(): Promise<void> {
  fileLoading.value = true;
  fileError.value = '';
  try {
    fileSourceOptions.value = await loadDataSourcesByType('file');
  } catch (e: unknown) {
    let msg = '文件数据源加载失败';
    if (axios.isAxiosError(e)) {
      const ax = e.response?.data as { message?: string } | undefined;
      msg = (typeof ax?.message === 'string' && ax.message ? ax.message : null) || e.message || msg;
    } else if (e instanceof Error) {
      msg = e.message;
    }
    fileError.value = msg;
    fileSourceOptions.value = [];
  } finally {
    fileLoading.value = false;
  }
}

async function loadDbSources(): Promise<void> {
  dbLoading.value = true;
  dbError.value = '';
  try {
    dbSourceOptions.value = await loadDataSourcesByType('mysql');
  } catch (e: unknown) {
    let msg = '数据库数据集加载失败';
    if (axios.isAxiosError(e)) {
      const ax = e.response?.data as { message?: string } | undefined;
      msg = (typeof ax?.message === 'string' && ax.message ? ax.message : null) || e.message || msg;
    } else if (e instanceof Error) {
      msg = e.message;
    }
    dbError.value = msg;
    dbSourceOptions.value = [];
  } finally {
    dbLoading.value = false;
  }
}

async function loadCubeSources(): Promise<void> {
  cubeLoading.value = true;
  cubeError.value = '';
  try {
    cubeSourceOptions.value = await loadDataSourcesByType('cube_menu');
  } catch (e: unknown) {
    let msg = 'CUBE 数据源加载失败';
    if (axios.isAxiosError(e)) {
      const ax = e.response?.data as { message?: string } | undefined;
      msg = (typeof ax?.message === 'string' && ax.message ? ax.message : null) || e.message || msg;
    } else if (e instanceof Error) {
      msg = e.message;
    }
    cubeError.value = msg;
    cubeSourceOptions.value = [];
  } finally {
    cubeLoading.value = false;
  }
}

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    keyword.value = '';
    sourceType.value = 'cube';
    selectedCode.value = '';
    drawerVisible.value = false;
    fileError.value = '';
    dbError.value = '';
    cubeError.value = '';
    dbWizardVisible.value = false;
    cubeWizardVisible.value = false;
    void loadExternalAccess();
    void loadFileSources();
    void loadDbSources();
    void loadCubeSources();
  },
);

watch(
  () => sourceType.value,
  (v) => {
    selectedCode.value = '';
    keyword.value = '';
    if (v === 'file') void loadFileSources();
    if (v === 'database') void loadDbSources();
    if (v === 'cube') void loadCubeSources();
  },
);

watch(
  () => props.appId,
  () => {
    if (props.visible) {
      void loadFileSources();
      void loadDbSources();
      void loadCubeSources();
    }
  },
);

function confirm(): void {
  const selected = currentOptions.value.find((x) => x.code === selectedCode.value);
  if (!selected) return;
  emit('confirm', {
    sourceType: sourceType.value,
    datasetCode: selected.code,
    datasetName: selected.name,
  });
}

async function onDbDatasetCreated(payload: {
  sourceType: 'database';
  datasetCode: string;
  datasetName: string;
}): Promise<void> {
  dbWizardVisible.value = false;
  await loadDbSources();
  selectedCode.value = payload.datasetCode;
}

function useDbSourceNow(item: SourceOption): void {
  selectedCode.value = item.code;
  emit('confirm', { sourceType: 'database', datasetCode: item.code, datasetName: item.name });
}

async function onCubeDatasetCreated(payload: {
  sourceType: 'cube';
  datasetCode: string;
  datasetName: string;
}): Promise<void> {
  cubeWizardVisible.value = false;
  await loadCubeSources();
  selectedCode.value = payload.datasetCode;
  emit('confirm', {
    sourceType: 'cube',
    datasetCode: payload.datasetCode,
    datasetName: payload.datasetName,
  });
}

function useCubeSourceNow(item: SourceOption): void {
  selectedCode.value = item.code;
  emit('confirm', { sourceType: 'cube', datasetCode: item.code, datasetName: item.name });
}

async function onDrawerImported(payload: {
  sourceType: 'file';
  datasetCode: string;
  datasetName: string;
}): Promise<void> {
  drawerVisible.value = false;
  await loadFileSources();
  const found = fileSourceOptions.value.find((x) => x.code === payload.datasetCode);
  selectedCode.value = found?.code ?? payload.datasetCode;
}

function useSourceNow(item: SourceOption): void {
  selectedCode.value = item.code;
  emit('confirm', { sourceType: 'file', datasetCode: item.code, datasetName: item.name });
}

async function deleteFileSource(item: { code: string; name: string }): Promise<void> {
  const label = item.name || item.code;
  const accepted = await confirmDelete({
    message: `确定删除「${label}」吗？删除后列表中将不再显示，且无法恢复。`,
  });
  if (!accepted) return;

  deletingFileCode.value = item.code;
  try {
    await http.delete(`/api/v1/file-import/sources/${encodeURIComponent(item.code)}`, {
      params: { app_id: resolveAppId() },
    });
    if (selectedCode.value === item.code) selectedCode.value = '';
    await loadFileSources();
    ElMessage.success('删除成功');
  } catch (e: unknown) {
    ElMessage.error(formatApiErrorMessage(e, '删除失败，请重试'));
  } finally {
    deletingFileCode.value = '';
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="mask df-theme" @click.self="emit('close')">
      <div class="modal" role="dialog" aria-modal="true" aria-labelledby="df-modal-title">
        <header class="modal__header">
          <div>
            <p class="modal__eyebrow">新建数据流</p>
            <h2 id="df-modal-title" class="modal__title">选择数据源</h2>
            <p class="modal__subtitle">选择分类后在右侧挑选数据集，确认后将生成输入节点。</p>
          </div>
          <button type="button" class="btn btn--icon" aria-label="关闭" @click="emit('close')">
            ×
          </button>
        </header>

        <div class="modal__body">
          <aside class="modal__aside">
            <SourceTypeMenu :active-key="sourceType" :external-locked="externalLocked" @select="(k) => (sourceType = k)" />
          </aside>
          <main class="modal__main">
            <div v-if="sourceType === 'cube'" class="file-import-entry">
              <div class="file-import-entry__toolbar">
                <p class="file-import-entry__title">CUBE 魔方应用</p>
                <button type="button" class="btn btn--primary" @click="cubeWizardVisible = true">
                  从栏目接入
                </button>
              </div>
              <p class="file-import-entry__desc">
                选择已接入的 CUBE 栏目数据源。卡片会标明所属系统和栏目。
              </p>
              <label class="sr-only" for="df-cube-source-search">搜索</label>
              <div class="search-wrap">
                <span class="search-wrap__icon" aria-hidden="true">⌕</span>
                <input
                  id="df-cube-source-search"
                  v-model="keyword"
                  class="search"
                  type="search"
                  autocomplete="off"
                  placeholder="搜索 CUBE 数据源..."
                />
              </div>
              <p v-if="cubeError" class="file-import-entry__error">{{ cubeError }}</p>
              <p v-else-if="cubeLoading" class="file-import-entry__placeholder">
                CUBE 数据源加载中...
              </p>
              <div v-else-if="currentOptions.length > 0" class="cube-groups">
                <template v-for="group in cubeGrouped" :key="group.key">
                  <p v-if="cubeHasNamedGroups" class="list-group__title">{{ group.title }}</p>
                  <ul class="list">
                    <li
                      v-for="item in group.items"
                      :key="item.code"
                      class="list__item"
                      :class="{ 'list__item--active': item.code === selectedCode }"
                      role="option"
                      :aria-selected="item.code === selectedCode"
                      @click="selectedCode = item.code"
                    >
                      <div class="list__name">{{ item.name }}</div>
                      <div v-if="item.originPath" class="list__path">{{ item.originPath }}</div>
                      <div class="list__code">{{ item.code }}</div>
                      <button
                        type="button"
                        class="btn btn--ghost list__use-btn"
                        @click.stop="useCubeSourceNow(item)"
                      >
                        使用
                      </button>
                    </li>
                  </ul>
                </template>
              </div>
              <p v-else class="file-import-entry__placeholder">
                暂无 CUBE 数据源，请点击「从栏目接入」。
              </p>
            </div>
            <div v-else-if="sourceType === 'database'" class="file-import-entry">
              <div class="file-import-entry__toolbar">
                <p class="file-import-entry__title">从数据库</p>
                <button type="button" class="btn btn--primary" :disabled="externalLocked" @click="dbWizardVisible = true">
                  从数据库新建
                </button>
              </div>
              <p v-if="externalLocked" class="file-import-entry__error">连接外部数据库、上传文件建数据集，企业基础版起可用。已经建好的可以继续使用。</p>
              <p class="file-import-entry__desc">
                选择已有数据库数据集，或新建远程 MySQL 连接并勾选字段。
              </p>
              <label class="sr-only" for="df-db-source-search">搜索</label>
              <div class="search-wrap">
                <span class="search-wrap__icon" aria-hidden="true">⌕</span>
                <input
                  id="df-db-source-search"
                  v-model="keyword"
                  class="search"
                  type="search"
                  autocomplete="off"
                  placeholder="搜索数据库数据集..."
                />
              </div>
              <p v-if="dbError" class="file-import-entry__error">{{ dbError }}</p>
              <p v-else-if="dbLoading" class="file-import-entry__placeholder">
                数据库数据集加载中...
              </p>
              <ul v-else-if="currentOptions.length > 0" class="list">
                <li
                  v-for="item in currentOptions"
                  :key="item.code"
                  class="list__item"
                  :class="{ 'list__item--active': item.code === selectedCode }"
                  role="option"
                  :aria-selected="item.code === selectedCode"
                  @click="selectedCode = item.code"
                >
                  <div class="list__name">{{ item.name }}</div>
                  <div class="list__code">{{ item.code }}</div>
                  <button
                    type="button"
                    class="btn btn--ghost list__use-btn"
                    @click.stop="useDbSourceNow(item)"
                  >
                    使用
                  </button>
                </li>
              </ul>
              <p v-else class="file-import-entry__placeholder">
                暂无数据库数据集，请点击「从数据库新建」。
              </p>
            </div>
            <div v-else-if="sourceType === 'file'" class="file-import-entry">
              <div class="file-import-entry__toolbar">
                <p class="file-import-entry__title">文件导入</p>
                <button type="button" class="btn btn--primary" :disabled="externalLocked" @click="drawerVisible = true">
                  导入文件
                </button>
              </div>
              <p v-if="externalLocked" class="file-import-entry__error">连接外部数据库、上传文件建数据集，企业基础版起可用。已经建好的可以继续使用。</p>
              <p class="file-import-entry__desc">
                导入后可在下方直接选择已导入文件作为输入数据源。
              </p>
              <label class="sr-only" for="df-file-source-search">搜索</label>
              <div class="search-wrap">
                <span class="search-wrap__icon" aria-hidden="true">⌕</span>
                <input
                  id="df-file-source-search"
                  v-model="keyword"
                  class="search"
                  type="search"
                  autocomplete="off"
                  placeholder="搜索已导入文件名称或编码..."
                />
              </div>
              <p v-if="fileLoading" class="file-import-entry__placeholder">已导入文件加载中...</p>
              <p
                v-else-if="fileError && currentOptions.length === 0"
                class="file-import-entry__error"
              >
                {{ fileError }}
              </p>
              <ul v-else-if="currentOptions.length > 0" class="list">
                <li
                  v-for="item in currentOptions"
                  :key="item.code"
                  class="list__item"
                  :class="{ 'list__item--active': item.code === selectedCode }"
                  role="option"
                  :aria-selected="item.code === selectedCode"
                  @click="selectedCode = item.code"
                >
                  <div class="list__name">{{ item.name }}</div>
                  <div class="list__code">{{ item.code }}</div>
                  <div class="list__actions">
                    <button
                      type="button"
                      class="btn btn--ghost list__use-btn"
                      @click.stop="useSourceNow(item)"
                    >
                      使用
                    </button>
                    <button
                      type="button"
                      class="btn btn--ghost list__delete-btn"
                      :disabled="deletingFileCode === item.code"
                      @click.stop="deleteFileSource(item)"
                    >
                      {{ deletingFileCode === item.code ? '删除中…' : '删除' }}
                    </button>
                  </div>
                </li>
              </ul>
              <p v-else class="file-import-entry__placeholder">
                暂无已导入文件，请先点击右上角“导入文件”。
              </p>
            </div>
          </main>
        </div>

        <footer class="modal__footer">
          <button type="button" class="btn btn--ghost" @click="emit('close')">取消</button>
          <!-- 从文件：仅保留内容区「导入文件」，避免与底部主按钮重复 -->
          <button
            v-if="sourceType !== 'file' && sourceType !== 'database' && sourceType !== 'cube'"
            type="button"
            class="btn btn--primary"
            :disabled="!selectedCode"
            @click="confirm"
          >
            确认
          </button>
        </footer>
      </div>
    </div>
    <FileImportDrawer
      :visible="visible && drawerVisible"
      :app-id="resolveAppId()"
      @close="drawerVisible = false"
      @imported="onDrawerImported"
    />
    <DatabaseDatasetDialog
      :visible="visible && dbWizardVisible"
      :app-id="resolveAppId()"
      @close="dbWizardVisible = false"
      @created="onDbDatasetCreated"
    />
    <CubeDatasetDialog
      :visible="visible && cubeWizardVisible"
      :app-id="resolveAppId()"
      @close="cubeWizardVisible = false"
      @created="onCubeDatasetCreated"
    />
  </Teleport>
</template>

<style scoped>
.mask {
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  justify-content: center;
  align-items: center;
  padding: 24px;
  background: rgba(17, 24, 39, 0.45);
  backdrop-filter: blur(2px);
}

.modal {
  width: min(960px, 100%);
  max-height: min(88vh, 720px);
  display: flex;
  flex-direction: column;
  background: var(--df-card-bg);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-lg);
  box-shadow: var(--df-shadow-lg);
  overflow: hidden;
}

.modal__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding: 20px 22px 18px;
  border-bottom: 1px solid var(--df-border-subtle);
  background: linear-gradient(180deg, #ffffff 0%, #fafbff 100%);
}

.modal__eyebrow {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--df-primary-color);
}

.modal__title {
  margin: 0 0 6px;
  font-size: 18px;
  font-weight: 700;
  color: var(--df-text-primary);
}

.modal__subtitle {
  margin: 0;
  max-width: 520px;
  font-size: 13px;
  color: var(--df-text-secondary);
  line-height: 1.55;
}

.modal__body {
  display: grid;
  grid-template-columns: 220px 1fr;
  flex: 1;
  min-height: 0;
}

.modal__aside {
  padding: 16px 14px;
  border-right: 1px solid var(--df-border-color);
  background: var(--df-bg-color);
  overflow-y: auto;
}

.modal__main {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding: 16px 18px;
  overflow: hidden;
}

.file-import-entry {
  height: 100%;
  border: 1px dashed #dbe2ea;
  border-radius: 10px;
  background: #f8fafc;
  display: flex;
  flex-direction: column;
  padding: 14px;
  gap: 10px;
}

.file-import-entry__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.file-import-entry__title {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  color: #0f172a;
}

.file-import-entry__desc {
  margin: 0;
  font-size: 13px;
  color: #64748b;
}

.file-import-entry__error {
  margin: 0;
  font-size: 12px;
  color: #dc2626;
}

.file-import-entry__placeholder {
  margin: 0;
  padding: 18px 10px;
  text-align: center;
  font-size: 13px;
  color: #64748b;
}

.search-wrap {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 0 12px;
  height: 40px;
  background: var(--df-card-bg);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-md);
  box-shadow: var(--df-shadow-sm);
}

.search-wrap__icon {
  font-size: 14px;
  color: var(--df-text-tertiary);
}

.search {
  flex: 1;
  height: 100%;
  border: 0;
  outline: none;
  font-size: 14px;
  color: var(--df-text-primary);
  background: transparent;
}

.search::placeholder {
  color: var(--df-text-tertiary);
}

.list {
  list-style: none;
  margin: 14px 0 0;
  padding: 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 10px;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
  align-content: start;
}

.cube-groups {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
}

.cube-groups .list {
  margin-top: 8px;
  overflow: visible;
  flex: none;
}

.list-group__title {
  margin: 12px 0 0;
  font-size: 12px;
  font-weight: 700;
  color: #334155;
}

.list-group__title:first-child {
  margin-top: 4px;
}

.list__item {
  padding: 12px 14px;
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-md);
  background: var(--df-card-bg);
  cursor: pointer;
  transition:
    border-color 0.15s ease,
    box-shadow 0.15s ease,
    background 0.15s ease;
}

.list__item:hover {
  border-color: var(--df-primary-color);
  box-shadow: var(--df-shadow-sm);
}

.list__item--active {
  border-color: var(--df-primary-color);
  background: var(--df-primary-soft);
  box-shadow: 0 0 0 2px var(--df-primary-soft-strong);
}

.list__name {
  font-size: 14px;
  font-weight: 600;
  color: var(--df-text-primary);
}

.list__path {
  margin-top: 6px;
  font-size: 12px;
  color: #475569;
  line-height: 1.4;
  word-break: break-word;
}

.list__code {
  margin-top: 6px;
  font-size: 12px;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  color: var(--df-text-secondary);
  word-break: break-all;
}

.list__use-btn {
  flex: 1;
  height: 30px;
  padding: 0 10px;
  white-space: nowrap;
}

.list__item > .list__use-btn {
  margin-top: 10px;
  width: 100%;
}

.list__actions {
  display: flex;
  gap: 8px;
  margin-top: 10px;
}

.list__delete-btn {
  flex: 1 0 auto;
  min-width: 5.5em;
  height: 30px;
  padding: 0 10px;
  white-space: nowrap;
  color: #dc2626;
  border-color: #fecaca;
}

.list__delete-btn:hover:not(:disabled) {
  border-color: #dc2626;
  color: #b91c1c;
  background: #fef2f2;
}

.list__delete-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

.modal__footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 14px 18px;
  border-top: 1px solid var(--df-border-color);
  background: var(--df-card-bg);
}

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 36px;
  padding: 0 16px;
  font-size: 14px;
  font-weight: 500;
  border-radius: var(--df-radius-md);
  border: 1px solid transparent;
  cursor: pointer;
  transition:
    background 0.15s ease,
    border-color 0.15s ease,
    color 0.15s ease,
    opacity 0.15s ease;
}

.btn--primary {
  background: var(--df-primary-color);
  border-color: var(--df-primary-color);
  color: #fff;
  box-shadow: 0 2px 6px rgba(22, 119, 255, 0.35);
}

.btn--primary:hover:not(:disabled) {
  background: var(--df-primary-hover);
  border-color: var(--df-primary-hover);
}

.btn--primary:disabled {
  opacity: 0.45;
  cursor: not-allowed;
  box-shadow: none;
}

.btn--ghost {
  background: var(--df-card-bg);
  border-color: var(--df-border-color);
  color: var(--df-text-secondary);
}

.btn--ghost:hover {
  border-color: var(--df-primary-color);
  color: var(--df-primary-color);
}

.btn--icon {
  width: 36px;
  height: 36px;
  padding: 0;
  font-size: 22px;
  line-height: 1;
  color: var(--df-text-secondary);
  background: transparent;
  border-color: var(--df-border-color);
  border-radius: var(--df-radius-md);
}

.btn--icon:hover {
  color: var(--df-text-primary);
  border-color: var(--df-border-color);
  background: var(--df-bg-color);
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  padding: 0;
  margin: -1px;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
}
</style>
