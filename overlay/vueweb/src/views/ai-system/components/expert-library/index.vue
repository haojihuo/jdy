<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { ElMessageBox } from 'element-plus';
import type { AiExpert, AiExpertInput } from '@/service/api/ai-expert';
import ExpertDialog from './expert-dialog.vue';
import KnowledgePanel from './knowledge-panel.vue';
import PackPanel from './pack-panel.vue';
import RouteTestPanel from './route-test-panel.vue';
import { useWorkflow } from './use-workflow';

defineOptions({ name: 'BasicSettingsAiWorkflow' });

const {
  experts,
  activeExpertId,
  activeExpert,
  editable,
  pack,
  knowledge,
  versions,
  loading,
  busy,
  parsing,
  loadExperts,
  selectExpert,
  stopPolling,
  saveExpert,
  removeExpert,
  feedFile,
  feedText,
  recompile,
  removeKnowledge,
  savePack,
  activateVersion,
} = useWorkflow();

const tab = ref<'knowledge' | 'pack' | 'route'>('pack');
const dialogVisible = ref(false);
const editing = ref<AiExpert | null>(null);

onMounted(loadExperts);
onBeforeUnmount(stopPolling);

function openCreate() {
  editing.value = null;
  dialogVisible.value = true;
}

function openEdit(expert: AiExpert) {
  editing.value = expert;
  dialogVisible.value = true;
}

async function onSubmit(input: AiExpertInput & { code?: string }) {
  const saved = await saveExpert(input, editing.value?.id ?? null);
  if (saved) dialogVisible.value = false;
}

