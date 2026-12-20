<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { onBeforeRouteLeave } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElRadioButton,
  ElRadioGroup,
  ElSkeleton,
  ElSwitch,
  ElTag,
  ElTree,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  PURPOSES,
  fetchMetrics,
  fetchRoleOptions,
  fetchThreshold,
  fetchThresholdList,
  formatTime,
  partnerErrorText,
  previewThreshold,
  saveThreshold,
  showPartnerError,
} from '@/service/api/partner-flow';
import EligibilityItems from '@/views/partner-join/components/eligibility-items.vue';
import RuleTreeEditor from './components/rule-tree-editor.vue';

/**
 * 平台管理 → 门槛条件（routeKey platform-manage_partner-conditions，P2 §2、§8.2）。
 *
 * 左：角色 → 档位（「全部档位」= 不分档位的门槛）；右：选用途 → 条件树（AND/OR 两层）+ 是否拦申请、冷却期 + 用某企业试算。
 * 指标是代码注册的（GET /admin/flow/metrics），这里只配用哪些、参数和阈值。
 * 门槛只决定「能不能点申请」；流程里的「条件判断」可以再引用同一批指标。
 */
defineOptions({ name: 'PlatformManagePartnerConditions' });

const THRESHOLD_PURPOSES: Api.PartnerFlow.Purpose[] = ['onboard', 'add_role', 'upgrade', 'downgrade', 'renew', 'exit', 'reactivate'];

const loading = ref(false);
const roles = ref<Api.PartnerFlow.RoleOption[]>([]);
const metrics = ref<Api.PartnerFlow.Metric[]>([]);
const configured = ref<Set<string>>(new Set());

interface TreeNode {
  key: string;
  label: string;
  role_id: Api.PartnerFlow.Id;
  tier_id: Api.PartnerFlow.Id | null;
  children?: TreeNode[];
}

const treeData = computed<TreeNode[]>(() =>
  roles.value.map((r) => ({
    key: `r:${r.id}`,
    label: r.name,
    role_id: r.id,
    tier_id: null,
    children: [
      { key: `t:${r.id}:`, label: '全部档位', role_id: r.id, tier_id: null },
      ...r.tiers.map((t) => ({ key: `t:${r.id}:${t.id}`, label: t.name, role_id: r.id, tier_id: t.id })),
    ],
  })),
);

const current = reactive({ role_id: null as Api.PartnerFlow.Id | null, tier_id: null as Api.PartnerFlow.Id | null, label: '', purpose: 'onboard' as Api.PartnerFlow.Purpose });
const editing = ref<Api.PartnerFlow.Threshold | null>(null);
const editLoading = ref(false);
const saving = ref(false);
const savedSnapshot = ref('');
const dirty = computed(() => editing.value !== null && JSON.stringify(editing.value) !== savedSnapshot.value);

function configuredKey(roleId: unknown, tierId: unknown, purpose: string) {
  return `${roleId}|${tierId ?? ''}|${purpose}`;
}

async function loadBase() {
  loading.value = true;
  try {
    const [r, m, list] = await Promise.all([fetchRoleOptions(), fetchMetrics(), fetchThresholdList().catch(() => [])]);
    roles.value = r;
    metrics.value = m;
    configured.value = new Set(list.filter((t) => t.rule_tree?.items?.length).map((t) => configuredKey(t.role_id, t.tier_id, t.purpose)));
  } catch (e) {
    showPartnerError(e, '读取角色或指标失败');
  } finally {
    loading.value = false;
  }
}

async function confirmDiscard(): Promise<boolean> {
  if (!dirty.value) return true;
  try {
    await ElMessageBox.confirm('当前门槛有未保存的修改，放弃吗？', '未保存', { type: 'warning', confirmButtonText: '放弃修改', cancelButtonText: '留下' });
    return true;
  } catch {
    return false;
  }
}

onBeforeRouteLeave(confirmDiscard);

async function loadThreshold() {
  if (current.role_id === null) return;
  editLoading.value = true;
  try {
    const t = await fetchThreshold({ role_id: current.role_id, tier_id: current.tier_id, purpose: current.purpose });
    editing.value = {
      role_id: current.role_id,
      tier_id: current.tier_id,
      purpose: current.purpose,
      rule_tree: t?.rule_tree && Array.isArray(t.rule_tree.items) ? t.rule_tree : { logic: 'AND', items: [] },
      block_apply: t?.block_apply ?? true,
      reapply_cooldown_days: t?.reapply_cooldown_days ?? 30,
      guide_overrides: t?.guide_overrides ?? null,
      updated_at: t?.updated_at ?? null,
      updated_by_name: t?.updated_by_name ?? null,
      code: t?.code,
      name: t?.name,
      status: t?.status,
      shared_count: t?.shared_count,
    };
    savedSnapshot.value = JSON.stringify(editing.value);
  } catch (e) {
    showPartnerError(e, '读取门槛失败');
    editing.value = null;
  } finally {
    editLoading.value = false;
  }
}

