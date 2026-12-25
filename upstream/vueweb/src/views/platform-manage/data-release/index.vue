<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElTabPane, ElTabs, ElTag } from 'element-plus';
import { type OpsMe, fetchOpsMe } from '@/service/api/ops';
import { fetchRuntime } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import BatchesTab from './components/batches-tab.vue';
import CaseDrawer from './components/case-drawer.vue';
import CasesTab from './components/cases-tab.vue';
import NoticesTab from './components/notices-tab.vue';
import ReleaseReasonDialog, { type ReasonTarget } from './components/release-reason-dialog.vue';
import ReviewDrawer from './components/review-drawer.vue';
import RulesTab from './components/rules-tab.vue';
import { type CaseAction, type CaseRow, PERM_APPROVE, PERM_EDIT, PERM_REQUEST_APPROVE, PERM_REQUEST_VIEW, type Runtime, timeText } from './data-release-model';

/**
 * 平台管理 → 企业客户 → 到期与数据释放（契约 product/67 §12，66 附图 1、2）。
 * 按钮按接口给的 can 加 /ops/me 的权限点显示，真正的判定在网关、custops 和 billing。
 */
defineOptions({ name: 'PlatformDataRelease' });

const tab = ref('cases');
const runtime = ref<Runtime | null>(null);
const runtimeError = ref('');
const showGates = ref(false);
async function loadRuntime() {
  try {
    runtime.value = await fetchRuntime();
    runtimeError.value = '';
  } catch (e) {
    runtime.value = null;
    runtimeError.value = jdy2ErrorMessage(e, '运行状态没有查到');
  }
}
const sw = (v: boolean | null) => (v === null ? '没查到' : v ? '开' : '关');
const gateGroups = computed(() =>
  [
    { key: 'freeze', name: '停用', items: runtime.value?.freeze_gates ?? [] },
    { key: 'purge', name: '清除数据', items: runtime.value?.gates ?? [] },
  ]
    .filter((g) => g.items.length)
    .map((g) => ({ ...g, bad: g.items.filter((i) => !i.ok).length })),
);

const me = ref<OpsMe | null>(null);
const meError = ref('');
const has = (p: string) => Boolean(me.value?.active && (me.value.is_super || me.value.perms?.includes(p)));
const canEdit = computed(() => has(PERM_EDIT));
const canApprove = computed(() => has(PERM_APPROVE));
const canApproveCase = computed(() => has(PERM_REQUEST_APPROVE));
const canViewCase = computed(() => canApproveCase.value || has(PERM_REQUEST_VIEW));
async function loadMe() {
  try {
    me.value = await fetchOpsMe();
    meError.value = '';
  } catch (e) {
    me.value = null;
    meError.value = jdy2ErrorMessage(e, '没查到你的权限');
  }
}

const casesTab = ref<InstanceType<typeof CasesTab> | null>(null);
const rulesTab = ref<InstanceType<typeof RulesTab> | null>(null);
const batchesTab = ref<InstanceType<typeof BatchesTab> | null>(null);
const dialog = ref(false);
const target = ref<ReasonTarget | null>(null);
const drawer = ref(false);
const drawerRow = ref<CaseRow | null>(null);
const review = ref(false);

function ask(t: ReasonTarget) {
  target.value = t;
  dialog.value = true;
}
const act = (action: CaseAction, row: CaseRow) => ask({ type: 'case', action, row });
function open(row: CaseRow) {
  drawerRow.value = row;
  drawer.value = true;
}
function reload() {
  void loadRuntime();
  void casesTab.value?.reload();
  void batchesTab.value?.reload();
}
function onReviewed() {
  reload();
  void rulesTab.value?.reload();
}

onMounted(() => {
  void loadRuntime();
  void loadMe();
});
</script>

