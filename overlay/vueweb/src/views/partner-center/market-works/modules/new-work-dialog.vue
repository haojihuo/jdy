<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElOption,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElStep,
  ElSteps,
  ElTag,
} from 'element-plus';
import { SOURCE_TYPES, TEMPLATE_SUBTYPES, handleSellerError, isFeatureOff, labelOf } from '@/components/market-seller';
import { createPartnerProduct, createPartnerWork, fetchPartnerSources, importDelegationWork } from '@/service/api/market-partner';

/**
 * 新建作品 / 从委托作品导入（M2 §2.1、§2.2；C10：「另存为作品」入口放在本页，委托工作台归 W4 不改）。
 *
 * 选来源 → 选粒度（整系统 / 模板 / AI 小工具）与上架角色 → 建作品与商品草稿。建好后父页面直接打开打包向导。
 * 委托沙箱作品：只允许「新建系统」类委托、交付物可复用授权 ≠ none；generic_only 的要客户对包哈希点同意（MZ8），
 * 同意状态由后端给，这里只展示并在没同意时提示「打包后发起同意」。
 */
defineOptions({ name: 'MarketWorksNewWorkDialog' });

const props = defineProps<{
  modelValue: boolean;
  /** import = 从委托作品导入（只列委托 / 沙箱作品） */
  mode: 'new' | 'import';
  listingRoles?: { id: number; name: string }[];
  presetSource?: Api.MarketPartner.Source | null;
}>();
const emit = defineEmits<{ 'update:modelValue': [v: boolean]; created: [work: Api.MarketPartner.Work] }>();

const visible = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) });

const step = ref(0);
const loading = ref(false);
const sourcesOff = ref(false);
const sources = ref<Api.MarketPartner.Source[]>([]);
const picked = ref<Api.MarketPartner.Source | null>(null);
const saving = ref(false);

const form = reactive({
  name: '',
  product_type: 'APP_SYSTEM' as string,
  template_subtype: 'form',
  listing_role_id: null as number | null,
});

const DELEGATION_TYPES = ['sandbox_work', 'delegation_work'];

const shown = computed(() =>
  props.mode === 'import'
    ? sources.value.filter((s) => DELEGATION_TYPES.includes(String(s.source_type)))
    : sources.value.filter((s) => !DELEGATION_TYPES.includes(String(s.source_type)) || props.mode === 'new'),
);

