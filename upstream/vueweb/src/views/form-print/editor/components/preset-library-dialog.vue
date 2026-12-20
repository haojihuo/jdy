<script setup lang="ts">
import { type Component, computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  ArrowLeft,
  ArrowRight,
  Box,
  Collection,
  Document,
  OfficeBuilding,
  Select,
} from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  PRESET_CATEGORY_LABELS,
  PRESET_SYSTEMS,
  type PrintTemplatePresetDetail,
  type PrintTemplatePresetListItem,
  getPrintTemplatePreset,
  listPrintTemplatePresets,
} from '@/views/form-print/service/print-template-preset';
import type { TemplateData } from '../types';

defineOptions({ name: 'PresetLibraryDialog' });

type LibraryView = 'systems' | 'forms' | 'detail';

const visible = defineModel<boolean>({ required: true });

const emit = defineEmits<{
  pick: [payload: { name: string; data: TemplateData }];
}>();

const loading = ref(false);
const loadingDetail = ref(false);
const picking = ref(false);
const fullscreen = ref(true);
const view = ref<LibraryView>('systems');
const items = ref<PrintTemplatePresetListItem[]>([]);
const selectedSystemCode = ref('');
const selectedCategory = ref('all');
const selectedItem = ref<PrintTemplatePresetListItem | null>(null);
const selectedDetail = ref<PrintTemplatePresetDetail | null>(null);

const selectedSystem = computed(
  () => PRESET_SYSTEMS.find((system) => system.code === selectedSystemCode.value) || null,
);

const availableSystems = computed(() =>
  PRESET_SYSTEMS.map((system) => ({
    ...system,
    count: items.value.filter((item) => item.system_code === system.code).length,
  })).filter((system) => system.count > 0),
);

const systemItems = computed(() =>
  items.value.filter((item) => item.system_code === selectedSystemCode.value),
);

const systemCategories = computed(() => {
  const values = new Set(systemItems.value.map((item) => item.module_code || item.category));
  return [
    { value: 'all', label: '全部' },
    ...Array.from(values).map((value) => ({
      value,
      label: PRESET_CATEGORY_LABELS[value] || value,
    })),
  ];
});

const filteredItems = computed(() => {
  if (selectedCategory.value === 'all') return systemItems.value;
  return systemItems.value.filter(
    (item) => (item.module_code || item.category) === selectedCategory.value,
  );
});

const dialogTitle = computed(() => {
  if (view.value === 'systems') return '平台模板中心';
  if (view.value === 'forms') return selectedSystem.value?.name || '平台模板中心';
  return selectedItem.value?.form_name || selectedItem.value?.name || '模板详情';
});

function systemIcon(code: string): Component {
  if (code === 'erp') return Box;
  if (code === 'mes') return Collection;
  return OfficeBuilding;
}

async function loadList(): Promise<void> {
  loading.value = true;
  try {
    items.value = await listPrintTemplatePresets();
  } catch (e: any) {
    ElMessage.error(`加载平台模板失败：${e?.message || '未知错误'}`);
    items.value = [];
  } finally {
    loading.value = false;
  }
}

function resetLibrary(): void {
  fullscreen.value = false;
  view.value = 'systems';
  selectedSystemCode.value = '';
  selectedCategory.value = 'all';
  selectedItem.value = null;
  selectedDetail.value = null;
}

watch(visible, (isVisible) => {
  if (!isVisible) return;
  resetLibrary();
  void loadList();
});

function openSystem(code: string): void {
  selectedSystemCode.value = code;
  selectedCategory.value = 'all';
  view.value = 'forms';
}

async function openDetail(item: PrintTemplatePresetListItem): Promise<void> {
  selectedItem.value = item;
  selectedDetail.value = null;
  view.value = 'detail';
  loadingDetail.value = true;
  try {
    selectedDetail.value = await getPrintTemplatePreset(item.id);
  } catch (e: any) {
    ElMessage.error(`打开预置模板失败：${e?.message || '未知错误'}`);
    view.value = 'forms';
  } finally {
    loadingDetail.value = false;
  }
}