<template>
  <div class="data-release">
    <ElCard shadow="never">
      <div class="data-release__head">
        <h2>到期与数据释放</h2>
        <div class="data-release__acts">
          <ElButton v-if="me?.active" @click="review = true">等批准的单子</ElButton>
          <template v-if="canEdit && runtime">
            <ElButton v-if="runtime.paused === true" @click="ask({ type: 'resume' })">申请恢复运行</ElButton>
            <ElButton v-else type="danger" plain @click="ask({ type: 'pause' })">暂停全部</ElButton>
          </template>
        </div>
      </div>

      <ElAlert v-if="runtimeError" class="mb-12px" type="error" :closable="false" :title="runtimeError"><ElButton size="small" @click="loadRuntime">重新查</ElButton></ElAlert>
      <div v-else-if="runtime" class="data-release__state">
        <span>总开关：<b>{{ sw(runtime.enabled) }}</b></span>
        <span>自动停用：<b>{{ sw(runtime.freeze_enabled) }}</b></span>
        <span>自动清除：<b>{{ sw(runtime.purge_enabled) }}</b>{{ runtime.purge_enabled === false ? '（只列清单）' : '' }}</span>
        <ElTag v-if="runtime.paused" type="danger" size="small">已全部暂停{{ runtime.paused_reason ? `：${runtime.paused_reason}` : '' }}</ElTag>
        <span class="data-release__sub">上次运行 {{ timeText(runtime.last_tick_at) }}</span>
        <ElButton v-for="g in gateGroups" :key="g.key" link type="primary" @click="showGates = !showGates">{{ g.bad ? `还有 ${g.bad} 项没准备好，现在不能${g.name}` : `${g.name}前的准备都做好了` }}</ElButton>
      </div>
      <ul v-for="group in showGates ? gateGroups : []" :key="group.key" class="data-release__gates">
        <li><b>{{ group.name }}前要准备好的</b></li>
        <li v-for="g in group.items" :key="g.code"><ElTag size="small" :type="g.ok ? 'success' : 'danger'">{{ g.ok ? '已好' : '没好' }}</ElTag> {{ g.label }}<span v-if="g.detail" class="data-release__sub">：{{ g.detail }}</span></li>
      </ul>
      <ElAlert v-if="runtime?.site_ok === false" class="mb-12px" type="error" :closable="false" title="系统认不出现在是哪个环境，停用和清除都不会执行。" />
      <ElAlert v-if="runtime?.gateway_alert" class="mb-12px" type="error" effect="dark" show-icon :closable="false" :title="runtime.gateway_alert" />
      <ElAlert v-if="runtime?.clock_alert" class="mb-12px" type="error" :closable="false" :title="`服务器时间不对，已停止处理：${runtime.clock_alert}`" />
      <ElAlert v-if="meError" class="mb-12px" type="warning" :closable="false" :title="`${meError}，操作按钮先不显示。`"><ElButton size="small" @click="loadMe">重新查权限</ElButton></ElAlert>

      <ElTabs v-model="tab">
        <ElTabPane label="待释放企业" name="cases"><CasesTab ref="casesTab" :can-edit="canEdit" @act="act" @open="open" /></ElTabPane>
        <ElTabPane label="规则设置" name="rules" lazy><RulesTab ref="rulesTab" :can-edit="canEdit" /></ElTabPane>
        <ElTabPane label="释放记录" name="batches" lazy><BatchesTab ref="batchesTab" :can-edit="canEdit" @submit="(batch) => ask({ type: 'batch', batch })" /></ElTabPane>
        <ElTabPane label="通知记录" name="notices" lazy><NoticesTab /></ElTabPane>
      </ElTabs>
    </ElCard>

    <ReleaseReasonDialog v-model="dialog" :target="target" @done="reload" @stale="reload" />
    <CaseDrawer v-model="drawer" :row="drawerRow" />
    <ReviewDrawer v-model="review" :can-approve="canApprove" :can-approve-case="canApproveCase" :show-case="canViewCase" @changed="onReviewed" />
  </div>
</template>

<style scoped>
.data-release__head,
.data-release__state,
.data-release__acts {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
}

.data-release__head {
  justify-content: space-between;
  margin-bottom: 12px;
}

.data-release__head h2 {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
}

.data-release__acts {
  gap: 8px;
}

.data-release__acts :deep(.el-button + .el-button) {
  margin-left: 0;
}

.data-release__state {
  margin-bottom: 12px;
  padding: 10px 14px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
}

.data-release__sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.data-release__gates {
  margin: 0 0 12px;
  padding: 0;
  line-height: 2;
  list-style: none;
}
</style>