async function onNodeClick(node: TreeNode) {
  if (node.key.startsWith('r:')) return;
  if (!(await confirmDiscard())) return;
  current.role_id = node.role_id;
  current.tier_id = node.tier_id;
  current.label = `${roles.value.find((r) => String(r.id) === String(node.role_id))?.name ?? ''} · ${node.label}`;
  loadThreshold();
}

let switching = false;
watch(
  () => current.purpose,
  async (_, old) => {
    if (switching) return;
    if (!(await confirmDiscard())) {
      switching = true;
      current.purpose = old;
      switching = false;
      return;
    }
    loadThreshold();
  },
);

/** 校验：每条条件选了指标、比较符，需要值的填了值 */
function check(): string | null {
  const t = editing.value;
  if (!t) return '请先选择';
  const leaves: Api.PartnerFlow.Condition[] = [];
  t.rule_tree.items.forEach((it) => {
    if ('items' in it && Array.isArray(it.items)) {
      if (!it.items.length) leaves.push({ cmp: 'eq' });
      it.items.forEach((x) => leaves.push(x as Api.PartnerFlow.Condition));
    } else leaves.push(it as Api.PartnerFlow.Condition);
  });
  for (const c of leaves) {
    if (!c.metric) return '有条件还没选指标（或有空分组）';
    if (c.cmp !== 'true' && c.cmp !== 'false' && (c.value === undefined || c.value === null || c.value === '' || (Array.isArray(c.value) && !c.value.length))) {
      return `「${metrics.value.find((m) => m.key === c.metric)?.name ?? c.metric}」还没填目标值`;
    }
    const m = metrics.value.find((x) => x.key === c.metric);
    const missing = (m?.params ?? []).find((p) => p.required && (c.params?.[p.key] === undefined || c.params?.[p.key] === null || c.params?.[p.key] === ''));
    if (missing) return `「${m?.name}」的参数「${missing.name}」必填`;
  }
  return null;
}

