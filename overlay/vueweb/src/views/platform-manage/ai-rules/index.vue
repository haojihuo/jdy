<script setup lang="ts">
import { onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElMessage,
  ElMessageBox,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  AI_RULE_STAGE_LABELS,
  type AiPlatformRulesView,
  type AiRule,
  type AiRuleInput,
  type AiRuleTemplate,
  createPlatformRule,
  deletePlatformRule,
  fetchPlatformRules,
  rulesErrorMessage,
  updatePlatformRule,
} from '@/service/api/ai-rules';
import RuleDialog from '@/views/ai-settings/rules/modules/rule-dialog.vue';

/**
 * 平台管理 → AI 生成规则（契约 17 · A7，AG2）。只有平台企业超管能看能改（后端再判一次）。
 * 平台规则对所有企业生效；标「强制」的企业不能关，其余的企业可以在自己的规则页关掉。
 */
const loading = ref(false);
const error = ref('');
const view = ref<AiPlatformRulesView | null>(null);
const dialogOpen = ref(false);
const editing = ref<AiRule | AiRuleTemplate | null>(null);
const saving = ref(false);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    view.value = await fetchPlatformRules();
  } catch (e) {
    error.value = rulesErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function stagesText(rule: AiRule) {
  const list = rule.stages.length ? rule.stages : (view.value?.types[rule.type]?.stages ?? []);
  return list.map(s => AI_RULE_STAGE_LABELS[s] ?? s).join('、') || '所有阶段';
}

function openNew(tpl: AiRuleTemplate | null) {
  editing.value = tpl;
  dialogOpen.value = true;
}

function openEdit(rule: AiRule) {
  editing.value = rule;
  dialogOpen.value = true;
}

async function submit(body: AiRuleInput) {
  saving.value = true;
  try {
    const current = editing.value;
    if (current && 'id' in current) await updatePlatformRule(current.id, body);
    else await createPlatformRule(body);
    ElMessage.success('已保存，对所有企业生效');
    dialogOpen.value = false;
    await load();
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function remove(rule: AiRule) {
  try {
    await ElMessageBox.confirm(`删除平台规则「${rule.title}」？所有企业都不再按它生成。`, '删除规则', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await deletePlatformRule(rule.id);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '删除失败'));
  }
}

async function patch(rule: AiRule, body: Partial<AiRuleInput>) {
  try {
    await updatePlatformRule(rule.id, body);
    await load();
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '保存失败'));
  }
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">AI 生成规则（平台）</div>
      <div class="text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
        对所有企业生效的生成约定。强制规则企业不能关；不强制的企业可在「AI 系统设置 → 生成规则」里关掉。企业还可以加自己的规则。
      </div>
    </div>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <ElCard shadow="never">
      <template #header>
        <div class="flex items-center gap-2">
          <span class="font-600">平台规则</span>
          <span class="text-12px text-[var(--el-text-color-secondary)]">{{ view?.rules.length ?? 0 }} / {{ view?.limit ?? 100 }}</span>
          <ElDropdown class="ml-auto" @command="(t: number) => openNew(view?.templates[t] ?? null)">
            <ElButton size="small">从模板添加</ElButton>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-for="(t, i) in view?.templates ?? []" :key="i" :command="i">{{ t.title }}</ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
          <ElButton size="small" type="primary" @click="openNew(null)">新建规则</ElButton>
        </div>
      </template>
      <ElTable v-loading="loading" :data="view?.rules ?? []" size="small" empty-text="还没有平台规则">
        <ElTableColumn label="规则" min-width="240">
          <template #default="{ row }">
            <div class="font-500">{{ row.title }}</div>
            <div class="text-12px text-[var(--el-text-color-secondary)]">{{ row.content }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="类型" width="140">
          <template #default="{ row }">
            {{ view?.types[row.type as AiRule['type']]?.label ?? row.type }}
            <ElTag v-if="!row.checkable" size="small" type="info" class="ml-1">只提示</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="阶段" width="200">
          <template #default="{ row }">{{ stagesText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="强制" width="80">
          <template #default="{ row }">
            <ElSwitch :model-value="row.mandatory" @update:model-value="v => patch(row, { mandatory: Boolean(v) })" />
          </template>
        </ElTableColumn>
        <ElTableColumn label="启用" width="80">
          <template #default="{ row }">
            <ElSwitch :model-value="row.enabled" @update:model-value="v => patch(row, { enabled: Boolean(v) })" />
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="120">
          <template #default="{ row }">
            <ElButton size="small" text type="primary" @click="openEdit(row)">编辑</ElButton>
            <ElButton size="small" text type="danger" @click="remove(row)">删除</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <RuleDialog
      v-model="dialogOpen"
      :types="view?.types ?? null"
      :stages="view?.stages ?? []"
      :rule="editing"
      platform
      :saving="saving"
      @submit="submit"
    />
  </div>
</template>
