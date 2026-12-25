<script setup lang="ts">
import { handlePartnerError } from '@/components/partner';
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import type {
  IncidentWindow,
  PenaltyRule,
  Relation,
  ScoreDetail,
  ScoreEvent,
  ScoreModel,
  ScoreRow,
  ScoreSettings,
  Suggestion,
  TagDef,
  TagItem,
} from '@/service/api/partner-score';
import {
  BANDS,
  FLAGS,
  RELATION_VERDICT,
  RULE_MODES,
  SUGGESTION_STATUS,
  VISIBILITY,
  approveManualEvent,
  approveModel,
  copyModel,
  createIncidentWindow,
  createManualEvent,
  createTagDef,
  fetchIncidentWindows,
  fetchModels,
  fetchPartnerTags,
  fetchPenaltyRules,
  fetchRelations,
  fetchScoreDetail,
  fetchScores,
  fetchSettings,
  fetchSuggestions,
  fetchTagDefs,
  formatDate,
  formatTime,
  grantPartnerTag,
  handleRelation,
  handleSuggestion,
  recompute,
  revokePartnerTag,
  revokeScoreEvent,
  savePenaltyRule,
  saveSettings,
  updateTagDef,
} from '@/service/api/partner-score';
import ScorePanel from '../../partner-center/score/components/score-panel.vue';
import ModelEditor from './components/model-editor.vue';
import { needsSecondPerson, suggestionOutcome } from '@/components/partner/approve-outcome';
import TagRuleBuilder from './components/tag-rule-builder.vue';

/**
 * 平台管理 → 伙伴评分（契约 §8 platform-manage_partner-score；P4 §2、§3、§4，12 §7 D8 / 契约 Z9）。
 *
 * 「全部可配」：影子期时长、每条处罚规则的执行方式（自动 / 运营确认 / 只提醒）、事件分值与衰减、分档线、各用途开关。
 * 种子默认：影子期 90 天、处罚规则全部「运营确认」。
 * 双人规则（手工加减分 |分值| ≥ 5、模型立即生效）前端只提示，以后端 DUAL_REVIEW_REQUIRED 为准。
 */
defineOptions({ name: 'PlatformManagePartnerScore' });

type Tab = 'scores' | 'models' | 'rules' | 'tags' | 'settings' | 'suggestions' | 'relations' | 'incidents';
const activeTab = ref<Tab>('scores');

function onTab(name: string | number) {
  const loaders: Record<Tab, () => unknown> = {
    scores: loadScores,
    models: loadModels,
    rules: loadRules,
    tags: loadTagDefs,
    settings: loadSettings,
    suggestions: loadSuggestions,
    relations: loadRelations,
    incidents: loadIncidents,
  };
  void loaders[name as Tab]?.();
}

// ================= 伙伴分数 =================
const scoreRows = ref<ScoreRow[]>([]);
const scoreTotal = ref(0);
const scorePage = ref(1);
const scoreQuery = reactive({ band: '', keyword: '' });
const scoreLoading = ref(false);
async function loadScores() {
  scoreLoading.value = true;
  try {
    const r = await fetchScores({ band: scoreQuery.band || undefined, keyword: scoreQuery.keyword.trim() || undefined, page: scorePage.value, per_page: 20 });
    scoreRows.value = r.items;
    scoreTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    scoreLoading.value = false;
  }
}

const detailVisible = ref(false);
const detail = ref<ScoreDetail | null>(null);
const partnerTags = ref<TagItem[]>([]);
async function openDetail(row: ScoreRow) {
  detailVisible.value = true;
  detail.value = null;
  try {
    const [d, t] = await Promise.all([fetchScoreDetail(row.membership_id), fetchPartnerTags(row.subject_id).catch(() => [] as TagItem[])]);
    detail.value = d;
    partnerTags.value = t;
  } catch (e) {
    handlePartnerError(e, '加载详情失败');
  }
}
async function reloadDetail() {
  if (!detail.value) return;
  const sid = detail.value.subject_id;
  detail.value = await fetchScoreDetail(detail.value.membership_id);
  partnerTags.value = await fetchPartnerTags(sid).catch(() => [] as TagItem[]);
}

async function onRecompute(membershipId?: number) {
  try {
    await recompute(membershipId ?? null);
    ElMessage.success(membershipId ? '已重算' : '已触发全量重算');
    if (membershipId) await reloadDetail();
    await loadScores();
  } catch (e) {
    handlePartnerError(e, '重算失败');
  }
}