function goBack(): void {
  if (view.value === 'detail') {
    view.value = 'forms';
    selectedDetail.value = null;
    return;
  }
  if (view.value === 'forms') {
    view.value = 'systems';
    selectedSystemCode.value = '';
  }
}

function onPick(): void {
  if (picking.value || !selectedDetail.value) return;
  picking.value = true;
  try {
    emit('pick', {
      name: selectedDetail.value.preset.name,
      data: selectedDetail.value.data as unknown as TemplateData,
    });
    visible.value = false;
  } finally {
    picking.value = false;
  }
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    v-model:fullscreen="fullscreen"
    :title="dialogTitle"
    width="min(920px, calc(100vw - 32px))"
    top="7vh"
    class="preset-center-dialog"
  >
    <template #title>
      <div class="preset-center__title">
        <ElButton
          v-if="view !== 'systems'"
          class="preset-center__back"
          :icon="ArrowLeft"
          text
          aria-label="返回上一级"
          @click="goBack"
        />
        <div>
          <div class="preset-center__title-main">{{ dialogTitle }}</div>
        </div>
      </div>
    </template>

    <div class="preset-center">
      <div v-if="loading" class="preset-center__state">
        <ElIcon class="is-loading" :size="28"><Document /></ElIcon>
        <span>正在加载平台模板…</span>
      </div>

      <template v-else-if="view === 'systems'">
        <section class="preset-center__hero">
          <div>
            <h2>选择业务系统</h2>
            <p>进入业务系统选择常用表单，选用后保存到「我的打印模板」</p>
          </div>
        </section>

        <section class="preset-center__section">
          <div class="preset-center__section-heading">
            <div>
              <h3>常用业务系统</h3>
              <p>当前已提供 {{ items.length }} 套可直接使用的打印模板</p>
            </div>
          </div>

          <div v-if="availableSystems.length" class="system-grid">
            <button
              v-for="system in availableSystems"
              :key="system.code"
              type="button"
              class="system-card"
              @click="openSystem(system.code)"
            >
              <span class="system-card__icon">
                <ElIcon :size="26"><component :is="systemIcon(system.code)" /></ElIcon>
              </span>
              <span class="system-card__content">
                <strong>{{ system.name }}</strong>
                <span>{{ system.description }}</span>
                <small>{{ system.count }} 个常用表单</small>
              </span>
              <ElIcon class="system-card__arrow"><ArrowRight /></ElIcon>
            </button>
          </div>
          <div v-else class="preset-center__empty">
            <p>暂时没有可用的平台模板</p>
            <p class="preset-center__empty-sub">
              平台模板由服务端预置库提供。本地未部署或列表为空时，请改用「新建模板」或「导入模板」。
            </p>
          </div>
        </section>
      </template>

      <template v-else-if="view === 'forms'">
        <section class="system-summary">
          <span class="system-summary__icon">
            <ElIcon :size="28"><component :is="systemIcon(selectedSystemCode)" /></ElIcon>
          </span>
          <div>
            <h2>{{ selectedSystem?.name }}</h2>
            <p>{{ selectedSystem?.description }}，共 {{ systemItems.length }} 个常用表单模板</p>
          </div>
        </section>

        <div class="preset-center__tabs" role="tablist" aria-label="业务模块">
          <button
            v-for="category in systemCategories"
            :key="category.value"
            type="button"
            role="tab"
            class="preset-center__tab"
            :class="{ active: selectedCategory === category.value }"
            :aria-selected="selectedCategory === category.value"
            @click="selectedCategory = category.value"
          >
            {{ category.label }}
          </button>
        </div>

        <div v-if="filteredItems.length" class="form-grid">
          <button
            v-for="item in filteredItems"
            :key="item.id"
            type="button"
            class="form-card"
            @click="openDetail(item)"
          >
            <span class="form-card__cover" :style="{ '--preset-cover': item.cover_color }">
              <span class="form-card__paper">
                <ElIcon :size="22"><Document /></ElIcon>
              </span>
              <span class="form-card__badge">{{ item.module_name }}</span>
            </span>
            <span class="form-card__body">
              <strong>{{ item.form_name || item.name }}</strong>
              <span>{{ item.description || '平台标准打印版式' }}</span>
              <small>
                查看模板详情
                <ElIcon><ArrowRight /></ElIcon>
              </small>
            </span>
          </button>
        </div>
        <div v-else class="preset-center__empty">该模块暂无平台模板</div>
      </template>

      <template v-else>
        <div v-if="loadingDetail" class="preset-center__state">
          <ElIcon class="is-loading" :size="28"><Document /></ElIcon>
          <span>正在打开模板详情…</span>
        </div>

        <div v-else-if="selectedDetail && selectedItem" class="template-detail">
          <section class="template-detail__preview">
            <div
              class="template-detail__cover"
              :style="{ '--preset-cover': selectedItem.cover_color }"
            >
              <div class="template-detail__paper">
                <ElIcon :size="54"><Document /></ElIcon>
                <strong>{{ selectedItem.form_name || selectedItem.name }}</strong>
                <span>平台标准打印版式</span>
              </div>
            </div>
            <p>选用后可继续在编辑器中调整字段、表格、页眉页脚和打印参数。</p>
          </section>

          <section class="template-detail__info">
            <div class="template-detail__tags">
              <ElTag effect="plain">{{ selectedItem.system_name }}</ElTag>
              <ElTag type="info" effect="plain">{{ selectedItem.module_name }}</ElTag>
            </div>
            <h2>{{ selectedItem.form_name || selectedItem.name }}</h2>
            <p class="template-detail__desc">
              {{ selectedItem.description || '平台标准打印版式' }}
            </p>

            <div class="template-detail__steps">
              <div>
                <span>
                  <ElIcon><Select /></ElIcon>
                </span>
                <div>
                  <strong>复制到我的模板</strong>
                  <p>平台原模板不会被修改，可在自己的模板中继续编辑。</p>
                </div>
              </div>
              <div>
                <span>
                  <ElIcon><Collection /></ElIcon>
                </span>
                <div>
                  <strong>自动匹配当前表单字段</strong>
                  <p>缺少的字段会在画布中标橙色，方便拖入对应字段替换。</p>
                </div>
              </div>
            </div>

            <div class="template-detail__notice">
              选用后会立即进入打印模板编辑器，保存前不会影响现有模板。
            </div>

            <div class="template-detail__actions">
              <ElButton :icon="ArrowLeft" @click="goBack">返回表单列表</ElButton>
              <ElButton type="primary" :loading="picking" :icon="Select" @click="onPick">
                选用此打印模板
              </ElButton>
            </div>
          </section>
        </div>
      </template>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.preset-center {
  min-height: 460px;
  max-height: calc(86vh - 90px);
  margin: -20px;
  padding: 20px 24px 28px;
  overflow: auto;
  background: #fff;
  color: #1f2937;
}

.preset-center__title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.preset-center__back {
  width: 32px;
  height: 32px;
  padding: 0;
  color: #64748b;
}

.preset-center__title-main {
  font-size: 16px;
  font-weight: 600;
  line-height: 24px;
}

.preset-center__hero {
  display: flex;
  align-items: center;
  justify-content: space-between;
  max-width: 1040px;
  min-height: 66px;
  margin: 0 auto 18px;
  padding: 13px 16px;
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  background: #f8fafc;
}

.preset-center__hero h2,
.system-summary h2,
.template-detail__info h2 {
  margin: 0;
  color: #111827;
  font-size: 16px;
  line-height: 1.3;
}

.preset-center__hero p,
.system-summary p {
  margin: 5px 0 0;
  color: #64748b;
  font-size: 12px;
}

.preset-center__section {
  max-width: 1040px;
  margin: 0 auto;
}

.preset-center__section-heading {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  margin-bottom: 10px;
}

.preset-center__section-heading h3 {
  margin: 0;
  color: #111827;
  font-size: 14px;
}

.preset-center__section-heading p {
  margin: 3px 0 0;
  color: #94a3b8;
  font-size: 12px;
}

.system-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.system-card,
.form-card {
  appearance: none;
  border: 1px solid #e2e8f0;
  background: #fff;
  color: inherit;
  cursor: pointer;
  text-align: left;
  transition:
    border-color 0.18s ease,
    background-color 0.18s ease;
}

.system-card {
  display: flex;
  align-items: center;
  min-height: 96px;
  padding: 14px;
  border-radius: 8px;
}

.system-card:hover,
.form-card:hover {
  border-color: #93c5fd;
  background: #f8fbff;
}

.system-card:focus-visible,
.form-card:focus-visible,
.preset-center__tab:focus-visible {
  outline: 3px solid rgb(59 130 246 / 28%);
  outline-offset: 2px;
}

.system-card__icon,
.system-summary__icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border-radius: 8px;
  background: #eff6ff;
  color: #2563eb;
}