async function load() {
  loading.value = true;
  sourcesOff.value = false;
  try {
    sources.value = await fetchPartnerSources(props.mode === 'import' ? { type: 'delegation' } : undefined);
  } catch (e) {
    sources.value = [];
    if (isFeatureOff(e).off) sourcesOff.value = true;
    else handleSellerError(e, '读取可打包来源失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (!open) return;
    step.value = 0;
    picked.value = props.presetSource ?? null;
    form.name = props.presetSource?.name ?? '';
    form.listing_role_id = props.listingRoles?.length === 1 ? props.listingRoles[0].id : null;
    if (props.presetSource) {
      onPick(props.presetSource);
      step.value = 1;
    }
    load();
  },
  { immediate: true },
);

function onPick(s: Api.MarketPartner.Source) {
  picked.value = s;
  form.name = form.name || s.name;
  // AI 小工具来源只能是单工具商品；其余默认整系统
  form.product_type = s.source_type === 'ai_tool' ? 'AI_TOOL' : 'APP_SYSTEM';
}

const consentBlocked = computed(() => {
  const s = picked.value;
  if (!s || !DELEGATION_TYPES.includes(String(s.source_type))) return '';
  if (s.reuse_grant === 'none') return '这份委托的交付物不可复用（客户未授权），不能上架';
  return '';
});

const consentHint = computed(() => {
  const s = picked.value;
  if (!s || s.reuse_grant !== 'generic_only') return '';
  return s.consent_status === 'AGREED' ? '客户已同意复用（同意记录绑定包哈希，新版本需重新同意）' : '打包后需要客户对这一版包哈希点同意才能提审';
});

async function create() {
  if (!picked.value) return;
  if (!form.name.trim()) {
    handleSellerError(new Error('请填写作品名称'));
    return;
  }
  if ((props.listingRoles?.length ?? 0) > 1 && !form.listing_role_id) {
    handleSellerError(new Error('你有多个伙伴角色，请选择以哪个角色上架（决定佣金档与保证金要求）'));
    return;
  }
  saving.value = true;
  try {
    const s = picked.value;
    let work: Api.MarketPartner.Work;
    // MKI：只有「委托」本身要先由 MB 登记成作品；已登记的委托作品（sandbox_work）与自有系统直接建商品草稿
    if (props.mode === 'import' && s.source_type === 'delegation_work') {
      work = await importDelegationWork({ delegation_work_id: Number(s.source_id), name: form.name.trim() });
    } else {
      work = await createPartnerWork({
        source_type: s.source_type,
        source_id: s.source_id,
        name: form.name.trim(),
        product_type: form.product_type,
        template_subtype: form.product_type === 'TEMPLATE' ? form.template_subtype : undefined,
        listing_role_id: form.listing_role_id ?? undefined,
      });
    }
    // 后端没顺手建商品草稿时补建一个（打包要挂在商品上）
    if (!work.product_id) {
      const p = await createPartnerProduct({
        title: form.name.trim(),
        product_type: form.product_type,
        template_subtype: form.product_type === 'TEMPLATE' ? form.template_subtype : undefined,
        source_type: s.source_type,
        source_id: s.source_id,
        work_id: work.id,
        listing_role_id: form.listing_role_id ?? undefined,
        ai_generated: Boolean(s.ai_generated),
      });
      work = { ...work, product_id: p.id, product_code: p.code, product_status: p.status };
    }
    emit('created', work);
    visible.value = false;
  } catch (e) {
    handleSellerError(e, '创建作品失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="mode === 'import' ? '从委托作品导入' : '新建作品'" width="760px" destroy-on-close>
    <ElSteps :active="step" finish-status="success" align-center class="nw-steps">
      <ElStep title="选来源" />
      <ElStep title="粒度与角色" />
    </ElSteps>

    <div v-if="step === 0">
      <ElSkeleton v-if="loading" :rows="5" animated />
      <ElAlert v-else-if="sourcesOff" type="info" :closable="false" show-icon title="可打包来源暂不可用（上架功能尚未开放或接口联调中）" />
      <ElEmpty
        v-else-if="!shown.length"
        :image-size="72"
        :description="mode === 'import' ? '没有可导入的委托作品：只有已验收、客户授权可复用的「新建系统」类委托才会出现在这里' : '没有可打包的来源'"
      />
      <div v-else class="nw-sources">
        <button
          v-for="s in shown"
          :key="`${s.source_type}:${s.source_id}`"
          type="button"
          class="nw-source"
          :class="{ 'is-active': picked && picked.source_id === s.source_id && picked.source_type === s.source_type }"
          @click="onPick(s)"
        >
          <div class="nw-source__name">{{ s.name }}</div>
          <div class="nw-source__meta">
            <ElTag size="small" effect="plain">{{ labelOf(SOURCE_TYPES, s.source_type) }}</ElTag>
            <ElTag v-if="s.ai_generated" size="small" type="info">AI 生成</ElTag>
            <ElTag v-if="s.reuse_grant === 'none'" size="small" type="danger">不可复用</ElTag>
            <ElTag v-else-if="s.reuse_grant === 'generic_only'" size="small" type="warning">需客户同意</ElTag>
          </div>
        </button>
      </div>
    </div>

    <div v-else>
      <ElAlert v-if="consentBlocked" type="error" :closable="false" show-icon :title="consentBlocked" />
      <ElAlert v-else-if="consentHint" type="warning" :closable="false" show-icon :title="consentHint" />
      <ElForm label-width="110px" class="nw-form">
        <ElFormItem label="来源">
          <span>{{ picked?.name }}（{{ labelOf(SOURCE_TYPES, picked?.source_type) }}）</span>
        </ElFormItem>
        <ElFormItem label="作品名称" required>
          <ElInput v-model="form.name" maxlength="64" show-word-limit />
        </ElFormItem>
        <ElFormItem label="打包粒度" required>
          <ElRadioGroup v-model="form.product_type" :disabled="picked?.source_type === 'ai_tool' || mode === 'import'">
            <ElRadio value="APP_SYSTEM">整系统</ElRadio>
            <ElRadio value="TEMPLATE">单模板</ElRadio>
            <ElRadio value="AI_TOOL">单 AI 小工具</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="form.product_type === 'TEMPLATE'" label="模板类型">
          <ElSelect v-model="form.template_subtype" style="width: 200px">
            <ElOption v-for="(v, k) in TEMPLATE_SUBTYPES" :key="k" :value="k" :label="v" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="listingRoles && listingRoles.length > 1" label="以哪个角色上架" required>
          <ElSelect v-model="form.listing_role_id" placeholder="决定定价规则、佣金档与保证金要求" style="width: 300px">
            <ElOption v-for="r in listingRoles" :key="r.id" :value="r.id" :label="r.name" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
    </div>

    <template #footer>
      <ElButton v-if="step === 1 && !presetSource" @click="step = 0">上一步</ElButton>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton v-if="step === 0" type="primary" :disabled="!picked" @click="step = 1">下一步</ElButton>
      <ElButton v-else type="primary" :loading="saving" :disabled="Boolean(consentBlocked)" @click="create">创建并去打包</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.nw-steps {
  margin-bottom: 16px;
}

.nw-sources {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(210px, 1fr));
  gap: 10px;
  max-height: 360px;
  overflow: auto;
}

.nw-source {
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s, box-shadow 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
  }

  &.is-active {
    border-color: var(--el-color-primary);
    box-shadow: 0 0 0 2px var(--el-color-primary-light-8);
  }

  &__name {
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-top: 6px;
  }
}

.nw-form {
  margin-top: 14px;
}
</style>
