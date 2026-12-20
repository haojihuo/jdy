<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElForm,
  ElFormItem,
  ElIcon,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { AdminReviewPanel, createReviewApi } from '@/components/admin-review';
import {
  CONFIG_CHANGES_BASE,
  type ConfigChange,
  type ConfigChangeCatalog,
  type ConfigChangeKey,
  actOnConfigChange,
  configChangeErrorMessage,
  configChangeReviewRequest,
  fetchConfigChangeCatalog,
  fetchConfigChanges,
  isStepUpError,
  submitConfigChange,
} from '@/service/api/config-changes';
import { currentText, execText, finished, inFlight, reasonError, selectableValues, statusMeta, submitBlockedReason } from './components/change-view';
import { clearOpsVerify, opsVerifyHeaders } from './components/use-ops-verify';

/**
 * 平台后台 Y5（A4 §2.4 B 类 / C9）：系统设置 → 配置变更单。
 *  - 可在线修改的只有首批 5 个低风险枚举键（登记表 × 网关写死名单 × root 执行器写死名单三重过滤），新值只能从选项里选；
 *  - 提交 / 复核都是 L3：要 2FA，且需要两位不同的平台员工复核（都不能是提交人）；
 *  - 批准后由服务器 root 执行器（server/37-config-executor.sh）约 1 分钟内执行：备份 → 写键 → 重跑脚本 → 健康检查，失败自动恢复；
 *  - 执行器开关 OPS_CONFIG_EXECUTOR_ENABLED 默认关（F7）：关着时只能查看、拒绝、撤回。
 */
defineOptions({ name: 'PlatformSysChanges' });

const catalog = ref<ConfigChangeCatalog | null>(null);
const items = ref<ConfigChange[]>([]);
const loading = ref(false);
const error = ref('');
const panel = ref<InstanceType<typeof AdminReviewPanel> | null>(null);

async function verify(): Promise<Record<string, string>> {
  return opsVerifyHeaders();
}

const reviewApi = createReviewApi(CONFIG_CHANGES_BASE, {
  request: async (method, url, body) => {
    try {
      return await configChangeReviewRequest(verify)(method, url, body);
    } catch (e) {
      if (isStepUpError(e)) clearOpsVerify();
      throw e;
    }
  },
});