const adjustDialog = ref(false);
const adjust = reactive({ points: -1, reason: '', full_days: 90, decay_days: 90 });
async function submitAdjust() {
  if (!detail.value) return;
  if (!adjust.points || !adjust.reason.trim()) {
    ElMessage.warning('请填写分值和原因');
    return;
  }
  try {
    const ev = await createManualEvent({
      membership_id: detail.value.membership_id,
      points: adjust.points,
      reason: adjust.reason.trim(),
      full_days: adjust.full_days,
      decay_days: adjust.decay_days,
    });
    ElMessage.success(ev.status === 'PENDING_APPROVAL' ? '|分值| ≥ 5，已提交，等另一位管理员复核后生效' : '已生效');
    adjustDialog.value = false;
    await reloadDetail();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  }
}
const pendingEvents = computed(() => (detail.value?.events ?? []).filter((e) => e.status === 'PENDING_APPROVAL'));
async function onApproveEvent(ev: ScoreEvent) {
  try {
    await approveManualEvent(ev.id);
    ElMessage.success('已复核生效');
    await reloadDetail();
  } catch (e) {
    handlePartnerError(e, '复核失败');
  }
}
async function onRevokeEvent(ev: ScoreEvent) {
  try {
    const { value } = await ElMessageBox.prompt(`撤销「${ev.type_name} ${ev.points}」后当日即时重算并通知伙伴。`, '撤销奖惩事件', {
      inputValidator: (v) => (v && v.trim().length > 1) || '请填写原因',
    });
    await revokeScoreEvent(ev.id, value.trim());
    ElMessage.success('已撤销');
    await reloadDetail();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '撤销失败');
  }
}

// 人工标签
const grantDialog = ref(false);
const grant = reactive({ tag_code: '', expires_at: '' as string, reason: '' });
const manualDefs = computed(() => tagDefs.value.filter((d) => d.kind === 'MANUAL' && d.enabled));
async function openGrant() {
  if (!tagDefs.value.length) await loadTagDefs();
  grant.tag_code = manualDefs.value[0]?.code ?? '';
  grant.expires_at = '';
  grant.reason = '';
  grantDialog.value = true;
}
async function submitGrant() {
  if (!detail.value) return;
  if (!grant.tag_code || !grant.expires_at || !grant.reason.trim()) {
    ElMessage.warning('人工标签必须填写有效期和理由');
    return;
  }
  try {
    await grantPartnerTag(detail.value.subject_id, {
      membership_id: detail.value.membership_id,
      tag_code: grant.tag_code,
      expires_at: grant.expires_at,
      reason: grant.reason.trim(),
    });
    ElMessage.success('已授予');
    grantDialog.value = false;
    await reloadDetail();
  } catch (e) {
    handlePartnerError(e, '授予失败');
  }
}
async function onRevokeTag(t: TagItem) {
  if (!detail.value || !t.id) return;
  try {
    const { value } = await ElMessageBox.prompt(`摘除「${t.name}」`, '摘除标签', { inputValidator: (v) => (v && v.trim().length > 1) || '请填写理由' });
    await revokePartnerTag(detail.value.subject_id, t.id, value.trim());
    ElMessage.success('已摘除');
    await reloadDetail();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '摘除失败');
  }
}
const maxExpire = () => Date.now() + 365 * 86400_000;

// ================= 评分模型 =================
const models = ref<ScoreModel[]>([]);
const modelRole = ref('');
const editing = ref<ScoreModel | null>(null);
const modelLoading = ref(false);
const roleCodes = computed(() => Array.from(new Set(models.value.map((m) => m.role_type_code))));
const MODEL_STATUS: Record<ScoreModel['status'], { label: string; type: 'info' | 'warning' | 'primary' | 'success' }> = {
  DRAFT: { label: '草稿', type: 'info' },
  PENDING_APPROVAL: { label: '待复核', type: 'warning' },
  SCHEDULED: { label: '待生效', type: 'primary' },
  ACTIVE: { label: '生效中', type: 'success' },
  ARCHIVED: { label: '已归档', type: 'info' },
};
async function loadModels() {
  modelLoading.value = true;
  try {
    models.value = await fetchModels(modelRole.value || undefined);
  } catch (e) {
    handlePartnerError(e, '加载模型失败');
  } finally {
    modelLoading.value = false;
  }
}
async function onCopy(m: ScoreModel) {
  try {
    editing.value = await copyModel(m.id);
    ElMessage.success(`已复制为草稿 v${editing.value.version}`);
    await loadModels();
  } catch (e) {
    handlePartnerError(e, '复制失败');
  }
}
async function onApproveModel(m: ScoreModel) {
  try {
    await approveModel(m.id);
    ElMessage.success('已复核，立即生效');
    await loadModels();
  } catch (e) {
    handlePartnerError(e, '复核失败');
  }
}
async function onModelSaved(m: ScoreModel) {
  editing.value = m;
  await loadModels();
}

