<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { fetchAiAclMe } from '@/service/api/ai-system';
import {
  AI_RULE_STAGE_LABELS,
  type AiCompanyRulesView,
  type AiRule,
  type AiRuleInput,
  createCompanyRule,
  deleteCompanyRule,
  fetchCompanyRules,
  rulesErrorMessage,
  updateCompanyRule,
} from '@/service/api/ai-rules';
import RuleDialog from './modules/rule-dialog.vue';
import TemplateDialog from './modules/template-dialog.vue';

/**
 * AI 系统设置 → 生成规则（契约 30 · 2.7）。
 *
 * 只管本企业自己的规则。平台的基本要求照常生效，但不在这里展示。
 * 能程序检查的（必带字段、字段类型、命名、流程……）生成后会再查一遍，不合规让 AI 改一次，
 * 还不合规就在校验结果里标出来；其余的只是写进提示里提醒 AI。
 * 只有 AI 管理员能增删改，别人进来是只读。
 */
const loading = ref(true);
const error = ref('');
const view = ref<AiCompanyRulesView | null>(null);
const isAdmin = ref(false);
const dialogOpen = ref(false);
const templateOpen = ref(false);
const editing = ref<AiRule | null>(null);
const saving = ref(false);
const toggling = ref(0);

const rules = computed(() => view.value?.company ?? []);
const limit = computed(() => view.value?.limit ?? 100);
const canManage = computed(() => view.value?.can_manage ?? isAdmin.value);
const full = computed(() => rules.value.length >= limit.value);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    view.value = await fetchCompanyRules();
    // 规则接口没说能不能改时（旧后端），按 AI 权限名单判断；后端写接口还会再拦一道
    if (view.value.can_manage === undefined) {
      isAdmin.value = (await fetchAiAclMe().catch(() => null))?.role === 'admin';
    }
  } catch (e) {
    error.value = rulesErrorMessage(e, '规则没读出来，请稍后再试');
  } finally {
    loading.value = false;
  }
}

function typeLabel(rule: AiRule) {
  return view.value?.types[rule.type]?.label ?? rule.type;
}

function stagesText(rule: AiRule) {
  const list = rule.stages.length ? rule.stages : (view.value?.types[rule.type]?.stages ?? []);
  return list.map((s) => AI_RULE_STAGE_LABELS[s] ?? s).join('、') || '全过程';
}

function openDialog(rule: AiRule | null) {
  editing.value = rule;
  dialogOpen.value = true;
}

async function submit(body: AiRuleInput) {
  saving.value = true;
  try {
    if (editing.value) await updateCompanyRule(editing.value.id, body);
    else await createCompanyRule(body);
    ElMessage.success('已保存，下次生成就会照着做');
    dialogOpen.value = false;
    await load();
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '没保存上，请稍后再试'));
  } finally {
    saving.value = false;
  }
}

async function remove(rule: AiRule) {
  try {
    await ElMessageBox.confirm(`删除「${rule.title}」？以后生成系统不再照这条做，已经生成的系统不受影响。`, '删除规则', {
      confirmButtonText: '删除',
      cancelButtonText: '取消',
      type: 'warning',
    });
  } catch {
    return;
  }
  try {
    await deleteCompanyRule(rule.id);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '没删掉，请稍后再试'));
  }
}

async function toggle(rule: AiRule, enabled: boolean) {
  toggling.value = rule.id;
  try {
    await updateCompanyRule(rule.id, { enabled });
    rule.enabled = enabled;
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '没切换成，请稍后再试'));
  } finally {
    toggling.value = 0;
  }
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <ElCard shadow="never">
      <template #header>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
          <div class="min-w-260px flex-1">
            <div class="flex items-baseline gap-2">
              <h1 class="m-0 text-16px font-600">AI 生成规则</h1>
              <span v-if="view" class="text-13px text-[var(--el-text-color-secondary)]">{{ rules.length }} / {{ limit }} 条</span>
            </div>
            <p class="m-0 mt-1 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
              把企业统一的要求写在这里，AI 每次生成系统都会照着做。
              <template v-if="view && !canManage">只有 AI 管理员可以修改，你现在可以查看。</template>
            </p>
          </div>
          <template v-if="canManage">
            <ElButton :disabled="full" @click="openDialog(null)">自己写一条</ElButton>
            <ElButton type="primary" :disabled="full" @click="templateOpen = true">从模板添加</ElButton>
          </template>
        </div>
      </template>

      <ElAlert v-if="error" type="error" :title="error" :closable="false" class="!mb-3">
        <ElButton size="small" @click="load">再试一次</ElButton>
      </ElAlert>
      <ElAlert
        v-if="full && canManage"
        type="warning"
        :title="`已经有 ${limit} 条规则，到上限了。删掉不用的才能再加。`"
        :closable="false"
        class="!mb-3"
      />

      <div v-if="view && !rules.length && !loading" class="py-6">
        <ElEmpty :image-size="72" description="还没有规则">
          <p class="mb-3 mt-0 text-13px text-[var(--el-text-color-secondary)]">
            {{ canManage ? '模板里有几十条常用的，挑几条就能用。' : '需要的话，请联系 AI 管理员添加。' }}
          </p>
          <ElButton v-if="canManage" @click="templateOpen = true">看看模板</ElButton>
        </ElEmpty>
      </div>

      <ElTable v-else v-loading="loading" :data="rules" :row-class-name="({ row }: { row: AiRule }) => (row.enabled ? '' : 'rule-off')">
        <ElTableColumn label="规则" align="left" min-width="300">
          <template #default="{ row }">
            <div class="rule-title font-500">{{ row.title }}</div>
            <div v-if="row.content && row.content !== row.title" class="text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
              {{ row.content }}
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="类型" align="left" width="130">
          <template #default="{ row }">{{ typeLabel(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="怎么执行" align="left" width="140">
          <template #default="{ row }">
            <ElTag size="small" effect="plain" :type="row.checkable ? 'success' : 'info'">
              {{ row.checkable ? '程序自动检查' : '提醒 AI 遵守' }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="用在哪一步" align="left" width="180">
          <template #default="{ row }">{{ stagesText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="启用" align="left" width="90">
          <template #default="{ row }">
            <ElSwitch
              v-if="canManage"
              :model-value="row.enabled"
              :loading="toggling === row.id"
              :aria-label="`启用「${row.title}」`"
              @update:model-value="(v) => toggle(row, Boolean(v))"
            />
            <span v-else class="text-13px text-[var(--el-text-color-secondary)]">{{ row.enabled ? '已启用' : '已停用' }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="canManage" label="操作" width="130" align="right">
          <template #default="{ row }">
            <ElButton size="small" text type="primary" @click="openDialog(row)">修改</ElButton>
            <ElButton size="small" text type="danger" class="!ml-0" @click="remove(row)">删除</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <RuleDialog
      v-model="dialogOpen"
      :types="view?.types ?? null"
      :stages="view?.stages ?? []"
      :rule="editing"
      :saving="saving"
      @submit="submit"
    />
    <TemplateDialog v-model="templateOpen" :limit="limit" :existing="rules.length" @added="load" />
  </div>
</template>

<style scoped>
:deep(.rule-off .rule-title) {
  color: var(--el-text-color-secondary);
}
</style>