async function save() {
  const err = check();
  if (err) {
    ElMessage.warning(err);
    return;
  }
  const shared = editing.value?.shared_count ?? 0;
  if (shared > 1) {
    try {
      await ElMessageBox.confirm(`门槛组 ${editing.value?.code} 同时挂在 ${shared} 处（角色 / 档位 / 用途），保存会一起生效。继续？`, '共用门槛组', { type: 'warning' });
    } catch {
      return;
    }
  }
  saving.value = true;
  try {
    const t = editing.value!;
    const saved = await saveThreshold({ ...t, rule_tree: JSON.parse(JSON.stringify(t.rule_tree)) });
    if (saved?.updated_at) t.updated_at = saved.updated_at;
    if (saved?.code) t.code = saved.code;
    savedSnapshot.value = JSON.stringify(t);
    const k = configuredKey(t.role_id, t.tier_id, t.purpose);
    const set = new Set(configured.value);
    if (t.rule_tree.items.length) set.add(k);
    else set.delete(k);
    configured.value = set;
    ElMessage.success('已保存，企业端最多 5 分钟后看到新门槛');
  } catch (e) {
    showPartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

// ---- 试算 ----
const preview = reactive({ visible: false, companyId: '', running: false, result: null as Api.PartnerFlow.EvalResult | null, error: '' });

async function runPreview() {
  if (!editing.value) return;
  if (!/^\d+$/.test(preview.companyId.trim())) {
    preview.error = '请输入企业 ID（数字）';
    return;
  }
  preview.running = true;
  preview.error = '';
  try {
    preview.result = await previewThreshold(preview.companyId.trim(), JSON.parse(JSON.stringify(editing.value.rule_tree)));
  } catch (e) {
    preview.error = partnerErrorText(e, '试算失败');
  } finally {
    preview.running = false;
  }
}

function isConfigured(p: Api.PartnerFlow.Purpose) {
  return configured.value.has(configuredKey(current.role_id, current.tier_id, p));
}

onMounted(loadBase);
</script>

<template>
  <div class="ppc">
    <ElCard shadow="never">
      <div class="ppc-head">
        <div>
          <h1 class="ppc-title">门槛条件</h1>
          <p class="ppc-sub">按「角色 × 档位 × 用途」配置申请门槛。企业端看到逐条进度和「去完成」；不满足时可禁止点申请。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="loadBase">刷新</ElButton>
      </div>

      <div class="ppc-body">
        <aside class="ppc-tree">
          <ElSkeleton v-if="loading && !roles.length" :rows="6" animated />
          <ElEmpty v-else-if="!roles.length" :image-size="60" description="还没有角色类型" />
          <ElTree
            v-else
            :data="treeData"
            node-key="key"
            default-expand-all
            highlight-current
            :expand-on-click-node="false"
            :props="{ label: 'label', children: 'children' }"
            @node-click="onNodeClick"
          />
        </aside>

        <section class="ppc-main">
          <ElEmpty v-if="current.role_id === null" description="在左侧选择角色的「全部档位」或某个档位" />
          <template v-else>
            <div class="ppc-target">
              <b>{{ current.label }}</b>
              <ElRadioGroup v-model="current.purpose" size="small">
                <ElRadioButton v-for="p in THRESHOLD_PURPOSES" :key="p" :value="p">
                  {{ PURPOSES[p].label }}<span v-if="isConfigured(p)" class="ppc-dot">●</span>
                </ElRadioButton>
              </ElRadioGroup>
            </div>
            <ElSkeleton v-if="editLoading" :rows="5" animated />
            <template v-else-if="editing">
              <ElAlert
                v-if="current.tier_id === null"
                type="info"
                :closable="false"
                show-icon
                class="mb-10px"
                title="「全部档位」的门槛对该角色所有档位生效；某个档位另配了门槛时，以档位的为准。升级 / 降级按目标档位找门槛。"
              />
              <RuleTreeEditor :tree="editing.rule_tree" :metrics="metrics" />
              <ElForm label-width="150px" class="ppc-form">
                <ElFormItem label="不满足时禁止申请">
                  <ElSwitch v-model="editing.block_apply" />
                  <span class="ppc-muted ml-8px">关闭后只展示进度，不拦申请按钮</span>
                </ElFormItem>
                <ElFormItem label="被驳回后冷却期">
                  <ElInputNumber v-model="editing.reapply_cooldown_days" :min="0" :max="365" controls-position="right" />
                  <span class="ppc-muted ml-8px">天（0 = 不冷却；流程的「结束（驳回）」节点可覆盖）</span>
                </ElFormItem>
              </ElForm>
              <div class="ppc-foot">
                <span v-if="editing.updated_at" class="ppc-muted">最后修改 {{ formatTime(editing.updated_at) }} {{ editing.updated_by_name ?? '' }}</span>
                <ElTag v-if="dirty" type="warning" size="small">未保存</ElTag>
                <span class="flex-1" />
                <ElButton @click="preview.visible = true">用企业试算</ElButton>
                <ElButton :disabled="!dirty" @click="loadThreshold">撤销修改</ElButton>
                <ElButton type="primary" :loading="saving" :disabled="!dirty" @click="save">保存</ElButton>
              </div>
            </template>
          </template>
        </section>
      </div>
    </ElCard>

    <ElDialog v-model="preview.visible" title="用企业试算（按当前编辑中的条件，不保存）" width="560px">
      <div class="ppc-preview">
        <ElInput v-model="preview.companyId" placeholder="企业 ID" class="w-200px" @keyup.enter="runPreview" />
        <ElButton type="primary" :loading="preview.running" @click="runPreview">试算</ElButton>
      </div>
      <ElAlert v-if="preview.error" type="error" :title="preview.error" :closable="false" show-icon class="mt-8px" />
      <div v-if="preview.result" class="mt-12px">
        <ElTag :type="preview.result.passed ? 'success' : 'danger'">{{ preview.result.passed ? '满足，可以申请' : '不满足' }}</ElTag>
        <EligibilityItems :result="preview.result" class="mt-8px" />
      </div>
    </ElDialog>
  </div>
</template>

<style scoped>
.ppc-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: 12px;
}

.ppc-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.ppc-sub,
.ppc-muted {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ppc-body {
  display: grid;
  grid-template-columns: 240px 1fr;
  gap: 14px;
  min-height: 480px;
}

.ppc-tree {
  padding: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.ppc-main {
  min-width: 0;
}

.ppc-target {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
  margin-bottom: 12px;
}

.ppc-dot {
  margin-left: 3px;
  font-size: 9px;
  color: var(--el-color-success);
}

.ppc-form {
  margin-top: 14px;
}

.ppc-foot {
  display: flex;
  gap: 8px;
  align-items: center;
  padding-top: 12px;
  border-top: 1px solid var(--el-border-color-lighter);
}

.ppc-preview {
  display: flex;
  gap: 8px;
}
</style>
