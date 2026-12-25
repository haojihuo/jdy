<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElEmpty, ElInput, ElMessage, ElPagination, ElRadioButton, ElRadioGroup, ElResult, vLoading } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { resolveSellerError } from '@/components/market-seller';
import { APPEAL_KINDS, APPEAL_STATUS, EvidenceLinks, HOLD_KINDS, NEED_RELOAD, governError, governErrorText, reasonName, refreshTodoSummary } from '@/components/market-govern';
import { decideProductAppeal, fetchProductAppeals } from '@/service/api/market-govern';
import type { ProductAppeal } from '@/service/api/market-govern';
import TodoCard from './todo-card.vue';

/**
 * 伙伴申诉。原单的发起人任何情况都不能处理；原批准人只有人手不够、写明原因时才能处理，记录里会写出来。
 */
defineOptions({ name: 'MarketTodoAppeals' });

const status = ref<'OPEN' | 'ALL'>('OPEN');
const rows = ref<ProductAppeal[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(true);
const error = ref('');

let seq = 0;
async function load() {
  const n = ++seq;
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchProductAppeals(status.value, page.value);
    if (n !== seq) return;
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    if (n !== seq) return;
    rows.value = [];
    total.value = 0;
    error.value = governErrorText(e, '没读到，请再试一次');
  }
  loading.value = false;
}
onMounted(load);
function change() {
  page.value = 1;
  load();
}

// ---------------- 处理 ----------------
const target = ref<ProductAppeal | null>(null);
const act = ref<'accept' | 'reject'>('accept');
const form = reactive({ reply: '', short_handed: false, short_handed_reason: '' });
const askShort = ref(false);
const saving = ref(false);
const formError = ref('');
const open = computed({
  get: () => Boolean(target.value),
  set: (v) => {
    if (!v) target.value = null;
  },
});

function decide(a: ProductAppeal, k: 'accept' | 'reject') {
  Object.assign(form, { reply: '', short_handed: false, short_handed_reason: '' });
  askShort.value = Boolean(a.need_short_handed);
  formError.value = '';
  act.value = k;
  target.value = a;
}

const effect = computed(() => {
  if (act.value === 'reject') return '限制继续有效，伙伴不能对同一件事再申诉。';
  if (target.value?.kind === 'RECTIFY') return '记下「整改合格」，不会自动恢复销售。要恢复，请到「商品管理」对这个商品申请上架，由另一位平台人员批准。';
  return '解除限制，商品停在「已下架」，由伙伴自己重新上架。';
});

async function submit() {
  const a = target.value;
  if (!a || saving.value) return;
  if (!form.reply.trim()) {
    formError.value = '先写给伙伴的答复';
    return;
  }
  if (askShort.value && (!form.short_handed || !form.short_handed_reason.trim())) {
    formError.value = '这件事是你批准的，人手不够时要勾选并写明原因才能处理';
    return;
  }
  saving.value = true;
  formError.value = '';
  try {
    await decideProductAppeal(a.id, act.value, {
      reply: form.reply.trim(),
      ...(askShort.value ? { short_handed: true, short_handed_reason: form.short_handed_reason.trim() } : {}),
    });
    ElMessage.success(`已处理，并通知伙伴：${a.title}`);
    target.value = null;
    refreshTodoSummary();
    load();
  } catch (e) {
    const p = resolveSellerError(e);
    if (p?.code === 'APPEAL_CONFLICT' && p.data.can_short_handed && !askShort.value) {
      askShort.value = true;
      formError.value = '这件事是你批准的，最好换一位同事处理。人手不够时可以勾选并写明原因。';
    } else if (NEED_RELOAD.includes(p?.code ?? '')) {
      governError(e);
      target.value = null;
      load();
    } else formError.value = governErrorText(e, '没处理成，请稍后重试');
  } finally {
    saving.value = false;
  }
}

const sub = (a: ProductAppeal) => [a.owner_name, HOLD_KINDS[a.hold?.kind ?? ''], formatDateTime(a.created_at)].filter(Boolean).join('，');
</script>