.system-card__content {
  display: flex;
  min-width: 0;
  margin-left: 12px;
  flex: 1;
  flex-direction: column;
}

.system-card__content strong {
  color: #111827;
  font-size: 14px;
}

.system-card__content > span {
  margin-top: 4px;
  color: #64748b;
  font-size: 12px;
  line-height: 1.5;
}

.system-card__content small {
  margin-top: 6px;
  color: #2563eb;
  font-size: 12px;
}

.system-card__arrow {
  flex: 0 0 auto;
  color: #94a3b8;
}

.system-summary {
  display: flex;
  align-items: center;
  max-width: 1040px;
  margin: 0 auto 14px;
  padding: 13px 16px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #f8fafc;
}

.system-summary > div {
  margin-left: 12px;
}

.system-summary h2 {
  font-size: 15px;
}

.preset-center__tabs {
  display: flex;
  max-width: 1040px;
  margin: 0 auto 12px;
  gap: 8px;
}

.preset-center__tab {
  border: 1px solid #e2e8f0;
  border-radius: 18px;
  padding: 5px 13px;
  background: #fff;
  color: #475569;
  cursor: pointer;
  font-size: 13px;
}

.preset-center__tab.active {
  border-color: #3b82f6;
  background: #eff6ff;
  color: #2563eb;
  font-weight: 600;
}

