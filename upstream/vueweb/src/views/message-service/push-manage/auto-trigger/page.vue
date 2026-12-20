<script setup lang="ts">
import { computed, inject, onActivated, onMounted, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { RefreshRight, Search } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  type AutoTriggerRuleModel,
  addMessageChangeRecord,
  fetchAutoMessageTaskList,
  fetchMessageChangeRecordList,
  hasStaleAutoRemoteContent,
  mergeAutoRulesFromRemote,
  saveAutoMessageRule,
  toggleAutoMessageRule,
} from '../../api/auto-message';
import TipCircle from '../../shared/tip-circle.vue';
import SendRecordDialog from './send-record-dialog.vue';

defineOptions({ name: 'MessagePushAutoTrigger' });

type ConfigRecordType = 'field-change' | 'enable' | 'disable';
type ConfigRecordStatus = 'effective' | 'pending' | 'invalid';

interface ConfigChangeRecord {
  id: string;
  ruleId: string;
  /** 实际所属任务版本 ID（跨版本合并后可能与当前 remoteId 不同） */
  taskVersionId: string;
  type: ConfigRecordType;
  changeContent: {
    before: string;
    after: string;
  };
  operator: string;
  operateTime: string;
  status: ConfigRecordStatus;
}

const CONFIG_TIME_OPTIONS = [
  { label: '全部时间', value: '' },
  { label: '今天', value: 'today' },
  { label: '近 7 天', value: '7d' },
] as const;

const CONFIG_STATUS_OPTIONS = [
  { label: '全部状态', value: '' },
  { label: '已生效', value: 'effective' },
  { label: '待生效', value: 'pending' },
  { label: '已失效', value: 'invalid' },
] as const;

const CONFIG_STATUS_LABELS: Record<ConfigRecordStatus, string> = {
  effective: '已生效',
  pending: '待生效',
  invalid: '已失效',
};

const CONFIG_STATUS_TAG_CLASS: Record<ConfigRecordStatus, string> = {
  effective: 'message-push-tag--success',
  pending: 'message-push-tag--important',
  invalid: 'message-push-tag--fail',
};

const CONFIG_STATUS_SORT_ORDER: Record<ConfigRecordStatus, number> = {
  effective: 1,
  pending: 2,
  invalid: 3,
};

const ruleList = ref<AutoTriggerRuleModel[]>(mergeAutoRulesFromRemote([]));
/** 上次加载/保存后的配置快照，用于脏检测 */
const savedConfigFingerprint = ref('');
const loading = ref(false);
const saving = ref(false);
/** 保存后正在同步启用排期（按钮文案区分「保存中」与「排期中」） */
const syncingSchedule = ref(false);
const togglingId = ref<string | null>(null);
const activeRuleId = ref<string | null>('package_expiry');
const configRecordVisible = ref(false);
const configRecordFullscreen = ref(false);
const configRecordRule = ref<AutoTriggerRuleModel | null>(null);
const sendRecordVisible = ref(false);
const sendRecordRule = ref<AutoTriggerRuleModel | null>(null);
const configRecordKeyword = ref('');
const configRecordTimeFilter = ref('');
const configRecordStatusFilter = ref('');
const configRecordLoading = ref(false);
const remoteConfigRecords = ref<ConfigChangeRecord[]>([]);
let configRecordRequestToken = 0;
const configRecordPage = ref(1);
const configRecordPageSize = ref(10);
const configRecordSort = ref<{ prop: string; order: 'ascending' | 'descending' | null }>({
  prop: '',
  order: null,
});
const editFromRecordMeta = ref<{ ruleTitle: string } | null>(null);

const messagePushNavigation = inject<{
  manualTabToken: { value: number };
  consumeAutoEdit: () => { ruleId: string; sourceRecordId: string } | null;
}>('messagePushNavigation');

if (!messagePushNavigation) {
  throw new Error('MessagePushAutoTrigger must be used within MessageServicePushManage');
}

const { consumeAutoEdit, manualTabToken } = messagePushNavigation;
let syncedManualTabToken = manualTabToken.value;

const authStore = useAuthStore();
const currentOperatorName = computed(() => authStore.userInfo.userName?.trim() || '平台管理员');
const currentOperatorId = computed(() => String(authStore.userInfo.userId || '').trim() || '0');