const executorOn = computed(() => catalog.value?.executor_enabled === true);
const twoFactorReady = computed(() => catalog.value?.second_factor_ready === true);
const flying = computed(() => inFlight(items.value));
const done = computed(() => finished(items.value));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [c, l] = await Promise.all([fetchConfigChangeCatalog(), fetchConfigChanges('all', 100)]);
    catalog.value = c;
    items.value = l.items;
  } catch (e) {
    error.value = configChangeErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function reloadAll() {
  await load();
  await panel.value?.reload?.();
}

// ------------------------------------------------------------------ 发起
const dialog = ref(false);
const target = ref<ConfigChangeKey | null>(null);
const newValue = ref('');
const reason = ref('');
const submitting = ref(false);
const reasonMsg = computed(() => (reason.value ? reasonError(reason.value) : ''));

function blocked(k: ConfigChangeKey): string {
  return submitBlockedReason(k, { executor: executorOn.value, twoFactorReady: twoFactorReady.value });
}

function openSubmit(k: ConfigChangeKey) {
  target.value = k;
  newValue.value = '';
  reason.value = '';
  dialog.value = true;
}

async function doSubmit() {
  const k = target.value;
  if (!k || !newValue.value || reasonError(reason.value)) return;
  submitting.value = true;
  try {
    const headers = await verify();
    await submitConfigChange({ key: k.key, value: newValue.value, reason: reason.value.trim() }, headers);
    ElMessage.success('已提交，等待两位其他平台员工复核');
    dialog.value = false;
    await reloadAll();
  } catch (e) {
    if (isStepUpError(e)) clearOpsVerify();
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(configChangeErrorMessage(e, '提交失败'));
  } finally {
    submitting.value = false;
  }
}

// ------------------------------------------------------------------ 待执行的单：撤回 / 拒绝
async function act(c: ConfigChange, action: 'withdraw' | 'reject') {
  const r = await ElMessageBox.prompt(
    action === 'reject' ? '拒绝后执行器不会执行这张单。请写原因（提交人能看到）：' : '撤回后执行器不会执行这张单。可以写一下原因：',
    action === 'reject' ? `拒绝变更单 #${c.id}` : `撤回变更单 #${c.id}`,
    {
      inputType: 'textarea',
      inputValidator: (v: string) => (action === 'withdraw' || (v && v.trim().length > 0) ? true : '拒绝必须写原因'),
    },
  ).catch(() => null);
  if (!r) return;
  try {
    const headers = await verify();
    await actOnConfigChange(c.id, action, { reason: r.value?.trim() || undefined }, headers);
    ElMessage.success(action === 'reject' ? '已拒绝' : '已撤回');
    await reloadAll();
  } catch (e) {
    if (isStepUpError(e)) clearOpsVerify();
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(configChangeErrorMessage(e));
  }
}

onMounted(() => load());
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">配置变更单</div>
        <div class="text-12px text-gray-500">
          少数低风险配置在线修改：发起 → 两位其他平台员工复核（都要二次验证）→ 服务器执行器约 1 分钟内执行，失败自动恢复。
        </div>
      </div>
      <ElButton :loading="loading" @click="reloadAll">
        <ElIcon class="mr-1"><Refresh /></ElIcon>
        刷新
      </ElButton>
    </div>

    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />
    <ElAlert
      v-if="catalog && !executorOn"
      type="warning"
      show-icon
      :closable="false"
      class="mb-3"
      title="执行器未开启（OPS_CONFIG_EXECUTOR_ENABLED=false）"
      description="现在只能查看、拒绝、撤回；不能发起和复核通过。开启要由运维在服务器 jdy2.conf 里改 JDY2_OPS_CONFIG_EXECUTOR_ENABLED=true（安全复核后）。"
    />
    <ElAlert
      v-if="catalog && executorOn && !twoFactorReady"
      type="warning"
      show-icon
      :closable="false"
      class="mb-3"
      title="二次验证服务未就绪：L3 操作（发起、复核通过）暂不可用"
    />
    <ElAlert
      v-if="catalog && !catalog.snapshot_fresh"
      type="info"
      show-icon
      :closable="false"
      class="mb-3"
      title="配置快照不新鲜：当前值显示为「未知」，复核时不做基线比对"
    />

    <ElCard shadow="never" class="mb-3">
      <template #header>
        <div class="flex items-center justify-between">
          <span class="font-600">可在线修改的配置项</span>
          <span class="text-12px text-gray-500">首批 {{ catalog?.keys.length ?? 0 }} 项；其余配置仍需 SSH 改 jdy2.conf 并重跑脚本</span>
        </div>
      </template>
      <ElTable v-loading="Boolean(loading)" :data="catalog?.keys ?? []" size="small" empty-text="没有可在线修改的配置项（登记表未就绪时一律不开放）">
        <ElTableColumn label="配置项" min-width="200">
          <template #default="{ row }">
            <div>{{ row.label }}</div>
            <div class="text-12px text-gray-400">{{ row.key }} · {{ row.module_title }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="当前值" width="160">
          <template #default="{ row }">
            <ElTag size="small" :type="row.current.state === 'UNKNOWN' ? 'info' : 'success'">{{ currentText(row) }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="可选值" min-width="160">
          <template #default="{ row }">
            <span class="text-12px">{{ row.values.join(' / ') }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="生效方式" min-width="200">
          <template #default="{ row }">
            <div class="text-12px">重跑 {{ row.script }}</div>
            <div v-if="row.why" class="text-12px text-gray-400">{{ row.why }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="120" align="right">
          <template #default="{ row }">
            <ElTooltip :content="blocked(row)" :disabled="!blocked(row)" placement="left">
              <span>
                <ElButton size="small" type="primary" :disabled="Boolean(blocked(row))" @click="openSubmit(row)">发起变更</ElButton>
              </span>
            </ElTooltip>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <AdminReviewPanel ref="panel" :api="reviewApi" title="待复核（需两位不同员工）" :show-history="false" class="mb-3" @changed="load" />

    <ElCard v-if="flying.length" shadow="never" class="mb-3">
      <template #header><span class="font-600">待执行 / 执行中</span></template>
      <ElTable :data="flying" size="small">
        <ElTableColumn label="#" prop="id" width="70" />
        <ElTableColumn label="变更" prop="title" min-width="240" />
        <ElTableColumn label="状态" width="100">
          <template #default="{ row }">
            <ElTag size="small" :type="statusMeta(row.status).type">{{ statusMeta(row.status).label }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交 / 复核" min-width="200">
          <template #default="{ row }">
            <span class="text-12px">{{ row.requested_by_name }} → {{ row.reviews.map((r: { name: string | null }) => r.name).join('、') }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="120" align="right">
          <template #default="{ row }">
            <ElButton v-if="row.actions.withdraw" size="small" link type="warning" @click="act(row, 'withdraw')">撤回</ElButton>
            <ElButton v-if="row.actions.reject" size="small" link type="danger" @click="act(row, 'reject')">拒绝</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElCard shadow="never">
      <template #header><span class="font-600">处理记录</span></template>
      <ElTable :data="done" size="small" empty-text="还没有处理过的变更单">
        <ElTableColumn label="#" prop="id" width="70" />
        <ElTableColumn label="变更" prop="title" min-width="220" />
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="statusMeta(row.status).type">{{ statusMeta(row.status).label }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="结果" min-width="220">
          <template #default="{ row }">
            <div class="text-12px">{{ execText(row) || row.closed?.reason || '' }}</div>
            <div v-if="row.exec.finished_at || row.closed?.at" class="text-12px text-gray-400">{{ row.exec.finished_at || row.closed?.at }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交人" prop="requested_by_name" width="120" />
        <ElTableColumn label="原因" prop="note" min-width="160" show-overflow-tooltip />
      </ElTable>
    </ElCard>

    <ElDialog v-model="dialog" :title="target ? `发起变更：${target.label}` : '发起变更'" width="520px" destroy-on-close>
      <ElForm v-if="target" label-width="80px">
        <ElFormItem label="配置项">
          <span>{{ target.key }}</span>
        </ElFormItem>
        <ElFormItem label="当前值">
          <span>{{ currentText(target) }}</span>
        </ElFormItem>
        <ElFormItem label="新值" required>
          <ElSelect v-model="newValue" placeholder="只能从选项里选" class="w-full">
            <ElOption v-for="v in selectableValues(target)" :key="v" :label="v" :value="v" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="原因" required :error="reasonMsg">
          <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="为什么要改（5–500 字，复核人会看到）" />
        </ElFormItem>
        <ElAlert
          type="info"
          :closable="false"
          :title="`提交后需两位其他平台员工复核；通过后执行器约 1 分钟内备份 jdy2.conf → 写入 → 重跑 ${target.script} → 健康检查，失败自动恢复原值。批准后 ${catalog?.approve_ttl_hours ?? 24} 小时内未执行则作废。`"
        />
      </ElForm>
      <template #footer>
        <ElButton @click="dialog = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" :disabled="!newValue || Boolean(reasonError(reason))" @click="doSubmit">
          二次验证并提交
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>
