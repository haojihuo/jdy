<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useMediaQuery } from '@vueuse/core';
import { ElMessage, ElMessageBox } from 'element-plus';
import { ArrowDown, ArrowLeft, Plus, Refresh } from '@element-plus/icons-vue';
import {
  type DocgenAutomationMeta,
  DocgenError,
  type DocgenRule,
  type DocgenRuleQuota,
  deleteDocgenRule,
  disableDocgenRule,
  enableDocgenRule,
  fetchDocgenAutomationMeta,
  fetchDocgenRuleQuota,
  fetchDocgenRules,
} from '@/service/api/docgen';
import { type CounterMeta, type CounterRule, fetchCounterMeta } from '@/service/api/counters';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { withChainConfirm } from './chain-confirm';
import DocgenCounterEditor from './counter-editor.vue';
import DocgenCounterEnablePanel from './counter-enable-panel.vue';
import { editableHere } from './counter-form';
import DocgenCounterLedger from './counter-ledger.vue';
import DocgenCounterSection from './counter-section.vue';
import DocgenFollowsPanel from './follows-panel.vue';
import DocgenRuleEditor from './rule-editor.vue';
import DocgenTrialPanel from './trial-panel.vue';
import DocgenTriggersPanel from './triggers-panel.vue';
import DocgenWritebacksPanel from './writebacks-panel.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenRulesDialog' });

/**
 * 栏目配置里的「自动化」：这张表单什么时候、满足什么条件、自动做什么（生成单据、发站内通知）。
 * 列表、编辑、试运行、「执行记录」「回写记录」「跟随更新记录」在同一个对话框里切换。
 */
const props = defineProps<{
  systemId: number;
  columnId: number;
  columnName: string;
  /** 一打开就看这条规则的执行记录（失败提醒点进来的），并定位到这一次 */
  focus?: { ruleId: number; triggerId: number } | null;
}>();

const visible = defineModel<boolean>('visible', { required: true });

type View = 'list' | 'edit' | 'trial' | 'triggers' | 'writebacks' | 'follows' | 'c-edit' | 'c-enable' | 'c-ledger';

const view = ref<View>('list');
const loading = ref(false);
interface LoadError {
  title: string;
  note: string;
  retry: boolean;
  upgrade?: boolean;
}

const loadError = ref<LoadError | null>(null);
const rules = ref<DocgenRule[]>([]);
const meta = ref<DocgenAutomationMeta | null>(null);
/** 还能不能新建；null = 问不到，不拦 */
const quota = ref<DocgenRuleQuota | null>(null);
const busyRuleId = ref(0);
/** 正在编辑、试运行、看记录的那一条；新建时是 null */
const current = ref<DocgenRule | null>(null);
/** 自动加减：null = 没开放，页面上不出现 */
const counterMeta = ref<CounterMeta | null>(null);
const counter = ref<CounterRule | null>(null);
const counterEditor = ref<InstanceType<typeof DocgenCounterEditor> | null>(null);
const counterEnable = ref<InstanceType<typeof DocgenCounterEnablePanel> | null>(null);
const counterLedger = ref<InstanceType<typeof DocgenCounterLedger> | null>(null);
const counterNote = computed(() => {
  if (counterMeta.value?.is_flow) return '流程表单暂不支持，后续开放';
  if (counterMeta.value?.can_create === false) return counterMeta.value.message || '现在不能新建';
  return '提交后，另一张表里的数跟着加减';
});
const editorKey = ref(0);
const editor = ref<InstanceType<typeof DocgenRuleEditor> | null>(null);
const triggersPanel = ref<InstanceType<typeof DocgenTriggersPanel> | null>(null);
const writebacksPanel = ref<InstanceType<typeof DocgenWritebacksPanel> | null>(null);
const followsPanel = ref<InstanceType<typeof DocgenFollowsPanel> | null>(null);
const router = useRouter();
const narrow = useMediaQuery('(max-width: 760px)');

const STATUS_TEXT: Record<DocgenRule['status'], string> = { draft: '未启用', enabled: '已启用', disabled: '已停用' };

