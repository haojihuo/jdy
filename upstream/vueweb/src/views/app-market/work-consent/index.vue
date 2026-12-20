<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElEmpty, ElInput, ElMessage, ElMessageBox, ElResult, ElSkeleton, ElTag } from 'element-plus';
import { decideWorkConsent, fetchWorkConsent } from '@/service/api/market';
import { formatDateTime } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 作品复用同意（契约 C10，MA work-consents）：服务商想把给你企业做的系统整理成市场作品上架时，需要你（客户企业超管）同意。
 * 页面列出要复用的对象清单（只含结构，不含业务数据），同意 / 拒绝，带包指纹防止同意后被替换内容。
 * 链接经站内信发给客户超管；客户企业不一定开了市场菜单，所以这个页面不挂菜单准入（后端按超管校验）。
 */
defineOptions({ name: 'AppMarketWorkConsent' });

const route = useRoute();
const workId = computed(() => Number(route.query.id ?? route.query.work_id) || 0);
const loading = ref(true);
const consent = ref<Api.Market.WorkConsent | null>(null);
const note = ref('');
const saving = ref(false);
const decided = ref<'AGREE' | 'REJECT' | null>(null);

async function load() {
  if (!workId.value) {
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    consent.value = await fetchWorkConsent(workId.value);
    if (consent.value.status === 'AGREED' || consent.value.status === 'AGREE') decided.value = 'AGREE';
    if (consent.value.status === 'REJECTED' || consent.value.status === 'REJECT') decided.value = 'REJECT';
  } catch (e) {
    consent.value = null;
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

watch(workId, load, { immediate: true });

const objects = computed(() => consent.value?.objects ?? []);
const grouped = computed(() => {
  const m = new Map<string, string[]>();
  objects.value.forEach((o) => {
    if (!m.has(o.type)) m.set(o.type, []);
    m.get(o.type)!.push(o.name);
  });
  return [...m.entries()];
});

const TYPE_TEXT: Record<string, string> = {
  form: '表单',
  flow_form: '流程表单',
  section: '栏目',
  page: '看板 / 自定义页',
  dataflow: '数据工厂',
  print: '打印模板',
  ai_tool: 'AI 小工具',
  message: '消息',
  docgen: '单据转换',
  qrcode: '二维码',
};

async function decide(d: 'AGREE' | 'REJECT') {
  if (d === 'REJECT' && !note.value.trim()) {
    ElMessage.warning('拒绝时说明一下原因，服务商会看到');
    return;
  }
  const ok = await ElMessageBox.confirm(
    d === 'AGREE' ? '同意后，服务商可以把这套系统的结构（不含你的业务数据）整理成作品上架。确定同意？' : '拒绝后服务商不能用这套系统上架。确定拒绝？',
    d === 'AGREE' ? '同意复用' : '拒绝复用',
    { type: d === 'AGREE' ? 'info' : 'warning' },
  )
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  saving.value = true;
  try {
    await decideWorkConsent(workId.value, { decision: d, note: note.value.trim() || undefined, package_sha256: consent.value?.package_sha256 ?? null });
    decided.value = d;
  } catch (e) {
    handleMarketError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div class="mk-page mkwc">
    <ElSkeleton v-if="loading" :rows="6" animated />
    <ElEmpty v-else-if="!consent" description="链接无效，或你不是这家企业的超管" />
    <ElResult
      v-else-if="decided"
      :icon="decided === 'AGREE' ? 'success' : 'info'"
      :title="decided === 'AGREE' ? '已同意复用' : '已拒绝复用'"
      :sub-title="consent.decided_at ? formatDateTime(consent.decided_at) : '服务商会收到通知'"
    />
    <section v-else class="mk-card">
      <div class="mk-card__head">
        <h3 class="mk-card__title">作品复用同意</h3>
      </div>
      <p class="mkwc__lead">
        <b>{{ consent.partner_name ?? '服务商' }}</b>
        想把给你企业做的「<b>{{ consent.title ?? `作品 #${consent.work_id}` }}</b>」整理成作品上架到应用市场。上架内容只包含系统结构（表单、流程、报表等），
        <b>不包含你的业务数据、成员和部门</b>（部门会转成占位，由买家自己绑定）。
      </p>
      <ElAlert type="info" :closable="false" show-icon title="同意后服务商仍需通过平台审核；如果之后内容有变化，需要重新征得你同意。" class="mb-12px" />

      <h4 class="mkwc__h">要复用的对象（{{ objects.length }}）</h4>
      <div v-if="grouped.length" class="mkwc__objs">
        <div v-for="[type, names] in grouped" :key="type" class="mkwc__group">
          <span>{{ TYPE_TEXT[type] ?? type }}（{{ names.length }}）</span>
          <div>
            <ElTag v-for="n in names" :key="n" size="small" effect="plain">{{ n }}</ElTag>
          </div>
        </div>
      </div>
      <p v-else class="mk-muted">服务商还没整理出对象清单。</p>
      <p v-if="consent.package_sha256" class="mk-muted mkwc__sha">内容指纹：{{ consent.package_sha256.slice(0, 16) }}…</p>

      <ElInput v-model="note" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="备注（拒绝时必填）" class="mt-12px" />
      <div class="mkwc__actions">
        <ElButton :loading="saving" @click="decide('REJECT')">拒绝</ElButton>
        <ElButton type="primary" :loading="saving" @click="decide('AGREE')">同意复用</ElButton>
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkwc {
  max-width: 820px;
  margin: 0 auto;

  &__lead {
    margin: 0 0 12px;
    font-size: 14px;
    line-height: 1.8;
  }

  &__h {
    margin: 12px 0 8px;
    font-size: 14px;
  }

  &__objs {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  &__group {
    display: flex;
    gap: 10px;
    font-size: 13px;

    > span {
      flex: 0 0 130px;
      color: var(--el-text-color-secondary);
    }

    div {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }
  }

  &__sha {
    margin-top: 10px;
  }

  &__actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 16px;
  }
}
</style>