async function confirmRemove(expert: AiExpert) {
  try {
    await ElMessageBox.confirm(
      `删除后，已经用它生成过的系统不受影响，但之后的需求不会再交给这位专家。`,
      `确认删除「${expert.name}」？`,
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  await removeExpert(expert.id);
}
</script>

<template>
  <div class="workflow">
    <ElCard class="workflow__intro" shadow="never">
      <div class="workflow__intro-text">
        <h3>AI 工作流管理</h3>
        <p>
          专家决定了 AI 生成系统时的行业水准。没有专家，一句「我要一套
          ERP」只能得到一套平均水平的通用 ERP；有了专家，AI
          会先判断这属于哪类系统、该追问什么，再按行业蓝本铺开模块与表单。
        </p>
      </div>
    </ElCard>

    <div class="workflow__body">
      <div class="workflow__aside">
        <div class="workflow__aside-head">
          <span class="workflow__aside-title">专家</span>
          <ElButton size="small" type="primary" link @click="openCreate">新建</ElButton>
        </div>

        <ElSkeleton
          v-if="loading && !experts.length"
          :rows="4"
          animated
          class="workflow__skeleton"
        />

        <ElEmpty v-else-if="!experts.length" description="还没有可用的专家" :image-size="80" />

        <div v-else class="workflow__cards">
          <button
            v-for="expert in experts"
            :key="expert.id"
            type="button"
            class="workflow__card"
            :class="{ 'workflow__card--active': expert.id === activeExpertId }"
            @click="selectExpert(expert.id)"
          >
            <div class="workflow__card-head">
              <span class="workflow__card-name">{{ expert.name }}</span>
              <ElTag v-if="expert.is_builtin" size="small" type="success" effect="plain">
                内置
              </ElTag>
              <ElTag v-if="expert.status === 'disabled'" size="small" type="info" effect="plain">
                停用
              </ElTag>
            </div>
            <p v-if="expert.description" class="workflow__card-desc">{{ expert.description }}</p>
            <div class="workflow__card-meta">
              <span>{{ expert.pack_stats.modules }} 模块</span>
              <span>{{ expert.pack_stats.forms }} 表单</span>
              <span v-if="expert.knowledge_count">{{ expert.knowledge_count }} 篇资料</span>
              <span v-else-if="expert.is_builtin">手写知识包</span>
            </div>
          </button>
        </div>
      </div>

      <ElCard v-if="activeExpert" class="workflow__main" shadow="never">
        <div class="workflow__main-head">
          <div class="workflow__main-title">
            <h4>{{ activeExpert.name }}</h4>
            <ElTag size="small" type="info" effect="plain">{{ activeExpert.code }}</ElTag>
            <ElTag v-if="activeExpert.pack_version" size="small" effect="plain">
              知识包 v{{ activeExpert.pack_version }}
            </ElTag>
          </div>
          <div class="workflow__main-ops">
            <!-- 内置专家全租户共用一份，只有平台公司的超管能改 -->
            <ElTooltip v-if="!editable" content="平台内置专家不可修改，如需调整请新建一个自建专家">
              <ElButton size="small" disabled>只读</ElButton>
            </ElTooltip>
            <template v-else>
              <ElButton size="small" @click="openEdit(activeExpert)">编辑</ElButton>
              <ElButton size="small" type="danger" plain @click="confirmRemove(activeExpert)">
                删除
              </ElButton>
            </template>
          </div>
        </div>

        <p v-if="activeExpert.persona" class="workflow__persona">{{ activeExpert.persona }}</p>

        <ElTabs v-model="tab" class="workflow__tabs">
          <ElTabPane label="知识包" name="pack">
            <PackPanel
              :pack="pack"
              :versions="versions"
              :editable="editable"
              :busy="busy"
              @save="savePack"
              @activate="activateVersion"
            />
          </ElTabPane>

          <ElTabPane name="knowledge">
            <template #label>
              知识库
              <ElBadge
                v-if="knowledge.length"
                :value="knowledge.length"
                type="info"
                class="workflow__badge"
              />
            </template>
            <KnowledgePanel
              :items="knowledge"
              :editable="editable"
              :busy="busy"
              :parsing="parsing"
              @file="feedFile"
              @paste="feedText"
              @recompile="recompile"
              @remove="removeKnowledge"
            />
          </ElTabPane>

          <ElTabPane label="路由试验" name="route">
            <RouteTestPanel :experts="experts" />
          </ElTabPane>
        </ElTabs>
      </ElCard>
    </div>

    <ExpertDialog v-model="dialogVisible" :expert="editing" :saving="busy" @submit="onSubmit" />
  </div>
</template>

<style scoped lang="scss">
.workflow {
  display: flex;
  flex-direction: column;
  gap: 16px;
  height: 100%;
  min-height: 0;
}

.workflow__intro :deep(.el-card__body) {
  padding: 14px 18px;
}

.workflow__intro-text h3 {
  margin: 0 0 4px;
  font-size: 15px;
  font-weight: 600;
  color: #1f2937;
}

.workflow__intro-text p {
  margin: 0;
  max-width: 1080px;
  font-size: 13px;
  line-height: 1.7;
  color: #64748b;
}

.workflow__body {
  display: flex;
  flex: 1;
  gap: 16px;
  min-height: 0;
}

.workflow__aside {
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
  width: 264px;
  padding: 12px;
  border: 1px solid #e6eaf0;
  border-radius: 10px;
  background: #fff;
  overflow: hidden;
}

.workflow__aside-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.workflow__aside-title {
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
}

.workflow__skeleton {
  padding: 8px 4px;
}

.workflow__cards {
  display: flex;
  flex-direction: column;
  gap: 8px;
  overflow-y: auto;
}

.workflow__card {
  padding: 10px 12px;
  border: 1px solid #e6eaf0;
  border-radius: 8px;
  background: #fff;
  text-align: left;
  cursor: pointer;
  transition:
    border-color 0.16s ease,
    background-color 0.16s ease;
}

.workflow__card:hover {
  border-color: #bfdbfe;
  background: #f8fafc;
}

.workflow__card--active {
  border-color: var(--el-color-primary);
  background: #eff6ff;
}

.workflow__card-head {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 4px;
}

.workflow__card-name {
  overflow: hidden;
  font-size: 13px;
  font-weight: 600;
  color: #1f2937;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.workflow__card-desc {
  display: -webkit-box;
  margin: 0 0 6px;
  overflow: hidden;
  font-size: 12px;
  line-height: 1.5;
  color: #94a3b8;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.workflow__card-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 11px;
  color: #cbd5e1;
}

.workflow__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

.workflow__main :deep(.el-card__body) {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  padding: 16px 18px;
  overflow: hidden;
}

.workflow__main-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.workflow__main-title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.workflow__main-title h4 {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}

.workflow__main-ops {
  display: flex;
  flex-shrink: 0;
  gap: 8px;
}

.workflow__persona {
  margin: 10px 0 0;
  padding: 10px 12px;
  border-left: 3px solid #dbeafe;
  border-radius: 0 6px 6px 0;
  background: #f8fafc;
  font-size: 12px;
  line-height: 1.7;
  color: #64748b;
  white-space: pre-wrap;
}

.workflow__tabs {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  margin-top: 8px;
}

.workflow__tabs :deep(.el-tabs__content) {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
}

.workflow__badge {
  margin-left: 4px;
}
</style>