const dialogTitle = computed(() => {
  if (view.value === 'c-edit') return counter.value ? `编辑自动加减 · ${counter.value.name}` : `新建自动加减 · ${props.columnName}`;
  if (view.value === 'c-enable') return `试算并启用 · ${counter.value?.name ?? ''}`;
  if (view.value === 'c-ledger') return `加减记录 · ${counter.value?.name ?? ''}`;
  const name = current.value?.name ?? '';
  if (view.value === 'trial') return `试运行 · ${name}`;
  if (view.value === 'triggers') return `执行记录 · ${name}`;
  if (view.value === 'writebacks') return `回写记录 · ${name}`;
  if (view.value === 'follows') return `跟随更新记录 · ${name}`;
  if (view.value === 'edit') return current.value ? `编辑自动化规则 · ${name}` : `新建自动化规则 · ${props.columnName}`;
  return `自动化 · ${props.columnName}`;
});

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

function explainLoadError(e: unknown): LoadError {
  const code = e instanceof DocgenError ? e.code : '';
  const status = e instanceof DocgenError ? e.status : 0;
  if (code === 'FEATURE_NOT_IN_PLAN' || status === 402) {
    return { title: '当前套餐不含自动化', note: '升级套餐后就能用。以前配好的规则和已经生成的单据都还在。', retry: false, upgrade: true };
  }
  if (code === 'DOCGEN_ADMIN_ONLY') return { title: '只有企业管理员能设置自动化', note: '需要设置的话，请联系你们企业的管理员。', retry: false };
  if (code === 'DOCGEN_NO_DESIGN') return { title: `你没有「${props.columnName}」的设计权限`, note: '请联系管理员给你开通这张表单的设计权限。', retry: false };
  return { title: '规则没有取到', note: messageOf(e), retry: true };
}

async function loadRules() {
  loading.value = true;
  loadError.value = null;
  try {
    const [list, info, left] = await Promise.all([
      fetchDocgenRules(props.systemId, props.columnId),
      meta.value ?? fetchDocgenAutomationMeta(),
      fetchDocgenRuleQuota(),
    ]);
    rules.value = list.items;
    meta.value = info;
    quota.value = left;
  } catch (e) {
    rules.value = [];
    loadError.value = explainLoadError(e);
  } finally {
    loading.value = false;
  }
}

async function loadCounterMeta() {
  try {
    counterMeta.value = await fetchCounterMeta(props.systemId, props.columnId);
  } catch {
    // 问不到就先不显示这一块，不影响上面的规则；重新打开会再问
    counterMeta.value = null;
  }
}

/** 提示条：自动化现在停着、刚停过一段、排队太多 */
const banners = computed(() => {
  const m = meta.value;
  if (!m) return [];
  const list: Array<{ key: string; type: 'error' | 'warning'; title: string }> = [];
  if (m.plan?.stopped && m.plan.message) list.push({ key: 'plan', type: 'error', title: m.plan.message });
  if (m.state_message) list.push({ key: 'state', type: m.state === 'off' ? 'error' : 'warning', title: m.state_message });
  if (m.gap?.message && m.gap.message !== m.state_message) list.push({ key: 'gap', type: 'warning', title: m.gap.message });
  if (m.queue?.message) list.push({ key: 'queue', type: 'warning', title: m.queue.message });
  return list;
});

/** 启用着、但现在不会执行：绿色的「已启用」旁边要说清楚 */
const idleNow = (rule: DocgenRule) => rule.status === 'enabled' && Boolean(rule.auto_notice);

/** 名额是套餐给的才升级得了；每家企业的总上限升级也没用 */
const canUpgrade = computed(() => quota.value?.reason === 'PLAN' || (quota.value?.reason === 'LIMIT' && quota.value.limit < 200));

function goUpgrade() {
  visible.value = false;
  router.push({ path: '/plan-center', query: { tab: 'plans' } });
}

watch(visible, async (open) => {
  // 关掉时回到列表：里面的面板卸载，各自的定时刷新也就停了
  view.value = 'list';
  current.value = null;
  if (!open) return;
  meta.value = null;
  counterMeta.value = null;
  loadCounterMeta();
  await loadRules();
  const { ruleId = 0 } = props.focus ?? {};
  if (!ruleId || !visible.value || loadError.value || view.value !== 'list') return;
  const rule = rules.value.find((r) => r.id === ruleId);
  if (rule) show('triggers', rule);
  else ElMessage.warning('这条规则已经删掉了');
}, { immediate: true });

// ---------- 列表里每一格的说法 ----------

const generates = (rule: DocgenRule) => rule.config.generate?.enabled !== false;
const notifies = (rule: DocgenRule) => rule.config.auto?.on === 'submitted' && rule.config.notify?.enabled === true;
const isSubmitRule = (rule: DocgenRule) => rule.config.auto?.enabled === true && rule.config.auto.on === 'submitted';