// ================= 处罚规则 =================
const rules = ref<PenaltyRule[]>([]);
async function loadRules() {
  try {
    rules.value = await fetchPenaltyRules();
  } catch (e) {
    handlePartnerError(e, '加载规则失败');
  }
}
const WAIT_SECOND = '已提交，等另一位同事批准后生效';
/** 会让自动处罚更容易触发的改动要第二个人批准；页面不判断，都写原因，由后端决定 */
async function askReason(title: string): Promise<string | null> {
  try {
    const { value } = await ElMessageBox.prompt('请写修改原因。会让自动处罚生效或更容易触发的改动，要另一位同事批准后才生效。', title, {
      confirmButtonText: '保存',
      cancelButtonText: '取消',
      inputValidator: (v) => {
        const n = [...String(v ?? '').trim()].length;
        return n === 0 ? '先写原因' : n > 200 ? '最多 200 个字' : true;
      },
    });
    return String(value).trim();
  } catch {
    return null;
  }
}
const savingRule = ref('');
async function saveRule(r: PenaltyRule) {
  if (savingRule.value) return;
  const reason = await askReason(`修改处罚规则「${r.name}」`);
  if (!reason) return;
  savingRule.value = r.code;
  try {
    if (needsSecondPerson(await savePenaltyRule(r.code, { ...r, reason }))) {
      ElMessage.warning(WAIT_SECOND);
      await loadRules(); // 规则还没变，换回现在生效的样子
    } else ElMessage.success(`已保存「${r.name}」`);
  } catch (e) {
    handlePartnerError(e, '保存失败');
    await loadRules();
  } finally {
    savingRule.value = '';
  }
}
function triggerText(r: PenaltyRule) {
  const t = r.trigger;
  if (t.kind === 'BAND') return `${t.band} 档连续 ${t.days} 天`;
  if (t.kind === 'BELOW') return `总分 < ${t.below} 连续 ${t.days ?? 0} 天`;
  if (t.kind === 'RECOVER') return `回到 ${t.band ?? 'C'} 档以上连续 ${t.days} 天`;
  return `事件 ${t.event ?? ''}`;
}
function actionText(r: PenaltyRule) {
  if (r.action === 'FORCE_EXIT') return r.expel ? '强制退出并清退' : '强制退出';
  const f = r.flag ? (FLAGS[r.flag] ?? r.flag) : '-';
  return r.action === 'SET_FLAG' ? `打标记：${f}` : `解除标记：${f}`;
}

