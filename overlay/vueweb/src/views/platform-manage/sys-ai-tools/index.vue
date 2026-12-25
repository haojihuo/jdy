<script setup lang="ts">
import { computed, nextTick, onActivated, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElCard, ElInput, ElMessage, ElTabPane, ElTable, ElTableColumn, ElTabs, ElTag } from 'element-plus';
import {
  type AiToolTemplateDetail,
  type AiToolTemplateSummary,
  contentErrorMessage,
  fetchToolTemplate,
  fetchToolTemplates,
  resetToolTemplateBuiltin,
  restoreToolTemplate,
  retireToolTemplate,
} from '@/service/api/ai-content';
import TemplateEditorDialog from './components/template-editor-dialog.vue';
import BindRulesPanel from './components/bind-rules-panel.vue';
import { askL2Reason } from './components/l2-confirm';
import { useTabStore } from '@/store/modules/tab';
import { extName } from '@/utils/ext-name';

/**
 * 平台管理 → AI 配置 → AI 小工具模板（平台后台第三波 Y4；A4 C8）。
 * 模板库：19 个内置模板（代码里的 JSON 作种子）+ 平台新增；可改版（版本 +1、留快照）、下架 / 重新上架、内置的可「恢复内置」。
 * 企业「从模板创建」读这里；下架后企业看不到、不能再创建，已创建的工具不受影响。
 * 自动绑定规则：AI 生成字段时按表单名关键词自动给表单挂小工具，可增删改、停用，带命中预览。写操作都按 L2（原因 + 确认）。
 */
defineOptions({ name: 'PlatformSysAiTools' });

const route = useRoute();
const tabStore = useTabStore();
/** 路由标题是写死的旧名字，页签和窗口标题在这里跟着扩展中心的总开关改 */
async function syncTitle() {
  await nextTick();
  if (route.name !== 'platform-manage_sys-ai-tools') return;
  tabStore.setTabLabel(extName.admin, tabStore.getTabIdByRoute(route));
  document.title = extName.admin;
}
watch(() => [extName.admin, route.fullPath], syncTitle, { immediate: true });
onActivated(syncTitle);

const tab = ref<'templates' | 'rules'>('templates');
const items = ref<AiToolTemplateSummary[]>([]);
const categories = ref<string[]>([]);
const loading = ref(false);
const error = ref('');
const keyword = ref('');
const rulesPanel = ref<InstanceType<typeof BindRulesPanel> | null>(null);

const rows = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  if (!k) return items.value;
  return items.value.filter(i => i.key.toLowerCase().includes(k) || i.name.toLowerCase().includes(k) || i.scenes.some(s => s.includes(k)));
});

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchToolTemplates();
    items.value = r.items;
    categories.value = r.categories;
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}
onMounted(load);

// ---------- 新增 / 改版 ----------
const editorOpen = ref(false);
const editing = ref<AiToolTemplateDetail | null>(null);

function openCreate() {
  editing.value = null;
  editorOpen.value = true;
}

async function openRevise(row: AiToolTemplateSummary) {
  try {
    editing.value = await fetchToolTemplate(row.key);
    editorOpen.value = true;
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '加载模板失败'));
  }
}

async function onSaved() {
  await load();
  rulesPanel.value?.reload();
}

// ---------- 下架 / 上架 / 恢复内置 ----------
async function retire(row: AiToolTemplateSummary) {
  const extra = row.bind_rules ? `有 ${row.bind_rules} 条自动绑定规则指向它，下架后这些规则命中时会跳过。` : '';
  const reason = await askL2Reason(`下架「${row.name}」`, `下架后所有企业都不能再从这个模板创建${extName.tool}（已创建的 ${row.usage.tools} 个${extName.tool}不受影响）。${extra}`);
  if (!reason) return;
  try {
    await retireToolTemplate(row.key, reason);
    ElMessage.success('已下架');
    await onSaved();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '下架失败'));
  }
}