function whenText(rule: DocgenRule): string {
  const parts: string[] = [];
  if (rule.config.auto?.enabled) parts.push({ submitted: '有人提交时', approved: '流程通过时', rejected: '流程被拒绝时' }[rule.config.auto.on]);
  if (generates(rule) && rule.config.manual?.enabled !== false) parts.push('手工点「生成单据」');
  const count = rule.config.conditions?.length ?? 0;
  return (parts.join('、') || '—') + (count ? `（${count} 个条件）` : '');
}

function doText(rule: DocgenRule): string {
  const parts: string[] = [];
  if (generates(rule)) {
    const how = { group: '几条合成一张', row: '明细一行一张', record: '' }[rule.split_mode];
    parts.push(`生成「${rule.target_name || `栏目 #${rule.target_column_id}`}」${how ? `（${how}）` : ''}`);
  }
  if (notifies(rule)) parts.push('发站内通知');
  return parts.join('，') || '—';
}

interface RunLink {
  view: View;
  text: string;
  failed: number;
}

/** 「执行记录」那一格：自动执行的、回写的、跟随更新的，各有各的记录 */
function runLinks(rule: DocgenRule): RunLink[] {
  const follows = rule.follow_failed ?? 0;
  const out: RunLink[] = [];
  if (rule.config.auto?.enabled || rule.auto_failed > 0) out.push({ view: 'triggers', text: '执行记录', failed: rule.auto_failed });
  if (rule.config.writebacks?.length || rule.writeback_failed > 0) out.push({ view: 'writebacks', text: '回写', failed: rule.writeback_failed });
  // 并单的规则都有「跟随更新」可看：没开自动跟随的，手工点「按来源更新」也记在里面
  if (rule.split_mode === 'group' || follows > 0) out.push({ view: 'follows', text: '跟随更新', failed: follows });
  return out;
}

// ---------- 切换 ----------

function show(to: View, rule: DocgenRule | null) {
  current.value = rule;
  if (to === 'edit') editorKey.value += 1;
  view.value = to;
}

function backToList() {
  view.value = 'list';
  current.value = null;
  counter.value = null;
  loadRules();
  loadCounterMeta();
}

function showCounter(to: 'c-edit' | 'c-enable' | 'c-ledger', rule: CounterRule | null) {
  if (to === 'c-edit' && rule && !editableHere(rule)) {
    ElMessageBox.alert('这条规则是通过接口配的，页面上改不了，可以停用。', '不能在这里编辑', { confirmButtonText: '知道了' }).catch(() => undefined);
    return;
  }
  counter.value = rule;
  editorKey.value += 1;
  view.value = to;
}

function onEditorFailed(message: string) {
  view.value = 'list';
  current.value = null;
  ElMessageBox.alert(message, '现在还打不开', { confirmButtonText: '知道了' }).catch(() => undefined);
}

/** 启用 / 停用；成功返回 true */
async function toggle(rule: DocgenRule): Promise<boolean> {
  if (busyRuleId.value) return false;
  const enabled = rule.status === 'enabled';
  busyRuleId.value = rule.id;
  try {
    let warnings: string[] = [];
    if (enabled) {
      warnings = (await disableDocgenRule(rule.id)).warnings ?? [];
      ElMessage.success('已停用，这条规则不再执行');
    } else {
      warnings = (await withChainConfirm((ok) => enableDocgenRule(rule.id, ok))).warnings ?? [];
      ElMessage.success(rule.config.auto?.enabled ? '已启用，从现在起自动执行，之前的单据不补' : '已启用');
    }
    await loadRules();
    if (warnings.length) ElMessageBox.alert(warnings.join('\n'), '有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
    return true;
  } catch (e) {
    if (e instanceof DocgenError && e.code === 'CANCELLED') return false;
    const detail = e instanceof DocgenError && e.errors.length > 1 ? e.errors.join('\n') : messageOf(e);
    ElMessageBox.alert(detail, enabled ? '没有停用' : '没有启用', { confirmButtonText: '知道了' }).catch(() => undefined);
    return false;
  } finally {
    busyRuleId.value = 0;
  }
}

async function enableAfterTrial() {
  if (current.value && (await toggle(current.value))) show('list', null);
}

async function remove(rule: DocgenRule) {
  try {
    await ElMessageBox.confirm('删除后这条规则不再执行；已经生成的单据和它们之间的关联都保留。', `删除自动化规则「${rule.name}」？`, {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
      confirmButtonClass: 'el-button--danger',
    });
  } catch {
    return;
  }
  try {
    const { warnings } = await deleteDocgenRule(rule.id);
    ElMessage.success('已删除');
    await loadRules();
    if (warnings?.length) ElMessageBox.alert(warnings.join('\n'), '有几处请留意', { confirmButtonText: '知道了' }).catch(() => undefined);
  } catch (e) {
    ElMessage.error(messageOf(e));
  }
}
</script>

<template>
  <StandardDialog v-model="visible" :title="dialogTitle" width="1040px" top="6vh" class="dg-dialog" :close-on-click-modal="view !== 'edit' && view !== 'c-edit'">
    <!-- 列表 -->
    <div v-if="view === 'list'" v-loading="loading" class="dg-rules">
      <ElEmpty v-if="loadError" :image-size="88" :description="loadError.title">
        <p class="dg-hint dg-hint--center">{{ loadError.note }}</p>
        <ElButton v-if="loadError.retry" class="dg-add" @click="loadRules">重新加载</ElButton>
        <ElButton v-if="loadError.upgrade" type="primary" class="dg-add" @click="goUpgrade">去升级</ElButton>
      </ElEmpty>
      <template v-else>
        <ElAlert v-for="b in banners" :key="b.key" :type="b.type" show-icon :closable="false" class="dg-block" :title="b.title" />
        <div class="dg-rules__head">
          <p class="dg-hint">
            <template v-if="meta?.enabled">让系统替人做重复的事：「{{ columnName }}」提交或流程走完时，自动生成另一张单据、通知相关的人。也可以由成员在列表里勾选记录、自己点「生成单据」。</template>
            <template v-else>
              规则决定「{{ columnName }}」里的单据能生成哪张表单的单据、字段怎么带过去、什么时候生成：可以由成员在数据列表里勾选记录、点「生成单据」，也可以在这张单据的流转结束时自动生成。
            </template>
          </p>
          <ElDropdown v-if="counterMeta" trigger="click" class="dc-new">
            <ElButton type="primary" :icon="Plus">新建自动化规则<ElIcon class="el-icon--right"><ArrowDown /></ElIcon></ElButton>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem :disabled="!meta || quota?.can_create === false" @click="show('edit', null)">
                  <span class="dc-new__item"><strong>自动做事</strong><small>生成单据、发站内通知</small></span>
                </ElDropdownItem>
                <ElDropdownItem :disabled="counterMeta.is_flow || !counterMeta.can_create" @click="showCounter('c-edit', null)">
                  <span class="dc-new__item"><strong>自动加减</strong><small>{{ counterNote }}</small></span>
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
          <ElButton v-else type="primary" :icon="Plus" :disabled="!meta || quota?.can_create === false" @click="show('edit', null)">新建自动化规则</ElButton>
        </div>
        <ElAlert
          v-if="quota?.can_create === false"
          type="info"
          show-icon
          :closable="false"
          class="dg-block"
          :title="quota.message || '现在不能新建自动化规则'"
        >
          已经有的规则照常执行，也可以编辑、启用和停用。
          <ElButton v-if="canUpgrade" link type="primary" @click="goUpgrade">去升级</ElButton>
        </ElAlert>

        <ul v-if="rules.length && narrow" class="dg-cards">
          <li v-for="rule in rules" :key="rule.id" class="dg-cards__item">
            <div class="dg-cards__head">
              <strong>{{ rule.name }}</strong>
              <span class="dg-cards__tags">
                <span class="dg-tag" :class="`dg-tag--${rule.status}`">{{ STATUS_TEXT[rule.status] }}</span>
                <span v-if="idleNow(rule)" class="dg-tag dg-tag--warn">现在不执行</span>
              </span>
            </div>
            <p v-if="rule.auto_notice" class="dg-warn-text">{{ rule.auto_notice }}</p>
            <p>什么时候：{{ whenText(rule) }}</p>
            <p>做什么：{{ doText(rule) }}</p>
            <div v-for="r in runLinks(rule)" :key="r.view" class="dg-runs">
              <ElButton link type="primary" @click="show(r.view, rule)">{{ r.text }}</ElButton>
              <span v-if="r.failed > 0" class="dg-tag dg-tag--bad dg-tag--count">{{ r.failed }} 条没成功</span>
            </div>
            <div class="dg-cards__ops">
              <ElButton link type="primary" @click="show('edit', rule)">编辑</ElButton>
              <ElButton v-if="meta?.enabled && isSubmitRule(rule)" link type="primary" @click="show('trial', rule)">试运行</ElButton>
              <ElButton link type="primary" :loading="busyRuleId === rule.id" @click="toggle(rule)">{{ rule.status === 'enabled' ? '停用' : '启用' }}</ElButton>
              <ElButton link type="danger" @click="remove(rule)">删除</ElButton>
            </div>
          </li>
        </ul>
        <ElTable v-else-if="rules.length" :data="rules" class="dg-table" row-key="id">
          <ElTableColumn label="规则名称" min-width="190">
            <template #default="{ row }">
              {{ row.name }}
              <p v-if="row.auto_notice" class="dg-warn-text">{{ row.auto_notice }}</p>
            </template>
          </ElTableColumn>
          <ElTableColumn label="什么时候" min-width="170" show-overflow-tooltip>
            <template #default="{ row }">{{ whenText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="做什么" min-width="190" show-overflow-tooltip>
            <template #default="{ row }">{{ doText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="104">
            <template #default="{ row }">
              <span class="dg-tag" :class="`dg-tag--${row.status}`">{{ STATUS_TEXT[row.status as DocgenRule['status']] }}</span>
              <span v-if="idleNow(row)" class="dg-tag dg-tag--warn dg-tag--below">现在不执行</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="执行记录" width="164">
            <template #default="{ row }">
              <div v-for="r in runLinks(row)" :key="r.view" class="dg-runs">
                <ElButton link type="primary" @click="show(r.view, row)">{{ r.view === 'triggers' ? '查看' : r.text }}</ElButton>
                <span v-if="r.failed > 0" class="dg-tag dg-tag--bad dg-tag--count" :title="`有 ${r.failed} 条没有成功，等处理`">{{ r.failed }} 条没成功</span>
              </div>
              <span v-if="!runLinks(row).length" class="dg-muted">—</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="220" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="show('edit', row)">编辑</ElButton>
              <ElButton v-if="meta?.enabled && isSubmitRule(row)" link type="primary" @click="show('trial', row)">试运行</ElButton>
              <ElButton link type="primary" :loading="busyRuleId === row.id" @click="toggle(row)">{{ row.status === 'enabled' ? '停用' : '启用' }}</ElButton>
              <ElButton link type="danger" @click="remove(row)">删除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElEmpty v-else-if="!loading" :image-size="88" description="还没有自动化规则">
          <p class="dg-hint dg-hint--center">
            <template v-if="meta?.enabled">比如：一张单据提交后，自动生成下一张单据并通知负责的人；金额超过多少时，只通知管理员。<template v-if="quota?.can_create !== false">点「新建自动化规则」，一步一步选就行。</template></template>
            <template v-else>比如：一张单据审批通过后自动生成下一张；明细里的每一行各生成一张。</template>
          </p>
        </ElEmpty>
        <DocgenCounterSection
          v-if="counterMeta && !loading"
          :system-id="systemId"
          :column-id="columnId"
          :column-name="columnName"
          :meta="counterMeta"
          @edit="(rule: CounterRule) => showCounter('c-edit', rule)"
          @enable="(rule: CounterRule) => showCounter('c-enable', rule)"
          @ledger="(rule: CounterRule) => showCounter('c-ledger', rule)"
        />
      </template>
    </div>

    <DocgenRuleEditor
      v-else-if="view === 'edit' && meta"
      :key="editorKey"
      ref="editor"
      :system-id="systemId"
      :column-id="columnId"
      :column-name="columnName"
      :rule="current"
      :meta="meta"
      @failed="onEditorFailed"
      @saved="backToList"
      @trial="(rule: DocgenRule) => show('trial', rule)"
      @stale="loadRules"
    />
    <DocgenTrialPanel v-else-if="view === 'trial' && current" :rule="current" :column-name="columnName" />
    <DocgenTriggersPanel v-else-if="view === 'triggers' && current" ref="triggersPanel" :rule="current" :column-name="columnName" :focus-id="current.id === focus?.ruleId ? focus.triggerId : 0" :can-retry-all="meta?.features?.includes('retry_all')" />
    <DocgenWritebacksPanel v-else-if="view === 'writebacks' && current" ref="writebacksPanel" :rule="current" />
    <DocgenFollowsPanel v-else-if="view === 'follows' && current" ref="followsPanel" :rule="current" />

    <DocgenCounterEditor
      v-else-if="view === 'c-edit' && counterMeta"
      :key="`c${editorKey}`"
      ref="counterEditor"
      :system-id="systemId"
      :column-id="columnId"
      :column-name="columnName"
      :rule="counter"
      :meta="counterMeta"
      @saved="backToList"
      @enable="(rule: CounterRule) => showCounter('c-enable', rule)"
    />
    <DocgenCounterEnablePanel v-else-if="view === 'c-enable' && counterMeta && counter" ref="counterEnable" :rule="counter" :meta="counterMeta" :column-name="columnName" @enabled="backToList" />
    <DocgenCounterLedger v-else-if="view === 'c-ledger' && counter" ref="counterLedger" :rule="counter" :column-name="columnName" />

    <template v-if="view === 'c-edit'" #footer>
      <ElButton :icon="ArrowLeft" :disabled="counterEditor?.saving" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <template v-if="counterEditor">
        <ElButton v-if="counterEditor.step > 0" :disabled="counterEditor.saving" @click="counterEditor.prev()">上一步</ElButton>
        <ElButton v-if="counterEditor.step < counterEditor.last" type="primary" @click="counterEditor.next()">下一步</ElButton>
        <template v-else>
          <ElButton :type="counter?.status === 'enabled' ? 'primary' : undefined" :loading="counterEditor.saving" @click="counterEditor.save()">{{ counter?.status === 'enabled' ? '保存' : '只保存' }}</ElButton>
          <ElButton v-if="counter?.status !== 'enabled'" type="primary" :loading="counterEditor.saving" @click="counterEditor.save('enable')">保存，去试算和启用</ElButton>
        </template>
      </template>
    </template>
    <template v-else-if="view === 'c-enable'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton @click="showCounter('c-edit', counter)">回去改规则</ElButton>
      <ElButton type="primary" :loading="counterEnable?.enabling" @click="counterEnable?.enable()">启用这条规则</ElButton>
    </template>
    <template v-else-if="view === 'c-ledger'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton :icon="Refresh" :loading="counterLedger?.loading" @click="counterLedger?.reload()">刷新</ElButton>
    </template>
    <template v-else-if="view === 'edit'" #footer>
      <ElButton :icon="ArrowLeft" :disabled="editor?.saving" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <template v-if="editor?.ready">
        <ElButton v-if="editor.step > 0" :disabled="editor.saving" @click="editor.prev()">上一步</ElButton>
        <ElButton v-if="editor.step < editor.last" :type="editor.editing ? undefined : 'primary'" :disabled="editor.targetLoading" @click="editor.next()">下一步</ElButton>
        <template v-if="editor.editing || editor.step === editor.last">
          <ElButton v-if="editor.canTrial && editor.step === editor.last" :loading="editor.saving" :disabled="editor.targetLoading" @click="editor.save('trial')">保存并试运行</ElButton>
          <ElButton :type="editor.editing?.status === 'enabled' ? 'primary' : undefined" :loading="editor.saving" :disabled="editor.targetLoading" @click="editor.save()">
            {{ editor.editing?.status === 'enabled' ? '保存' : '只保存' }}
          </ElButton>
          <ElButton v-if="editor.editing?.status !== 'enabled' && editor.step === editor.last" type="primary" :loading="editor.saving" :disabled="editor.targetLoading" @click="editor.save('enable')">
            保存并启用
          </ElButton>
        </template>
      </template>
    </template>
    <template v-else-if="view === 'trial' && current" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton @click="show('edit', current)">回去改规则</ElButton>
      <ElButton v-if="current?.status !== 'enabled'" type="primary" :loading="busyRuleId === current?.id" @click="enableAfterTrial">启用这条规则</ElButton>
    </template>
    <template v-else-if="view !== 'list'" #footer>
      <ElButton :icon="ArrowLeft" class="dg-footer-left" @click="backToList">返回列表</ElButton>
      <ElButton v-if="view === 'triggers'" :icon="Refresh" :loading="triggersPanel?.loading" @click="triggersPanel?.reload()">刷新</ElButton>
      <ElButton v-else-if="view === 'writebacks'" :icon="Refresh" :loading="writebacksPanel?.loading" @click="writebacksPanel?.reload()">刷新</ElButton>
      <ElButton v-else :icon="Refresh" :loading="followsPanel?.loading" @click="followsPanel?.reload()">刷新</ElButton>
    </template>
  </StandardDialog>
</template>
