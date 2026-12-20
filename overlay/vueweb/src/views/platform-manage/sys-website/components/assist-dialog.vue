<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { clearOpsVerify, isOpsStepUpError, opsVerifyHeaders } from '@/service/api/ops';
import {
  type AssistInfo,
  type SiteRow,
  fetchAssistConfig,
  fetchAssistInfo,
  saveAssistConfig,
  websiteAdminErrorMessage,
} from '@/service/api/website-admin';
import { parseConfigJson, reasonError, remainingText } from './website-admin-view';

/**
 * 代客调整（契约 28 S5；FD7 起走 Q3 的官网授权链路）：
 *  - 客户超管先在「官网 → 代建授权 → 授权平台协助」给平台一张授权（≤ 30 天，可续期、随时撤销）；
 *  - 平台员工二次验证后才能读草稿；写原因 + 二次验证后保存站点草稿配置（经 S1 校验器严格校验，不直接发布；不能新接数据来源）；
 *  - 每次读 / 保存都进客户授权的访问记录，保存写审计（log-service，客户在「平台操作记录」能看到）。
 */
const props = defineProps<{ site: SiteRow | null }>();
const emit = defineEmits<{ close: []; saved: [] }>();

const open = computed({
  get: () => props.site !== null,
  set: (v: boolean) => {
    if (!v) emit('close');
  },
});

const info = ref<AssistInfo | null>(null);
const text = ref('');
const baseHash = ref('');
const reason = ref('');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const serverErrors = ref<string[]>([]);

const parsed = computed(() => parseConfigJson(text.value));
const parseError = computed(() => {
  const p = parsed.value;
  return p.ok ? '' : p.error;
});
const canSave = computed(
  () => Boolean(info.value && (!info.value.require_grant || info.value.active_grant)) && parsed.value.ok && !reasonError(reason.value),
);

async function load(id: number) {
  loading.value = true;
  error.value = '';
  serverErrors.value = [];
  info.value = null;
  text.value = '';
  reason.value = '';
  try {
    info.value = await fetchAssistInfo(id);
    if (info.value.require_grant && !info.value.active_grant) return;
    const c = await fetchAssistConfig(id, await opsVerifyHeaders());
    text.value = JSON.stringify(c.config, null, 2);
    baseHash.value = c.base_hash;
  } catch (e) {
    if (isOpsStepUpError(e)) clearOpsVerify();
    error.value = (e as Error)?.message === 'cancelled' ? '读取草稿需要二次验证' : websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function save() {
  const site = props.site;
  const p = parsed.value;
  if (!site || !p.ok) return;
  saving.value = true;
  serverErrors.value = [];
  try {
    const headers = await opsVerifyHeaders();
    const r = await saveAssistConfig(site.id, { config: p.value, reason: reason.value.trim(), base_hash: baseHash.value }, headers);
    baseHash.value = r.base_hash;
    ElMessage.success('已保存到站点草稿（未发布）；客户在「平台操作记录」能看到本次调整');
    emit('saved');
    await load(site.id);
  } catch (e) {
    if (isOpsStepUpError(e)) clearOpsVerify();
    const data = (e as { response?: { data?: { data?: { errors?: Array<{ path?: string; message?: string }> } } } })?.response?.data?.data;
    serverErrors.value = (data?.errors ?? []).slice(0, 20).map((x) => `${x.path ?? ''} ${x.message ?? ''}`.trim());
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(websiteAdminErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

watch(
  () => props.site,
  (s) => {
    if (s) load(s.id);
  },
  { immediate: true },
);
</script>

<template>
  <ElDialog v-model="open" :title="site ? `代客调整：${site.company_name || `企业 #${site.company_id}`}` : '代客调整'" width="860px" destroy-on-close>
    <div v-loading="loading">
      <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />
      <template v-if="info">
        <ElAlert
          v-if="info.require_grant && !info.active_grant"
          type="warning"
          show-icon
          :closable="false"
          class="mb-3"
          :title="info.grant_source === 'unavailable' ? '查不到客户授权（官网代建授权功能未开启），暂不能代客调整' : '客户没有给平台有效的官网协助授权，不能代客调整'"
          description="请联系客户超管在「官网 → 代建授权」点「授权平台协助」（最长 30 天，可随时撤销；客户能看到每次访问记录）。"
        />
        <div v-if="info.active_grant" class="mb-3 text-12px">
          <ElTag size="small" type="success">授权有效</ElTag>
          授权号 {{ info.active_grant.grant_no }} · 剩余 {{ remainingText(info.active_grant.remaining_seconds) }}
        </div>
        <div v-if="!info.require_grant" class="mb-3 text-12px text-orange-500">当前环境未要求客户授权（SITE_ADMIN_ASSIST_REQUIRE_GRANT=false，仅限开发环境）</div>

        <div class="mb-1 text-12px text-gray-500">站点配置（JSON；保存时按区块 Schema 严格校验，未知区块 / 参数、非 http(s) 链接、脚本一律拒绝）</div>
        <ElInput v-model="text" type="textarea" :rows="18" class="font-mono" spellcheck="false" />
        <div v-if="parseError" class="mt-1 text-12px text-red-500">{{ parseError }}</div>
        <ElAlert v-if="serverErrors.length" type="error" :closable="false" class="mt-2" title="校验未通过">
          <div v-for="(m, i) in serverErrors" :key="i" class="text-12px">{{ m }}</div>
        </ElAlert>
        <ElInput v-model="reason" class="mt-3" type="textarea" :rows="2" maxlength="500" show-word-limit placeholder="调整原因（4–500 字，进审计，客户可见）" />

        <div v-if="info.history.length" class="mt-3">
          <div class="mb-1 text-12px font-600">最近的代客调整</div>
          <ElTable :data="info.history" size="small" max-height="180">
            <ElTableColumn label="时间" prop="created_at" width="170" />
            <ElTableColumn label="员工" prop="staff_name" width="110" />
            <ElTableColumn label="原因" prop="reason" show-overflow-tooltip />
            <ElTableColumn label="改动" prop="summary" show-overflow-tooltip />
          </ElTable>
        </div>
      </template>
    </div>
    <template #footer>
      <ElButton @click="open = false">关闭</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!canSave" @click="save">二次验证并保存草稿</ElButton>
    </template>
  </ElDialog>
</template>