<template>
  <div v-loading="loading" class="tda">
    <div class="tda__bar">
      <ElRadioGroup v-model="status" size="small" aria-label="申诉状态" @change="change">
        <ElRadioButton value="OPEN">待处理</ElRadioButton>
        <ElRadioButton value="ALL">全部</ElRadioButton>
      </ElRadioGroup>
      <ElButton :icon="Refresh" size="small" :loading="loading" @click="load">刷新</ElButton>
    </div>
    <ElResult v-if="error" icon="warning" :title="error">
      <template #extra><ElButton :loading="loading" @click="load">再读一次</ElButton></template>
    </ElResult>
    <ElEmpty v-else-if="!loading && !rows.length" :description="status === 'OPEN' ? '没有待处理的申诉' : '还没有申诉'" />
    <TodoCard
      v-for="a in rows"
      :key="a.id"
      :title="`${APPEAL_KINDS[a.kind] ?? '申诉'}：${a.title}`"
      :sub="sub(a)"
      :tags="[APPEAL_STATUS[a.status] ?? { label: a.status }]"
    >
      <p v-if="a.hold?.reason || a.hold?.reason_code">当时的处理原因：{{ [reasonName(a.hold?.reason_code), a.hold?.reason].filter(Boolean).join('，') }}</p>
      <p>伙伴说：{{ a.content }}</p>
      <EvidenceLinks :items="a.evidence" />
      <p v-if="a.reply">平台答复：{{ a.reply }}{{ a.handled_by_name ? `（${a.handled_by_name}）` : '' }}</p>
      <p v-if="a.short_handed" class="tda__short">由原批准人处理，原因：{{ a.short_handed_reason || '没有写' }}</p>
      <template v-if="a.status === 'OPEN'" #actions>
        <span v-if="a.can_handle === false && !a.need_short_handed" class="tda__wait">{{ a.why_not || '这件事是您发起的，请换一位同事处理' }}</span>
        <template v-else>
          <ElButton size="small" type="primary" @click="decide(a, 'accept')">{{ a.kind === 'RECTIFY' ? '整改合格' : '申诉成立' }}</ElButton>
          <ElButton size="small" @click="decide(a, 'reject')">{{ a.kind === 'RECTIFY' ? '整改不合格' : '申诉不成立' }}</ElButton>
        </template>
      </template>
    </TodoCard>
    <div v-if="total > 20" class="tda__pager">
      <ElPagination v-model:current-page="page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDialog
      v-model="open"
      :title="`${act === 'accept' ? (target?.kind === 'RECTIFY' ? '整改合格' : '申诉成立') : target?.kind === 'RECTIFY' ? '整改不合格' : '申诉不成立'}「${target?.title ?? ''}」`"
      width="min(480px, calc(100vw - 24px))"
      align-center
      append-to-body
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      :show-close="!saving"
    >
      <p class="tda__text">{{ effect }}</p>
      <label class="tda__label" for="tda-reply">给伙伴的答复（必填，伙伴会看到）</label>
      <ElInput id="tda-reply" v-model="form.reply" type="textarea" :rows="3" maxlength="500" show-word-limit @input="formError = ''" />
      <div v-if="askShort" class="tda__ask">
        <ElCheckbox v-model="form.short_handed" @change="formError = ''">这件事原来是我批准的，现在没有别的同事能处理</ElCheckbox>
        <ElInput v-model="form.short_handed_reason" aria-label="没有别的同事能处理的原因" maxlength="500" placeholder="写明原因，会留在记录里" @input="formError = ''" />
      </div>
      <p class="tda__err" role="alert">{{ formError }}</p>
      <template #footer>
        <ElButton :disabled="saving" @click="open = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">确定</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.tda {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 160px;

  &__bar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    justify-content: space-between;
  }

  &__pager {
    display: flex;
    justify-content: flex-end;
  }

  &__wait,
  &__short {
    color: var(--el-color-warning-dark-2);
  }

  &__text {
    margin: 0 0 10px;
    line-height: 1.7;
  }

  &__label {
    display: block;
    margin-bottom: 4px;
    font-size: 13px;
  }

  &__ask {
    margin-top: 12px;
    padding: 8px 12px;
    border-radius: 8px;
    background: var(--el-color-warning-light-9);

    :deep(.el-checkbox) {
      height: auto;
      white-space: normal;
    }
  }

  &__err {
    min-height: 20px;
    margin: 6px 0 0;
    font-size: 13px;
    color: var(--el-color-danger);
  }
}
</style>