const activeRule = computed(
  () => ruleList.value.find((rule) => rule.id === activeRuleId.value) ?? ruleList.value[0] ?? null,
);

const activeRuleUserPreview = computed(() => {
  if (!activeRule.value) return '';
  return activeRule.value.templateContent;
});

/** 配置字段 / 模板正文相对上次保存是否有未落库改动（启停单独走接口，不计入） */
function buildConfigFingerprint(rules: AutoTriggerRuleModel[]): string {
  return JSON.stringify(
    rules.map((rule) => ({
      id: rule.id,
      templateContent: rule.templateContent,
      fields: rule.fields.map((field) => ({ key: field.key, value: field.value })),
    })),
  );
}

function markConfigClean(rules = ruleList.value) {
  savedConfigFingerprint.value = buildConfigFingerprint(rules);
}

const configDirty = computed(() => {
  if (!savedConfigFingerprint.value) return false;
  return buildConfigFingerprint(ruleList.value) !== savedConfigFingerprint.value;
});

function scrollToSaveButton() {
  const el = document.querySelector('.message-push-auto-trigger__footer');
  if (el instanceof HTMLElement) {
    el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
}

function mapRemoteChangeStatus(raw: string): ConfigRecordStatus {
  const s = (raw || '').trim();
  if (s.includes('待')) return 'pending';
  if (s.includes('失效')) return 'invalid';
  return 'effective';
}

function mapRemoteChangeType(content: string): ConfigRecordType {
  if (content.includes('启用')) return 'enable';
  if (content.includes('停用')) return 'disable';
  return 'field-change';
}

const configRecordList = computed(() => {
  if (!configRecordRule.value) return [];

  const keyword = configRecordKeyword.value.trim().toLowerCase();
  const now = Date.now();
  const source = remoteConfigRecords.value;

  const filtered = source.filter((record) => {
    const contentText = `${record.changeContent.before}${record.changeContent.after}`.toLowerCase();
    const matchKeyword =
      !keyword || contentText.includes(keyword) || record.operator.toLowerCase().includes(keyword);
    const matchStatus =
      !configRecordStatusFilter.value || record.status === configRecordStatusFilter.value;
    const matchTime = matchConfigRecordTime(record.operateTime, configRecordTimeFilter.value, now);

    return matchKeyword && matchStatus && matchTime;
  });
  const { prop, order } = configRecordSort.value;
  // 默认按操作时间倒序，跨版本合并后最新变更在前
  if (!order) {
    return [...filtered].sort((a, b) => b.operateTime.localeCompare(a.operateTime, 'zh-CN'));
  }
  const direction = order === 'ascending' ? 1 : -1;
  return filtered.sort((a, b) => {
    if (prop === 'status') {
      return direction * (CONFIG_STATUS_SORT_ORDER[a.status] - CONFIG_STATUS_SORT_ORDER[b.status]);
    }
    const left = prop === 'operator' ? a.operator : a.operateTime;
    const right = prop === 'operator' ? b.operator : b.operateTime;
    return direction * left.localeCompare(right, 'zh-CN');
  });
});

const configRecordHasMultipleVersions = computed(() => {
  const ids = new Set(remoteConfigRecords.value.map((item) => item.taskVersionId).filter(Boolean));
  return ids.size > 1;
});

const pagedConfigRecordList = computed(() => {
  const start = (configRecordPage.value - 1) * configRecordPageSize.value;
  return configRecordList.value.slice(start, start + configRecordPageSize.value);
});

watch(
  [configRecordKeyword, configRecordTimeFilter, configRecordStatusFilter, configRecordPageSize],
  () => {
    configRecordPage.value = 1;
  },
);

const configRecordTableMaxHeight = computed(() =>
  configRecordFullscreen.value ? 'calc(100vh - 200px)' : 560,
);

function matchConfigRecordTime(operateTime: string, filter: string, now: number) {
  if (!filter) return true;

  const operateAt = new Date(operateTime.replace(/-/g, '/')).getTime();
  if (Number.isNaN(operateAt)) return true;

  if (filter === 'today') {
    const todayStart = new Date(now);
    todayStart.setHours(0, 0, 0, 0);
    return operateAt >= todayStart.getTime();
  }

  const dayMs = 24 * 60 * 60 * 1000;
  const rangeMap: Record<string, number> = {
    '7d': 7 * dayMs,
  };

  return now - operateAt <= (rangeMap[filter] ?? Number.POSITIVE_INFINITY);
}

async function appendRemoteConfigRecord(options: {
  rule: AutoTriggerRuleModel;
  content: string;
  status?: string;
}) {
  const { rule, content, status = '已生效' } = options;
  if (!rule.remoteId) return;
  await addMessageChangeRecord({
    id: rule.remoteId,
    admins: currentOperatorName.value,
    adminid: currentOperatorId.value,
    content,
    status,
  });
}

function getConfigStatusLabel(status: ConfigRecordStatus) {
  return CONFIG_STATUS_LABELS[status];
}

function getConfigStatusTagClass(status: ConfigRecordStatus) {
  return CONFIG_STATUS_TAG_CLASS[status];
}

function handleConfigRecordSort(params: {
  prop: string | null;
  order: 'ascending' | 'descending' | null;
}) {
  configRecordSort.value = { prop: params.prop || '', order: params.order };
  configRecordPage.value = 1;
}

function handleTabActivate() {
  const payload = consumeAutoEdit();
  if (payload) {
    const rule = ruleList.value.find((item) => item.id === payload.ruleId);
    if (!rule) {
      ElMessage.warning('未找到对应的自动触发规则');
      return;
    }
    activeRuleId.value = rule.id;
    editFromRecordMeta.value = { ruleTitle: rule.title };
    syncedManualTabToken = manualTabToken.value;
    return;
  }

  if (manualTabToken.value !== syncedManualTabToken) {
    editFromRecordMeta.value = null;
    syncedManualTabToken = manualTabToken.value;
  }
}

async function fetchRules() {
  loading.value = true;
  try {
    const { data, error } = await fetchAutoMessageTaskList();
    if (error) {
      ElMessage.error(error.message || '加载自动消息失败');
      ruleList.value = mergeAutoRulesFromRemote([]);
      markConfigClean();
    } else {
      ruleList.value = mergeAutoRulesFromRemote(Array.isArray(data) ? data : []);
      // 远端仍是旧 {{变量}} / 24h 文案时：页面已洗成新文案，标脏逼一次「保存配置」，否则 cron 继续发旧正文
      if (hasStaleAutoRemoteContent(ruleList.value)) {
        savedConfigFingerprint.value = `${buildConfigFingerprint(ruleList.value)}::remote-stale`;
      } else {
        markConfigClean();
      }
    }
    if (!activeRuleId.value && ruleList.value.length) {
      activeRuleId.value = ruleList.value[0].id;
    } else if (
      activeRuleId.value &&
      !ruleList.value.some((item) => item.id === activeRuleId.value)
    ) {
      activeRuleId.value = ruleList.value[0]?.id ?? null;
    }
  } finally {
    loading.value = false;
  }
}

function selectRule(rule: AutoTriggerRuleModel) {
  activeRuleId.value = rule.id;
}

function openSendRecord(rule: AutoTriggerRuleModel) {
  if (!rule.remoteId) return;
  // 快照打开时的规则；保存换号后服务端会按 autotypes 合并历次批次，弹窗仍固定本次打开的规则对象。
  sendRecordRule.value = { ...rule };
  sendRecordVisible.value = true;
}

async function toggleEnabled(rule: AutoTriggerRuleModel) {
  if (configDirty.value) {
    try {
      await ElMessageBox.confirm(
        '当前有未保存的配置修改。启停不会自动保存字段/模板改动，建议先点「保存配置」。仍要继续启停吗？',
        '有未保存修改',
        {
          type: 'warning',
          confirmButtonText: '仍要启停',
          cancelButtonText: '去保存',
          distinguishCancelAndClose: true,
        },
      );
    } catch (action) {
      if (action === 'cancel') scrollToSaveButton();
      return;
    }
  }

  const willEnable = !rule.enabled;

  try {
    if (willEnable) {
      await ElMessageBox.confirm(`确认启用「${rule.title}」吗？`, '启用规则', {
        type: 'info',
        confirmButtonText: '启用',
        cancelButtonText: '取消',
      });
    } else {
      await ElMessageBox.confirm(`确认停用「${rule.title}」吗？`, '停用规则', {
        type: 'warning',
        confirmButtonText: '停用',
        cancelButtonText: '取消',
      });
    }
  } catch {
    return;
  }

  togglingId.value = rule.id;
  try {
    const { remoteId, error } = await toggleAutoMessageRule(rule, willEnable);
    if (error) {
      ElMessage.error(error.message || (willEnable ? '启用失败' : '停用失败'));
      return;
    }
    rule.remoteId = remoteId;
    rule.enabled = willEnable;
    ElMessage.success(willEnable ? '规则已启用' : '规则已停用');
    appendRemoteConfigRecord({
      rule,
      content: willEnable ? `启用「${rule.title}」` : `停用「${rule.title}」`,
    }).catch(() => undefined);
  } finally {
    togglingId.value = null;
  }
}

async function openConfigRecord(rule: AutoTriggerRuleModel) {
  const remoteId = rule.remoteId;
  configRecordRequestToken += 1;
  const token = configRecordRequestToken;
  if (configRecordRule.value?.remoteId !== rule.remoteId) {
    configRecordSort.value = { prop: '', order: null };
  }
  configRecordRule.value = { ...rule };
  configRecordKeyword.value = '';
  configRecordTimeFilter.value = '';
  configRecordStatusFilter.value = '';
  configRecordPage.value = 1;
  configRecordVisible.value = true;
  remoteConfigRecords.value = [];

  if (!remoteId) return;

  configRecordLoading.value = true;
  try {
    const { data, error } = await fetchMessageChangeRecordList(remoteId);
    if (token !== configRecordRequestToken || !configRecordVisible.value) return;
    if (error) {
      ElMessage.error(error.message || '加载配置记录失败');
      return;
    }
    remoteConfigRecords.value = (data || []).map((item) => {
      const content = String(item.content || '');
      return {
        id: String(item.recordid || `${item.timer}-${content}`),
        ruleId: rule.id,
        taskVersionId: String(item.taskmessage_id || '').trim(),
        type: mapRemoteChangeType(content),
        changeContent: {
          before: content.includes('修改前') ? content.split(/修改后[：:]/)[0] || content : content,
          after: content.includes('修改后')
            ? `修改后：${content.split(/修改后[：:]/)[1] || ''}`.trim()
            : content,
        },
        operator: item.admins || '—',
        operateTime: item.timer || '',
        status: mapRemoteChangeStatus(item.status),
      };
    });
  } finally {
    if (token === configRecordRequestToken) configRecordLoading.value = false;
  }
}

watch(configRecordVisible, (visible) => {
  if (!visible) configRecordRequestToken += 1;
});

function resetConfigRecordFilters() {
  configRecordKeyword.value = '';
  configRecordTimeFilter.value = '';
  configRecordStatusFilter.value = '';
}

async function handleSaveConfig() {
  if (!activeRule.value || saving.value) return;

  saving.value = true;
  syncingSchedule.value = false;
  try {
    const { remoteId, error, postSave, needsEnableSync } = await saveAutoMessageRule(
      activeRule.value,
    );
    if (error) {
      ElMessage.error(error.message || '保存失败');
      return;
    }
    activeRule.value.remoteId = remoteId;
    activeRule.value.remoteContentStale = false;
    // 清脏可先做；成功提示等启用排期/删旧/列表刷新都结束后再出，避免误以为已生效
    markConfigClean();

    const ruleSnapshot = { ...activeRule.value, remoteId };
    syncingSchedule.value = Boolean(needsEnableSync);

    let postErr: Error | null = null;
    if (postSave) {
      postErr = await postSave();
    }
    appendRemoteConfigRecord({
      rule: ruleSnapshot,
      content: `更新「${ruleSnapshot.title}」配置`,
    }).catch(() => undefined);

    try {
      await fetchRules();
      if (ruleSnapshot.id) activeRuleId.value = ruleSnapshot.id;
      const current = ruleList.value.find((item) => item.id === ruleSnapshot.id);
      if (current) {
        current.remoteContentStale = false;
        // 排期失败时仍以远端回读为准；成功时正文用本次保存快照，避免短暂旧占位再标脏
        if (!postErr) current.templateContent = ruleSnapshot.templateContent;
        current.remoteId = ruleSnapshot.remoteId ?? current.remoteId;
      }
      markConfigClean();
    } catch {
      markConfigClean();
    }
    if (postErr) ElMessage.warning(postErr.message);
    else ElMessage.success(needsEnableSync ? '配置已保存，启用排期已同步' : '配置已保存');
  } finally {
    syncingSchedule.value = false;
    saving.value = false;
  }
}

onMounted(async () => {
  await fetchRules();
  handleTabActivate();
});

onActivated(handleTabActivate);
</script>

<template>
  <section class="message-push-auto-trigger">
    <div class="message-push-auto-trigger__body">
      <div class="message-push-auto-trigger__main">
        <div
          v-if="editFromRecordMeta"
          class="message-push-nav-hint message-push-nav-hint--auto-trigger"
        >
          <span class="message-push-nav-hint__label">来自推送记录</span>
          <span class="message-push-nav-hint__dot">·</span>
          <span class="message-push-nav-hint__text">
            正在编辑「{{ editFromRecordMeta.ruleTitle }}」
          </span>
        </div>
        <div
          v-if="configDirty"
          class="message-push-nav-hint message-push-nav-hint--unsaved"
          role="status"
        >
          <span class="message-push-nav-hint__label">未保存</span>
          <span class="message-push-nav-hint__dot">·</span>
          <span class="message-push-nav-hint__text">
            配置已修改或远端仍是旧文案（含变量/24小时提示），请点「保存配置」后到点才会发新正文
          </span>
          <button type="button" class="message-push-nav-hint__action" @click="scrollToSaveButton">
            去保存
          </button>
        </div>
        <div v-loading="loading" class="message-push-rule-list">
          <article
            v-for="rule in ruleList"
            :key="rule.id"
            class="message-push-rule-card"
            :class="{ 'message-push-rule-card--active': activeRule?.id === rule.id }"
            @click="selectRule(rule)"
          >
            <div class="message-push-rule-card__header">
              <div class="message-push-rule-card__field">
                <div class="message-push-rule-card__title-wrap">
                  <h4 class="message-push-rule-card__title">{{ rule.title }}</h4>
                  <span
                    class="message-push-rule-card__status-badge"
                    :class="
                      rule.enabled
                        ? 'message-push-rule-card__status-badge--enabled'
                        : 'message-push-rule-card__status-badge--disabled'
                    "
                  >
                    {{ rule.enabled ? '已启用' : '已停用' }}
                  </span>
                </div>
                <p class="message-push-rule-card__label">{{ rule.description }}</p>
              </div>
              <div class="message-push-rule-card__status">
                <ElButton
                  link
                  type="primary"
                  :disabled="!rule.remoteId"
                  @click.stop="openSendRecord(rule)"
                >
                  发送记录
                </ElButton>
                <ElButton link type="primary" @click.stop="openConfigRecord(rule)">
                  配置记录
                </ElButton>
                <ElButton
                  size="small"
                  class="message-push-rule-card__toggle"
                  :class="
                    rule.enabled
                      ? 'message-push-rule-card__toggle--disable'
                      : 'message-push-rule-card__toggle--enable'
                  "
                  :loading="togglingId === rule.id"
                  @click.stop="toggleEnabled(rule)"
                >
                  {{ rule.enabled ? '停用' : '启用' }}
                </ElButton>
              </div>
            </div>

            <div class="message-push-rule-card__body">
              <div
                v-for="field in rule.fields"
                :key="field.key"
                class="message-push-rule-card__field"
              >
                <p class="message-push-rule-card__label">{{ field.label }}</p>
                <ElTimePicker
                  v-if="field.controlType === 'time'"
                  v-model="field.value"
                  class="message-push-rule-card__input message-push-rule-card__time"
                  format="HH:mm"
                  value-format="HH:mm"
                  placeholder="请选择时间"
                  :clearable="false"
                  @click.stop
                />
                <ElInput
                  v-else-if="field.controlType === 'readonly'"
                  v-model="field.value"
                  readonly
                  class="message-push-rule-card__input message-push-rule-card__input--readonly"
                  @click.stop
                />
                <ElSelect
                  v-else
                  v-model="field.value"
                  class="message-push-rule-card__input"
                  @click.stop
                >
                  <ElOption
                    v-for="option in field.options"
                    :key="option"
                    :label="option"
                    :value="option"
                  />
                </ElSelect>
              </div>
            </div>
          </article>
        </div>

        <footer class="message-push-auto-trigger__footer">
          <p v-if="configDirty && !saving" class="message-push-auto-trigger__footer-hint">
            有未保存修改
          </p>
          <p v-else-if="syncingSchedule" class="message-push-auto-trigger__footer-hint">
            正在同步启用排期，请稍候…
          </p>
          <span class="message-push-label-with-tip message-push-auto-trigger__save-wrap">
            <ElButton type="primary" :loading="saving" @click="handleSaveConfig">
              {{ syncingSchedule ? '同步排期中…' : saving ? '保存中…' : '保存配置' }}
            </ElButton>
            <TipCircle
              :width="300"
              content="保存只更新规则配置；站内信要等套餐到期/宽限触发点到了才会发到收件箱，不是点保存就立刻推。规则已启用时，保存按钮会转圈直到排期同步并刷新列表后才提示成功，可能稍慢，属正常。"
            />
          </span>
        </footer>
      </div>

      <aside class="message-push-auto-trigger__preview">
        <div class="message-push-preview">
          <div v-if="activeRule" class="message-push-auto-trigger__preview-head">
            <p class="message-push-preview__title">发送模板预览</p>
            <div class="message-push-auto-trigger__preview-meta">
              <div class="message-push-auto-trigger__preview-meta-row">
                <span class="message-push-auto-trigger__preview-meta-label">当前规则</span>
                <span class="message-push-auto-trigger__preview-meta-value">
                  {{ activeRule.title }}
                </span>
              </div>
              <div class="message-push-auto-trigger__preview-meta-row">
                <span class="message-push-auto-trigger__preview-meta-label">操作人</span>
                <span class="message-push-auto-trigger__preview-meta-value">
                  {{ currentOperatorName }}
                </span>
              </div>
            </div>
          </div>
          <p v-else class="message-push-preview__title">发送模板预览</p>

          <template v-if="activeRule">
            <section class="message-push-auto-trigger__template-editor">
              <div class="message-push-auto-trigger__template-section-head">
                <div>
                  <p class="message-push-auto-trigger__template-section-title">
                    <span class="message-push-label-with-tip">
                      模板编辑
                      <TipCircle
                        :width="280"
                        content="请直接写用户能看懂的正文，发送内容与预览一致。收件人是各企业超级管理员，可用「您的企业」表述。"
                      />
                    </span>
                  </p>
                  <p class="message-push-auto-trigger__template-section-desc">编辑发送正文</p>
                </div>
                <span class="message-push-auto-trigger__template-badge is-edit">可编辑</span>
              </div>
              <ElInput
                v-model="activeRule.templateContent"
                type="textarea"
                :rows="7"
                resize="vertical"
                class="message-push-auto-trigger__template-textarea"
                placeholder="请输入模板内容"
              />
            </section>

            <section class="message-push-auto-trigger__template-preview">
              <div class="message-push-auto-trigger__template-section-head">
                <div>
                  <p class="message-push-auto-trigger__template-section-title">用户预览</p>
                  <p class="message-push-auto-trigger__template-section-desc">
                    用户实际收到的正文（与左侧模板一致）
                  </p>
                </div>
                <span class="message-push-auto-trigger__template-badge is-readonly">只读</span>
              </div>
              <div class="message-push-auto-trigger__template-preview-content">
                {{ activeRuleUserPreview }}
              </div>
            </section>
          </template>

          <p v-else class="message-push-preview__title">暂无规则</p>
        </div>
      </aside>
    </div>

    <SendRecordDialog
      :key="sendRecordRule?.remoteId || ''"
      v-model="sendRecordVisible"
      :rule="sendRecordRule"
    />

    <StandardDialog
      v-model="configRecordVisible"
      v-model:fullscreen="configRecordFullscreen"
      :title="configRecordRule?.title ?? '配置记录'"
      width="1200px"
      top="5vh"
      class="message-push-config-record-dialog"
    >
      <div v-loading="configRecordLoading" class="message-push-config-record">
        <div class="message-push-config-record__toolbar">
          <div class="message-push-config-record__toolbar-main">
            <p class="message-push-config-record__hint">
              <span class="message-push-label-with-tip">
                共 {{ configRecordList.length }} 条
                <TipCircle
                  :width="300"
                  content="自动规则每次保存会换任务编号；配置记录已按规则类型合并历次版本，可看到多次修改。任务版本列对应该条记录实际所属的任务 ID。"
                />
              </span>
            </p>
            <ElInput
              v-model="configRecordKeyword"
              class="message-push-config-record__search"
              clearable
              :prefix-icon="Search"
              placeholder="搜索配置项/变更内容/操作人"
            />
            <ElSelect
              v-model="configRecordTimeFilter"
              class="message-push-config-record__filter"
              placeholder="全部时间"
            >
              <ElOption
                v-for="opt in CONFIG_TIME_OPTIONS"
                :key="opt.value"
                :label="opt.label"
                :value="opt.value"
              />
            </ElSelect>
            <ElSelect
              v-model="configRecordStatusFilter"
              class="message-push-config-record__filter"
              placeholder="全部状态"
            >
              <ElOption
                v-for="opt in CONFIG_STATUS_OPTIONS"
                :key="opt.value"
                :label="opt.label"
                :value="opt.value"
              />
            </ElSelect>
            <ElButton
              class="message-push-config-record__reset"
              :icon="RefreshRight"
              @click="resetConfigRecordFilters"
            >
              重置
            </ElButton>
          </div>
        </div>

        <div class="message-push-config-record__table-wrap">
          <ElTable
            :key="configRecordRule?.remoteId || ''"
            :data="pagedConfigRecordList"
            :max-height="configRecordTableMaxHeight"
            border
            class="message-push-page__table message-push-page__table--config-record"
            empty-text="暂无配置记录"
            @sort-change="handleConfigRecordSort"
          >
            <ElTableColumn
              type="index"
              label="序号"
              width="58"
              align="center"
              header-align="center"
              :index="(index) => (configRecordPage - 1) * configRecordPageSize + index + 1"
            />

            <ElTableColumn label="变更内容" min-width="300" align="left" header-align="left">
              <template #default="{ row }">
                <p class="message-push-config-change__before">{{ row.changeContent.before }}</p>
                <p class="message-push-config-change__after">{{ row.changeContent.after }}</p>
              </template>
            </ElTableColumn>

            <ElTableColumn
              label="操作人"
              prop="operator"
              min-width="120"
              sortable="custom"
              align="left"
              header-align="left"
            />

            <ElTableColumn
              label="操作时间"
              prop="operateTime"
              min-width="170"
              sortable="custom"
              align="left"
              header-align="left"
            />

            <ElTableColumn
              v-if="configRecordHasMultipleVersions"
              label="任务版本"
              prop="taskVersionId"
              min-width="100"
              align="left"
              header-align="left"
              show-overflow-tooltip
            >
              <template #default="{ row }">
                {{ row.taskVersionId || '—' }}
              </template>
            </ElTableColumn>

            <ElTableColumn
              label="结果"
              prop="status"
              min-width="100"
              sortable="custom"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                <span
                  class="message-push-tag"
                  :class="getConfigStatusTagClass(row.status as ConfigRecordStatus)"
                >
                  {{ getConfigStatusLabel(row.status as ConfigRecordStatus) }}
                </span>
              </template>
            </ElTableColumn>
          </ElTable>
        </div>
        <div v-if="configRecordList.length" class="message-push-config-record__pager">
          <span>共 {{ configRecordList.length }} 条配置记录</span>
          <ElPagination
            v-model:current-page="configRecordPage"
            v-model:page-size="configRecordPageSize"
            :page-sizes="[10, 20, 50]"
            :total="configRecordList.length"
            layout="sizes, prev, pager, next"
          />
        </div>
      </div>
    </StandardDialog>
  </section>
</template>

<style scoped lang="scss">
@use '../styles.scss';
</style>

<style lang="scss">
.message-push-config-record-dialog.standard-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  overflow: hidden;

  &:not(.is-fullscreen) {
    width: min(1200px, calc(100vw - 48px)) !important;
    height: min(720px, calc(100vh - 10vh)) !important;
    max-height: calc(100vh - 10vh);
    margin-right: auto;
    margin-left: auto;
  }

  &.is-fullscreen {
    height: 100% !important;
    max-height: none;
    margin: 0 !important;
  }

  .el-dialog__body {
    display: flex;
    min-height: 0;
    flex: 1;
    flex-direction: column;
    overflow: hidden;
  }
}
</style>