async function restore(row: AiToolTemplateSummary) {
  const reason = await askL2Reason(`重新上架「${row.name}」`, '上架后所有企业都能在「从模板创建」里看到它。');
  if (!reason) return;
  try {
    await restoreToolTemplate(row.key, reason);
    ElMessage.success('已上架');
    await onSaved();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '上架失败'));
  }
}

async function resetBuiltin(row: AiToolTemplateSummary) {
  const reason = await askL2Reason(`「${row.name}」恢复内置`, '平台改版的内容会被代码里的内置版覆盖，之后跟随发版更新。');
  if (!reason) return;
  try {
    await resetToolTemplateBuiltin(row.key, reason);
    ElMessage.success('已恢复内置');
    await onSaved();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '恢复失败'));
  }
}
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">{{ extName.admin }}</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        企业「从模板创建」{{ extName.item }}、AI 生成时自动绑定{{ extName.item }}都读这里。修改对所有企业生效，需写原因并确认（L2），记入审计；已创建的{{ extName.tool }}不受影响。
      </div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElCard shadow="never">
      <ElTabs v-model="tab">
        <ElTabPane name="templates" label="模板库">
          <div class="mb-2 flex items-center gap-2">
            <ElInput v-model="keyword" placeholder="按标识 / 名称 / 场景筛选" clearable class="!w-260px" size="small" />
            <div class="flex-1" />
            <ElButton type="primary" size="small" @click="openCreate">新增模板</ElButton>
          </div>
          <ElTable v-loading="loading" :data="rows" size="small" row-key="key" empty-text="没有模板">
            <ElTableColumn label="模板" min-width="200">
              <template #default="{ row }">
                <div>{{ row.name }}</div>
                <div class="text-11px text-[var(--el-text-color-secondary)] font-mono">{{ row.key }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="说明" prop="description" min-width="220" show-overflow-tooltip />
            <ElTableColumn label="分类 / 方式" width="130">
              <template #default="{ row }">{{ row.category }} / {{ row.mode }}</template>
            </ElTableColumn>
            <ElTableColumn label="来源" width="150">
              <template #default="{ row }">
                <ElTag v-if="row.is_builtin" size="small">内置</ElTag>
                <ElTag v-else size="small" type="success">平台新增</ElTag>
                <ElTag v-if="row.is_builtin && !row.follow_builtin" size="small" type="warning" class="ml-1">已改版</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="版本" width="60"><template #default="{ row }">v{{ row.version }}</template></ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <ElTag v-if="row.status === 'retired'" size="small" type="info">已下架</ElTag>
                <ElTag v-else-if="row.invalid" size="small" type="danger">内容无效</ElTag>
                <ElTag v-else size="small" type="success">上架</ElTag>
                <div v-if="row.unavailable" class="text-11px text-[var(--el-color-warning)]">{{ row.unavailable }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="使用" width="120">
              <template #default="{ row }">{{ row.usage.tools }} 个{{ extName.tool }} / {{ row.usage.companies }} 家</template>
            </ElTableColumn>
            <ElTableColumn label="绑定规则" width="80">
              <template #default="{ row }">{{ row.bind_rules }}</template>
            </ElTableColumn>
            <ElTableColumn label="" width="200" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" size="small" @click="openRevise(row)">改版</ElButton>
                <ElButton v-if="row.status !== 'retired'" link type="danger" size="small" @click="retire(row)">下架</ElButton>
                <ElButton v-else link type="success" size="small" @click="restore(row)">上架</ElButton>
                <ElButton v-if="row.is_builtin && !row.follow_builtin" link type="warning" size="small" @click="resetBuiltin(row)">恢复内置</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
        <ElTabPane name="rules" label="自动绑定规则">
          <BindRulesPanel ref="rulesPanel" />
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <TemplateEditorDialog v-model="editorOpen" :template="editing" :categories="categories" @saved="onSaved" />
  </div>
</template>