// ================= 标签 =================
const tagDefs = ref<TagDef[]>([]);
async function loadTagDefs() {
  try {
    tagDefs.value = await fetchTagDefs();
  } catch (e) {
    handlePartnerError(e, '加载标签失败');
  }
}
const tagDialog = ref(false);
const tagIsNew = ref(true);
const tagForm = ref<TagDef>(emptyTag());
function emptyTag(): TagDef {
  return {
    code: '',
    name: '',
    kind: 'RULE',
    roles: null,
    rule: { op: 'AND', conds: [{ field: 'total', cmp: '>=', value: 85 }] },
    visibility: 'PUBLIC',
    priority: 50,
    color: null,
    revoke_after_days: 7,
    max_valid_days: null,
    description: null,
    enabled: true,
  };
}
function openTag(def?: TagDef) {
  tagIsNew.value = !def;
  tagForm.value = def ? JSON.parse(JSON.stringify(def)) : emptyTag();
  if (!tagForm.value.rule) tagForm.value.rule = { op: 'AND', conds: [] };
  tagDialog.value = true;
}
const tagRolesText = computed({
  get: () => (tagForm.value.roles ?? []).join(','),
  set: (v: string) => {
    const arr = v
      .split(',')
      .map((x) => x.trim())
      .filter(Boolean);
    tagForm.value.roles = arr.length ? arr : null;
  },
});
async function submitTag() {
  const f = tagForm.value;
  if (!f.code.trim() || !f.name.trim()) {
    ElMessage.warning('请填写代码和名称');
    return;
  }
  if (f.kind === 'MANUAL' && (!f.max_valid_days || f.max_valid_days > 365)) {
    ElMessage.warning('人工标签必须设最长有效期（≤ 365 天）');
    return;
  }
  const body: TagDef = { ...f, rule: f.kind === 'RULE' ? f.rule : null };
  try {
    if (tagIsNew.value) await createTagDef(body);
    else await updateTagDef(f.code, body);
    ElMessage.success('已保存');
    tagDialog.value = false;
    await loadTagDefs();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}
const KIND_LABEL: Record<TagDef['kind'], string> = { RULE: '规则', MANUAL: '人工', SYSTEM: '系统' };

// ================= 全局设置 =================
const settings = ref<ScoreSettings | null>(null);
const deductOrderText = computed({
  get: () => (settings.value?.penalty_deduct_order ?? []).join(','),
  set: (v: string) => {
    if (settings.value)
      settings.value.penalty_deduct_order = v
        .split(',')
        .map((x) => x.trim().toUpperCase())
        .filter(Boolean);
  },
});
async function loadSettings() {
  try {
    settings.value = await fetchSettings();
  } catch (e) {
    handlePartnerError(e, '加载设置失败');
  }
}
const savingSettings = ref(false);
async function submitSettings() {
  if (!settings.value || savingSettings.value) return;
  const reason = await askReason('修改评分设置');
  if (!reason || !settings.value) return;
  savingSettings.value = true;
  try {
    const r = await saveSettings({ ...settings.value, reason });
    if (needsSecondPerson(r)) {
      ElMessage.warning(WAIT_SECOND);
      await loadSettings();
    } else {
      settings.value = r as ScoreSettings;
      ElMessage.success('已保存');
    }
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    savingSettings.value = false;
  }
}
const USE_LABELS: Record<keyof ScoreSettings['uses'], string> = {
  directory: '名录门槛与排序',
  pool: '公海 / 新客线索上限',
  search: '主动搜索门槛',
  renewal_discount: '续费折扣',
  deposit_link: '保证金联动（D 档 ×1.5）',
  effects: '分档处罚建议',
};
const allBands = ['S', 'A', 'B', 'C', 'D'] as const;

// ================= 状态建议 =================
const suggestions = ref<Suggestion[]>([]);
const sugStatus = ref('OPEN');
const sugTotal = ref(0);
const sugPage = ref(1);
async function loadSuggestions() {
  try {
    const r = await fetchSuggestions({ status: sugStatus.value || undefined, page: sugPage.value, per_page: 20 });
    suggestions.value = r.items;
    sugTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}
async function onSuggestion(s: Suggestion, action: 'confirm' | 'dismiss') {
  try {
    const { value } = await ElMessageBox.prompt(
      action === 'confirm'
        ? `${s.action}。${s.status === 'CONFIRMED' ? '已有一位同事确认过，你确认后马上执行；第一位确认的人不能自己再确认。' : '清退、冻结类建议要两位同事先后确认才执行。'}`
        : '忽略这条建议',
      action === 'confirm' ? '确认执行' : '忽略',
      { inputPlaceholder: '备注（选填）' },
    );
    const o = suggestionOutcome(await handleSuggestion(s.id, action, value ?? ''), action);
    ElMessage({ type: o.type, message: o.text, duration: o.type === 'success' ? 3000 : 6000 });
    await loadSuggestions();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '处理失败');
  }
}

// ================= 关联风控 =================
const relations = ref<Relation[]>([]);
const relVerdict = ref('SUSPECT');
const relTotal = ref(0);
const relPage = ref(1);
async function loadRelations() {
  try {
    const r = await fetchRelations({ verdict: relVerdict.value || undefined, page: relPage.value, per_page: 20 });
    relations.value = r.items;
    relTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}
async function onRelation(r: Relation, action: 'confirm' | 'clear') {
  try {
    const { value } = await ElMessageBox.prompt(
      action === 'confirm' ? '确认关联后，双方之间的合作、评价、委托在所有指标里权重为 0。' : '排除后 180 天内同样的信号不再提醒。',
      action === 'confirm' ? '确认关联' : '排除关联',
      { inputPlaceholder: '备注（选填）' },
    );
    await handleRelation(r.id, action, value ?? '');
    ElMessage.success('已处理');
    await loadRelations();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '处理失败');
  }
}
const SIGNAL_LABEL: Record<string, string> = {
  CREDIT_CODE: '同信用代码',
  LEGAL_PERSON: '同法人',
  MEMBER: '成员重叠',
  BANK_ACCOUNT: '同收付款账户',
  PHONE: '同手机号',
  EMAIL_DOMAIN: '同邮箱域名',
  INVITE: '注册邀请链',
  IP: '同 IP',
  DEVICE: '同设备',
  REG_IP: '同注册 IP',
};

// ================= 故障窗口 =================
const incidents = ref<IncidentWindow[]>([]);
const incidentDialog = ref(false);
const incident = reactive({ range: [] as string[], scope: '', reason: '' });
async function loadIncidents() {
  try {
    incidents.value = await fetchIncidentWindows();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}
async function submitIncident() {
  if (incident.range.length !== 2 || !incident.reason.trim()) {
    ElMessage.warning('请选择时间段并填写原因');
    return;
  }
  try {
    await createIncidentWindow({ start_at: incident.range[0], end_at: incident.range[1], scope: incident.scope || null, reason: incident.reason.trim() });
    ElMessage.success('已登记，窗口内的超时类扣分会自动作废');
    incidentDialog.value = false;
    await loadIncidents();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

onMounted(() => {
  void loadScores();
  void loadTagDefs();
});
</script>

<template>
  <div class="ps-page">
    <ElCard shadow="never">
      <ElTabs v-model="activeTab" @tab-change="onTab">
        <!-- 伙伴分数 -->
        <ElTabPane label="伙伴分数" name="scores">
          <div class="toolbar">
            <ElInput v-model="scoreQuery.keyword" placeholder="伙伴名称 / ID" clearable style="width: 220px" @keyup.enter="loadScores" />
            <ElSelect v-model="scoreQuery.band" clearable placeholder="全部分档" style="width: 130px" @change="loadScores">
              <ElOption v-for="b in allBands" :key="b" :label="BANDS[b].label" :value="b" />
            </ElSelect>
            <ElButton type="primary" @click="loadScores">查询</ElButton>
            <span class="flex-1" />
            <ElButton @click="onRecompute()">全量重算</ElButton>
          </div>
          <ElTable v-loading="scoreLoading" :data="scoreRows" stripe @row-click="openDetail">
            <ElTableColumn label="伙伴" prop="partner_name" min-width="180" />
            <ElTableColumn label="角色" prop="role_code" width="140" />
            <ElTableColumn label="总分" width="100">
              <template #default="{ row }">{{ Number(row.total).toFixed(1) }}</template>
            </ElTableColumn>
            <ElTableColumn label="分档" width="90">
              <template #default="{ row }">
                <ElTag :type="BANDS[row.band as Api.PartnerScore.Band]?.type">{{ row.band }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="保护期" width="90">
              <template #default="{ row }"><ElTag v-if="row.in_protection" type="success" size="small">保护中</ElTag></template>
            </ElTableColumn>
            <ElTableColumn label="标签" min-width="200">
              <template #default="{ row }">
                <ElTag v-for="t in row.tags" :key="t.code" size="small" class="mr-4px">{{ t.name }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="更新时间" width="160">
              <template #default="{ row }">{{ formatTime(row.updated_at) }}</template>
            </ElTableColumn>
            <template #empty><ElEmpty description="暂无伙伴分数" /></template>
          </ElTable>
          <ElPagination
            v-model:current-page="scorePage"
            class="pager"
            layout="total, prev, pager, next"
            :total="scoreTotal"
            :page-size="20"
            @current-change="loadScores"
          />
        </ElTabPane>

        <!-- 评分模型 -->
        <ElTabPane label="评分模型" name="models">
          <div class="toolbar">
            <ElSelect v-model="modelRole" clearable placeholder="全部角色" style="width: 200px" @change="loadModels">
              <ElOption v-for="r in roleCodes" :key="r" :label="r" :value="r" />
            </ElSelect>
            <ElButton @click="loadModels">刷新</ElButton>
          </div>
          <ElTable v-loading="modelLoading" :data="models" size="small">
            <ElTableColumn label="角色" prop="role_type_code" width="160" />
            <ElTableColumn label="版本" width="80">
              <template #default="{ row }">v{{ row.version }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }">
                <ElTag :type="MODEL_STATUS[row.status as ScoreModel['status']]?.type">{{ MODEL_STATUS[row.status as ScoreModel['status']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="生效时间" width="170">
              <template #default="{ row }">{{ formatTime(row.effective_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="发布 / 复核人" width="140">
              <template #default="{ row }">{{ row.published_by ?? '-' }} / {{ row.approved_by ?? '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" min-width="220">
              <template #default="{ row }">
                <ElButton link type="primary" @click="editing = row">{{ row.status === 'DRAFT' ? '编辑' : '查看' }}</ElButton>
                <ElButton v-if="row.status !== 'DRAFT'" link type="primary" @click="onCopy(row)">复制为草稿</ElButton>
                <ElButton v-if="row.status === 'PENDING_APPROVAL'" link type="warning" @click="onApproveModel(row)">复核立即生效</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElCard v-if="editing" shadow="never" class="mt-12px">
            <template #header>
              <div class="card-head">
                <span>{{ editing.role_type_code }} · v{{ editing.version }}（{{ MODEL_STATUS[editing.status]?.label }}）</span>
                <ElButton link @click="editing = null">收起</ElButton>
              </div>
            </template>
            <ModelEditor :model="editing" @saved="onModelSaved" />
          </ElCard>
        </ElTabPane>

        <!-- 处罚规则 -->
        <ElTabPane label="处罚规则" name="rules">
          <ElAlert
            type="info"
            :closable="false"
            show-icon
            class="mb-12px"
            title="自动执行：条件满足即执行；运营确认：进运营待办，确认后执行；只提醒：只通知不执行。影子期内（全局设置）除「影子期也执行」的规则外一律不执行，只记录。"
          />
          <ElTable :data="rules" size="small">
            <ElTableColumn label="规则" min-width="180">
              <template #default="{ row }">
                <div>{{ row.name }}</div>
                <div class="muted">{{ row.description }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="触发" min-width="210">
              <template #default="{ row }">
                <div>{{ triggerText(row) }}</div>
                <div class="inline-edit">
                  <ElInputNumber v-if="row.trigger.days !== undefined" v-model="row.trigger.days" :min="0" size="small" style="width: 90px" />
                  <ElInputNumber v-if="row.trigger.below !== undefined" v-model="row.trigger.below" :min="0" :max="100" size="small" style="width: 90px" />
                </div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="动作" min-width="160">
              <template #default="{ row }">{{ actionText(row) }}</template>
            </ElTableColumn>
            <ElTableColumn label="执行方式" width="140">
              <template #default="{ row }">
                <ElSelect v-model="row.mode" size="small">
                  <ElOption v-for="(v, k) in RULE_MODES" :key="k" :label="v.label" :value="k" />
                </ElSelect>
              </template>
            </ElTableColumn>
            <ElTableColumn label="影子期也执行" width="110">
              <template #default="{ row }"><ElSwitch v-model="row.shadow_exempt" size="small" /></template>
            </ElTableColumn>
            <ElTableColumn label="启用" width="70">
              <template #default="{ row }"><ElSwitch v-model="row.enabled" size="small" /></template>
            </ElTableColumn>
            <ElTableColumn label="" width="80">
              <template #default="{ row }"><ElButton link type="primary" :loading="savingRule === row.code" @click="saveRule(row)">保存</ElButton></template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <!-- 标签 -->
        <ElTabPane label="标签" name="tags">
          <div class="toolbar">
            <ElButton type="primary" @click="openTag()">新增标签</ElButton>
          </div>
          <ElTable :data="tagDefs" size="small">
            <ElTableColumn label="标签" min-width="150">
              <template #default="{ row }">
                <ElTag :color="row.color || undefined" :effect="row.color ? 'dark' : 'light'">{{ row.name }}</ElTag>
                <span class="muted ml-4px">{{ row.code }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="类型" width="80">
              <template #default="{ row }">{{ KIND_LABEL[row.kind as TagDef['kind']] }}</template>
            </ElTableColumn>
            <ElTableColumn label="可见" width="120">
              <template #default="{ row }">{{ VISIBILITY[row.visibility as TagDef['visibility']] }}</template>
            </ElTableColumn>
            <ElTableColumn label="优先级" prop="priority" width="80" />
            <ElTableColumn label="摘除缓冲 / 最长有效" width="150">
              <template #default="{ row }">{{ row.revoke_after_days }} 天 / {{ row.max_valid_days ? `${row.max_valid_days} 天` : '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="说明" prop="description" min-width="200" show-overflow-tooltip />
            <ElTableColumn label="启用" width="70">
              <template #default="{ row }"><ElTag :type="row.enabled ? 'success' : 'info'" size="small">{{ row.enabled ? '是' : '否' }}</ElTag></template>
            </ElTableColumn>
            <ElTableColumn label="" width="80">
              <template #default="{ row }"><ElButton link type="primary" @click="openTag(row)">编辑</ElButton></template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <!-- 全局设置 -->
        <ElTabPane label="全局设置" name="settings">
          <ElForm v-if="settings" label-width="170px" class="settings-form">
            <ElFormItem label="影子期（天）">
              <ElInputNumber v-model="settings.shadow_days" :min="0" :max="3650" />
              <span class="muted ml-8px">
                0 = 不设影子期。起点 {{ formatDate(settings.shadow_started_at) }}，
                <template v-if="settings.shadow_active">当前处于影子期，至 {{ formatDate(settings.shadow_until) }}</template>
                <template v-else>影子期已结束</template>
              </span>
            </ElFormItem>
            <ElFormItem label="各用途开关">
              <div class="uses">
                <span v-for="(label, k) in USE_LABELS" :key="k">
                  <ElSwitch v-model="settings.uses[k]" /> {{ label }}
                </span>
              </div>
            </ElFormItem>
            <ElFormItem label="进名录最低分"><ElInputNumber v-model="settings.directory_min_score" :min="0" :max="100" /></ElFormItem>
            <ElFormItem label="主动搜索最低分"><ElInputNumber v-model="settings.search_min_score" :min="0" :max="100" /></ElFormItem>
            <ElFormItem label="每月公海/线索上限（按档）">
              <span v-for="b in allBands" :key="b" class="band-input">
                {{ b }} <ElInputNumber v-model="settings.pool_band_caps[b]" :min="-1" size="small" style="width: 90px" />
              </span>
              <span class="muted">实际上限 = min(套餐权益, 档位上限)；-1 不限</span>
            </ElFormItem>
            <ElFormItem label="续费折扣（%）">
              S <ElInputNumber v-model="settings.renewal_discount.S" :min="1" :max="100" size="small" class="mx-4px" />
              A <ElInputNumber v-model="settings.renewal_discount.A" :min="1" :max="100" size="small" class="mx-4px" />
            </ElFormItem>
            <ElFormItem label="违约账单申诉期（天）"><ElInputNumber v-model="settings.penalty_appeal_days" :min="0" :max="60" /></ElFormItem>
            <ElFormItem label="违约扣款顺序">
              <ElSelect v-model="deductOrderText" style="width: 260px">
                <ElOption label="企业余额 → 保证金" value="CASH,DEPOSIT" />
                <ElOption label="保证金 → 企业余额" value="DEPOSIT,CASH" />
              </ElSelect>
            </ElFormItem>
            <ElFormItem label="投诉时效（工作日）">
              受理 <ElInputNumber v-model="settings.complaint_sla.accept_wd" :min="1" size="small" class="mx-4px" />
              申辩 <ElInputNumber v-model="settings.complaint_sla.defense_wd" :min="1" size="small" class="mx-4px" />
              裁定 <ElInputNumber v-model="settings.complaint_sla.ruling_wd" :min="1" size="small" class="mx-4px" />
              复核 <ElInputNumber v-model="settings.complaint_sla.review_wd" :min="1" size="small" class="mx-4px" />
            </ElFormItem>
            <ElFormItem label="处罚申诉期（自然日）"><ElInputNumber v-model="settings.complaint_sla.appeal_days" :min="1" /></ElFormItem>
            <ElFormItem label="评价有效期（天）"><ElInputNumber v-model="settings.review_window_days" :min="1" :max="365" /></ElFormItem>
            <ElFormItem>
              <ElButton type="primary" :loading="savingSettings" @click="submitSettings">保存设置</ElButton>
            </ElFormItem>
          </ElForm>
        </ElTabPane>

        <!-- 状态建议 -->
        <ElTabPane label="状态建议" name="suggestions">
          <div class="toolbar">
            <ElSelect v-model="sugStatus" clearable placeholder="全部" style="width: 180px" @change="loadSuggestions">
              <ElOption v-for="(v, k) in SUGGESTION_STATUS" :key="k" :label="v.label" :value="k" />
            </ElSelect>
          </div>
          <ElTable :data="suggestions" size="small">
            <ElTableColumn label="伙伴" prop="partner_name" min-width="160" />
            <ElTableColumn label="规则" prop="rule_code" width="160" />
            <ElTableColumn label="动作" prop="action" min-width="160" />
            <ElTableColumn label="触发" prop="trigger" min-width="200" show-overflow-tooltip />
            <ElTableColumn label="方式" width="100">
              <template #default="{ row }">{{ RULE_MODES[row.mode as Api.PartnerScore.RuleMode]?.label ?? row.mode }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="140">
              <template #default="{ row }">
                <ElTag :type="SUGGESTION_STATUS[row.status as Suggestion['status']]?.type">{{ SUGGESTION_STATUS[row.status as Suggestion['status']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="时间" width="150">
              <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="130" fixed="right">
              <template #default="{ row }">
                <!-- 清退、冻结：第一个人确认后是 CONFIRMED，另一位同事再确认一次才执行 -->
                <template v-if="row.status === 'OPEN' || row.status === 'CONFIRMED'">
                  <ElButton link type="primary" @click="onSuggestion(row, 'confirm')">{{ row.status === 'CONFIRMED' ? '再次确认' : '确认' }}</ElButton>
                  <ElButton link @click="onSuggestion(row, 'dismiss')">忽略</ElButton>
                </template>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElPagination v-model:current-page="sugPage" class="pager" layout="total, prev, pager, next" :total="sugTotal" :page-size="20" @current-change="loadSuggestions" />
        </ElTabPane>

        <!-- 关联风控 -->
        <ElTabPane label="关联风控" name="relations">
          <div class="toolbar">
            <ElSelect v-model="relVerdict" clearable placeholder="全部" style="width: 180px" @change="loadRelations">
              <ElOption v-for="(v, k) in RELATION_VERDICT" :key="k" :label="v.label" :value="k" />
            </ElSelect>
          </div>
          <ElTable :data="relations" size="small">
            <ElTableColumn label="企业 A / B" width="160">
              <template #default="{ row }">{{ row.company_a }} / {{ row.company_b }}</template>
            </ElTableColumn>
            <ElTableColumn label="信号" min-width="260">
              <template #default="{ row }">
                <ElTag
                  v-for="(s, i) in row.signals"
                  :key="i"
                  size="small"
                  class="mr-4px"
                  :type="s.strength === 'STRONG' ? 'danger' : s.strength === 'MEDIUM' ? 'warning' : 'info'"
                >
                  {{ SIGNAL_LABEL[s.kind] ?? s.kind }}{{ s.days ? ` ×${s.days}天` : '' }}
                </ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="累计分" prop="strength_score" width="80" />
            <ElTableColumn label="结论" width="150">
              <template #default="{ row }">
                <ElTag :type="RELATION_VERDICT[row.verdict as Relation['verdict']]?.type">{{ RELATION_VERDICT[row.verdict as Relation['verdict']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="最近出现" width="120">
              <template #default="{ row }">{{ formatDate(row.last_seen) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="130" fixed="right">
              <template #default="{ row }">
                <ElButton v-if="row.verdict !== 'CONFIRMED'" link type="danger" @click="onRelation(row, 'confirm')">确认</ElButton>
                <ElButton v-if="row.verdict !== 'CLEARED'" link type="primary" @click="onRelation(row, 'clear')">排除</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElPagination v-model:current-page="relPage" class="pager" layout="total, prev, pager, next" :total="relTotal" :page-size="20" @current-change="loadRelations" />
        </ElTabPane>

        <!-- 故障窗口 -->
        <ElTabPane label="故障窗口" name="incidents">
          <div class="toolbar">
            <ElButton type="primary" @click="incidentDialog = true">登记故障窗口</ElButton>
            <span class="muted">平台故障期间产生的「答复超时、交付逾期」等扣分会自动作废</span>
          </div>
          <ElTable :data="incidents" size="small">
            <ElTableColumn label="开始" width="170">
              <template #default="{ row }">{{ formatTime(row.start_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="结束" width="170">
              <template #default="{ row }">{{ formatTime(row.end_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="范围" prop="scope" width="140" />
            <ElTableColumn label="原因" prop="reason" min-width="200" />
            <ElTableColumn label="登记人" prop="created_by" width="100" />
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <!-- 分数详情 -->
    <ElDrawer v-model="detailVisible" :title="detail ? `${detail.partner_name ?? ''} · ${detail.role_code}` : '伙伴分数'" size="80%">
      <template v-if="detail">
        <div class="toolbar">
          <ElButton @click="onRecompute(detail.membership_id)">重算该伙伴</ElButton>
          <ElButton type="primary" @click="adjustDialog = true">手工加减分</ElButton>
          <ElButton @click="openGrant">授予人工标签</ElButton>
        </div>
        <ElAlert v-if="pendingEvents.length" type="warning" :closable="false" show-icon class="mb-12px">
          <template #title>
            有 {{ pendingEvents.length }} 条手工加减分待复核（发起人不能自己复核）：
            <span v-for="ev in pendingEvents" :key="ev.id" class="mr-8px">
              {{ ev.points > 0 ? '+' : '' }}{{ ev.points }}（{{ ev.reason }}）
              <ElButton link type="primary" size="small" @click="onApproveEvent(ev)">复核通过</ElButton>
            </span>
          </template>
        </ElAlert>
        <ElCard shadow="never" header="全部标签（含内部）" class="mb-12px">
          <ElTag
            v-for="t in partnerTags"
            :key="t.id ?? t.code"
            :closable="t.kind === 'MANUAL' && t.status === 'ACTIVE'"
            class="mr-8px"
            :type="t.status === 'ACTIVE' ? 'primary' : 'info'"
            @close="onRevokeTag(t)"
          >
            {{ t.name }}{{ t.expires_at ? `（至 ${formatDate(t.expires_at)}）` : '' }}{{ t.status !== 'ACTIVE' ? ` · ${t.status}` : '' }}
          </ElTag>
          <span v-if="!partnerTags.length" class="muted">无</span>
        </ElCard>
        <ScorePanel :score="detail" :events="detail.events" readonly @revoke="onRevokeEvent" />
        <ElCard v-if="detail.penalties?.length" shadow="never" header="处罚单" class="mt-12px">
          <ElTable :data="detail.penalties" size="small">
            <ElTableColumn label="处罚单号" prop="penalty_no" width="180" />
            <ElTableColumn label="来源" width="200">
              <template #default="{ row }">{{ row.source }} {{ row.source_ref ?? '' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态处罚" prop="status_action" width="140" />
            <ElTableColumn label="状态" prop="status" width="140" />
            <ElTableColumn label="申诉截止" width="160">
              <template #default="{ row }">{{ formatTime(row.appeal_due_at) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElCard>
      </template>
    </ElDrawer>

    <ElDialog v-model="adjustDialog" title="手工加减分" width="480px">
      <ElAlert type="warning" :closable="false" show-icon title="|分值| ≥ 5 需要另一位平台管理员复核后才生效。" class="mb-12px" />
      <ElForm label-width="90px">
        <ElFormItem label="分值"><ElInputNumber v-model="adjust.points" :step="0.5" :min="-100" :max="100" /></ElFormItem>
        <ElFormItem label="全额期（天）"><ElInputNumber v-model="adjust.full_days" :min="0" /></ElFormItem>
        <ElFormItem label="衰减期（天）"><ElInputNumber v-model="adjust.decay_days" :min="0" /></ElFormItem>
        <ElFormItem label="原因" required><ElInput v-model="adjust.reason" type="textarea" :rows="3" maxlength="500" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="adjustDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitAdjust">提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="grantDialog" title="授予人工标签" width="480px">
      <ElForm label-width="80px">
        <ElFormItem label="标签" required>
          <ElSelect v-model="grant.tag_code" style="width: 100%">
            <ElOption v-for="d in manualDefs" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="有效期至" required>
          <ElDatePicker
            v-model="grant.expires_at"
            type="date"
            value-format="YYYY-MM-DD"
            :disabled-date="(d: Date) => d.getTime() < Date.now() || d.getTime() > maxExpire()"
          />
          <span class="muted ml-8px">最长 12 个月</span>
        </ElFormItem>
        <ElFormItem label="理由" required><ElInput v-model="grant.reason" type="textarea" :rows="3" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="grantDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitGrant">授予</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="tagDialog" :title="tagIsNew ? '新增标签' : `编辑标签 ${tagForm.code}`" width="760px">
      <ElForm label-width="110px">
        <ElFormItem label="代码" required><ElInput v-model="tagForm.code" :disabled="!tagIsNew" placeholder="大写字母与下划线，如 QUALITY" /></ElFormItem>
        <ElFormItem label="名称" required><ElInput v-model="tagForm.name" /></ElFormItem>
        <ElFormItem label="类型">
          <ElSelect v-model="tagForm.kind" :disabled="!tagIsNew">
            <ElOption v-for="(v, k) in KIND_LABEL" :key="k" :label="v" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="可见范围">
          <ElSelect v-model="tagForm.visibility">
            <ElOption v-for="(v, k) in VISIBILITY" :key="k" :label="v" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="适用角色"><ElInput v-model="tagRolesText" placeholder="角色代码，逗号分隔；留空 = 全部" /></ElFormItem>
        <ElFormItem label="优先级"><ElInputNumber v-model="tagForm.priority" :min="0" :max="999" /></ElFormItem>
        <ElFormItem label="颜色"><ElInput v-model="tagForm.color" placeholder="#f59e0b（选填）" style="width: 160px" /></ElFormItem>
        <ElFormItem v-if="tagForm.kind === 'RULE'" label="规则">
          <TagRuleBuilder v-if="tagForm.rule" v-model="tagForm.rule" />
        </ElFormItem>
        <ElFormItem v-if="tagForm.kind === 'RULE'" label="摘除缓冲（天）">
          <ElInputNumber v-model="tagForm.revoke_after_days" :min="0" :max="365" />
          <span class="muted ml-8px">连续这么多天不满足才摘，避免在阈值附近来回闪</span>
        </ElFormItem>
        <ElFormItem v-if="tagForm.kind === 'MANUAL'" label="最长有效（天）" required>
          <ElInputNumber v-model="tagForm.max_valid_days" :min="1" :max="365" />
        </ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="tagForm.description" type="textarea" :rows="2" /></ElFormItem>
        <ElFormItem label="启用"><ElSwitch v-model="tagForm.enabled" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="tagDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitTag">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="incidentDialog" title="登记平台故障窗口" width="520px">
      <ElForm label-width="70px">
        <ElFormItem label="时间段" required>
          <ElDatePicker v-model="incident.range" type="datetimerange" value-format="YYYY-MM-DDTHH:mm:ssZ" start-placeholder="开始" end-placeholder="结束" />
        </ElFormItem>
        <ElFormItem label="范围"><ElInput v-model="incident.scope" placeholder="如 coop / delegation，留空 = 全部" /></ElFormItem>
        <ElFormItem label="原因" required><ElInput v-model="incident.reason" type="textarea" :rows="3" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="incidentDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitIncident">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}
.flex-1 {
  flex: 1;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.inline-edit {
  display: flex;
  gap: 4px;
  margin-top: 4px;
}
.uses {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
}
.band-input {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-right: 10px;
}
.settings-form {
  max-width: 980px;
}
</style>