.form-grid {
  display: grid;
  max-width: 1040px;
  margin: 0 auto;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
}

.form-card {
  display: flex;
  min-width: 0;
  min-height: 180px;
  overflow: hidden;
  border-radius: 8px;
  flex-direction: column;
  padding: 0;
}

.form-card__cover {
  position: relative;
  display: flex;
  min-height: 84px;
  align-items: center;
  justify-content: center;
  background: var(--preset-cover, #e8eaed);
}

.form-card__paper {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 42px;
  height: 52px;
  border: 1px solid rgb(148 163 184 / 35%);
  border-radius: 4px;
  background: rgb(255 255 255 / 90%);
  color: #64748b;
  box-shadow: 0 3px 8px rgb(15 23 42 / 8%);
}

.form-card__badge {
  position: absolute;
  left: 10px;
  bottom: 8px;
  border: 1px solid rgb(226 232 240 / 90%);
  border-radius: 5px;
  padding: 3px 9px;
  background: rgb(255 255 255 / 94%);
  color: #475569;
  font-size: 11px;
}

.form-card__body {
  display: flex;
  padding: 11px 12px 12px;
  flex: 1;
  flex-direction: column;
}

.form-card__body strong {
  color: #111827;
  font-size: 14px;
}

.form-card__body > span {
  display: -webkit-box;
  min-height: 34px;
  margin-top: 4px;
  overflow: hidden;
  color: #64748b;
  font-size: 12px;
  line-height: 1.55;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.form-card__body small {
  display: inline-flex;
  align-items: center;
  margin-top: auto;
  gap: 4px;
  color: #2563eb;
  font-size: 12px;
}

.template-detail {
  display: grid;
  max-width: 920px;
  margin: 0 auto;
  grid-template-columns: minmax(320px, 0.9fr) minmax(420px, 1.1fr);
  gap: 18px;
}

.template-detail__preview,
.template-detail__info {
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  background: #fff;
}

.template-detail__preview {
  padding: 16px;
}

.template-detail__cover {
  display: flex;
  min-height: 290px;
  align-items: center;
  justify-content: center;
  border-radius: 6px;
  background: var(--preset-cover, #e8eaed);
}

.template-detail__paper {
  display: flex;
  width: min(250px, 72%);
  aspect-ratio: 0.71;
  align-items: center;
  justify-content: center;
  border: 1px solid rgb(148 163 184 / 35%);
  border-radius: 8px;
  background: #fff;
  color: #64748b;
  box-shadow: 0 18px 36px rgb(15 23 42 / 14%);
  flex-direction: column;
}

.template-detail__paper strong {
  margin-top: 16px;
  color: #1f2937;
  font-size: 17px;
}

.template-detail__paper span {
  margin-top: 5px;
  color: #94a3b8;
  font-size: 11px;
}

.template-detail__preview > p {
  margin: 16px 4px 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.6;
}

.template-detail__info {
  padding: 22px;
}

.template-detail__tags {
  display: flex;
  margin-bottom: 18px;
  gap: 8px;
}

.template-detail__info h2 {
  font-size: 20px;
}

.template-detail__desc {
  margin: 8px 0 20px;
  color: #64748b;
  font-size: 14px;
  line-height: 1.7;
}

.template-detail__steps {
  display: flex;
  gap: 14px;
  flex-direction: column;
}

.template-detail__steps > div {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.template-detail__steps > div > span {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 9px;
  background: #eff6ff;
  color: #2563eb;
}

.template-detail__steps strong {
  color: #1f2937;
  font-size: 13px;
}

.template-detail__steps p {
  margin: 4px 0 0;
  color: #64748b;
  font-size: 12px;
  line-height: 1.55;
}

.template-detail__notice {
  margin-top: 18px;
  border: 1px solid #fde68a;
  border-radius: 10px;
  padding: 12px 14px;
  background: #fffbeb;
  color: #92400e;
  font-size: 12px;
  line-height: 1.55;
}

.template-detail__actions {
  display: flex;
  justify-content: flex-end;
  margin-top: 22px;
  gap: 10px;
}

.preset-center__state,
.preset-center__empty {
  display: flex;
  min-height: 260px;
  align-items: center;
  justify-content: center;
  flex-direction: column;
  gap: 8px;
  color: #94a3b8;
  font-size: 13px;
  text-align: center;
  padding: 24px;
}

.preset-center__empty-sub {
  margin: 0;
  max-width: 420px;
  line-height: 1.6;
  font-size: 12px;
}

@media (max-width: 900px) {
  .system-grid,
  .form-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .template-detail {
    grid-template-columns: 1fr;
  }

  .template-detail__cover {
    min-height: 300px;
  }
}

:deep(.preset-center-dialog.el-dialog.is-fullscreen .preset-center) {
  min-height: calc(100vh - 110px);
  max-height: none;
  padding: 24px clamp(24px, 4vw, 48px) 36px;
  background: #f8fafc;
}

:deep(.preset-center-dialog.el-dialog.is-fullscreen .preset-center__section),
:deep(.preset-center-dialog.el-dialog.is-fullscreen .preset-center__hero),
:deep(.preset-center-dialog.el-dialog.is-fullscreen .system-summary),
:deep(.preset-center-dialog.el-dialog.is-fullscreen .preset-center__tabs),
:deep(.preset-center-dialog.el-dialog.is-fullscreen .form-grid) {
  max-width: 1120px;
}

@media (max-width: 640px) {
  .preset-center {
    padding: 20px 16px 32px;
  }

  .system-grid,
  .form-grid {
    grid-template-columns: 1fr;
  }

  .preset-center__tabs {
    overflow-x: auto;
  }

  .preset-center__tab {
    flex: 0 0 auto;
  }

  .template-detail__info {
    padding: 24px;
  }

  .template-detail__actions {
    align-items: stretch;
    flex-direction: column-reverse;
  }
}
</style>
