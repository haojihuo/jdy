<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDivider,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  vLoading,
} from 'element-plus';
import { formatCents } from '@/components/billing/billing-format';
import { MoneyInput, PRICING_MODES, PRODUCT_TYPES, PRICING_CODES, handleSellerError, labelOf } from '@/components/market-seller';
import {
  checkAdminBundle,
  createAdminProduct,
  fetchAdminProduct,
  fetchAdminProducts,
  saveAdminBundleItems,
  saveAdminSku,
  updateAdminProduct,
} from '@/service/api/market-admin';

/**
 * 平台组合编辑（契约 §7.4、M2 §3.3）：平台把伙伴在售且同意参与平台组合（allow_curated）的商品与自营商品组成组合。
 * 组合 = product_type BUNDLE + bundle_kind CURATED（MA 商品接口）；子项 2~8 个；组合价走三条硬线（组合价 ≤ Σ 子项现价、
 * 折扣 ≤ bundle_discount_max_pct、≥ 底价；伙伴子项到手 ≥ 其组合底价 curated_floor_cents），由 MA bundle-check 计算。
 * 分摊尾差归最后一个子项，佣金按子项各算（服务端）。
 */
defineOptions({ name: 'MarketCuratedEditor' });

const props = defineProps<{ productId: number | null }>();
const emit = defineEmits<{ saved: [id: number] }>();

interface Child {
  child_product_id: number;
  child_sku_id: number | null;
  title: string;
  owner_partner_id?: number | null;
  curated_floor_cents?: number | null;
  skus: Api.MarketPartner.Sku[];
}

const loading = ref(false);
const saving = ref(false);
const form = reactive({ title: '', subtitle: '', description: '', price_cents: null as number | null, sku_id: null as number | null });
const children = ref<Child[]>([]);
const check = ref<Api.MarketPartner.BundleCheck | null>(null);

async function load() {
  check.value = null;
  if (!props.productId) {
    Object.assign(form, { title: '', subtitle: '', description: '', price_cents: null, sku_id: null });
    children.value = [];
    return;
  }
  loading.value = true;
  try {
    const p = await fetchAdminProduct(props.productId);
    form.title = p.title;
    form.subtitle = p.subtitle ?? '';
    form.description = p.description ?? '';
    const sku = p.skus?.[0];
    form.sku_id = sku?.id ?? null;
    form.price_cents = sku?.list_price_cents ?? null;
    children.value = await Promise.all(
      (p.bundle_items ?? []).map(async (b) => {
        const cp = await fetchAdminProduct(b.child_product_id).catch(() => null);
        return {
          child_product_id: b.child_product_id,
          child_sku_id: b.child_sku_id,
          title: b.title ?? cp?.title ?? `#${b.child_product_id}`,
          owner_partner_id: b.owner_partner_id ?? cp?.owner_partner_id,
          curated_floor_cents: cp?.curated_floor_cents ?? null,
          skus: cp?.skus ?? [],
        };
      }),
    );
  } catch (e) {
    handleSellerError(e, '加载组合失败');
  } finally {
    loading.value = false;
  }
}

watch(() => props.productId, load, { immediate: true });

// ---------------- 子项候选 ----------------
const candQ = ref('');
const candLoading = ref(false);
const candidates = ref<Api.MarketPartner.Product[]>([]);

async function searchCandidates(q = candQ.value) {
  candLoading.value = true;
  try {
    const res = await fetchAdminProducts({ status: 'ON_SALE', q: q || undefined, per_page: 50 });
    // 只要单品；伙伴商品须伙伴同意参与平台组合（allow_curated），自营（owner 0）不受限
    candidates.value = res.items.filter(
      (p) => p.product_type !== 'BUNDLE' && (Number(p.owner_partner_id ?? 0) === 0 || p.allow_curated),
    );
  } catch (e) {
    handleSellerError(e, '搜索商品失败');
  } finally {
    candLoading.value = false;
  }
}

async function addChild(id: number) {
  if (children.value.some((c) => c.child_product_id === id)) return;
  if (children.value.length >= 8) {
    ElMessage.warning('组合子项最多 8 个');
    return;
  }
  try {
    const p = await fetchAdminProduct(id);
    const skus = (p.skus ?? []).filter((s) => s.status !== 'DISABLED');
    children.value.push({
      child_product_id: id,
      child_sku_id: skus[0]?.id ?? null,
      title: p.title,
      owner_partner_id: p.owner_partner_id,
      curated_floor_cents: p.curated_floor_cents ?? null,
      skus,
    });
    check.value = null;
  } catch (e) {
    handleSellerError(e, '读取商品失败');
  }
}

function removeChild(i: number) {
  children.value.splice(i, 1);
  check.value = null;
}

function move(i: number, d: number) {
  const j = i + d;
  if (j < 0 || j >= children.value.length) return;
  const arr = children.value;
  [arr[i], arr[j]] = [arr[j], arr[i]];
}

const sumList = computed(() =>
  children.value.reduce((s, c) => s + Number(c.skus.find((k) => k.id === c.child_sku_id)?.list_price_cents ?? 0), 0),
);

const ready = computed(() => form.title.trim() && children.value.length >= 2 && children.value.every((c) => c.child_sku_id));

// ---------------- 保存 ----------------
async function save() {
  if (!ready.value) {
    ElMessage.warning('请填写标题，并选择至少 2 个子项（每项选一个规格）');
    return;
  }
  saving.value = true;
  try {
    let id = props.productId;
    const base = { title: form.title.trim(), subtitle: form.subtitle || null, description: form.description || null };
    if (!id) {
      id = (await createAdminProduct({ ...base, product_type: 'BUNDLE', bundle_kind: 'CURATED', install_mode: 'COPY' })).id;
    } else {
      await updateAdminProduct(id, base);
    }
    await saveAdminBundleItems(
      id,
      children.value.map((c) => ({ child_product_id: c.child_product_id, child_sku_id: Number(c.child_sku_id) })),
    );
    if (form.price_cents !== null) {
      const sku = await saveAdminSku(
        id,
        { name: '组合价', pricing_mode: 'ONE_TIME', install_mode: 'COPY', list_price_cents: form.price_cents },
        form.sku_id ?? undefined,
      );
      form.sku_id = sku?.id ?? form.sku_id;
      check.value = await checkAdminBundle(id, form.price_cents);
    }
    ElMessage.success('已保存');
    emit('saved', id);
  } catch (e) {
    handleSellerError(e, '保存组合失败');
  } finally {
    saving.value = false;
  }
}

async function runCheck() {
  if (!props.productId || form.price_cents === null) {
    ElMessage.info('先保存组合并填写组合价，再做硬线校验');
    return;
  }
  try {
    check.value = await checkAdminBundle(props.productId, form.price_cents);
  } catch (e) {
    handleSellerError(e, '校验失败');
  }
}

searchCandidates('');
</script>

<template>
  <div v-loading="loading" class="curated-editor">
    <ElForm label-width="80px">
      <ElFormItem label="标题" required>
        <ElInput v-model="form.title" maxlength="128" placeholder="如「制造业质量管理全家桶」" />
      </ElFormItem>
      <ElFormItem label="副标题">
        <ElInput v-model="form.subtitle" maxlength="255" />
      </ElFormItem>
      <ElFormItem label="说明">
        <ElInput v-model="form.description" type="textarea" :rows="3" />
      </ElFormItem>
    </ElForm>

    <ElDivider content-position="left">子项（{{ children.length }} / 8，至少 2 个）</ElDivider>
    <div class="ms-toolbar">
      <ElSelect
        :model-value="null"
        filterable
        remote
        :remote-method="searchCandidates"
        :loading="candLoading"
        placeholder="搜索在售商品（伙伴商品须同意参与平台组合）"
        style="width: 360px"
        @change="(v: number) => addChild(v)"
      >
        <ElOption v-for="p in candidates" :key="p.id" :value="p.id" :label="`${p.title}（${labelOf(PRODUCT_TYPES, p.product_type)}）`" />
      </ElSelect>
    </div>
    <ElTable :data="children" size="small" border>
      <ElTableColumn label="#" width="44" type="index" />
      <ElTableColumn label="商品" min-width="180">
        <template #default="{ row }">
          {{ row.title }}
          <ElTag v-if="!Number(row.owner_partner_id ?? 0)" size="small" type="primary">自营</ElTag>
          <ElTag v-else size="small" type="info">伙伴 #{{ row.owner_partner_id }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="规格" min-width="180">
        <template #default="{ row }">
          <ElSelect v-model="row.child_sku_id" size="small" @change="check = null">
            <ElOption
              v-for="s in row.skus"
              :key="s.id"
              :value="s.id"
              :label="`${s.name || labelOf(PRICING_MODES, s.pricing_mode)} · ${formatCents(s.list_price_cents)}`"
            />
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn label="组合底价" width="110">
        <template #default="{ row }">{{ row.curated_floor_cents ? formatCents(row.curated_floor_cents) : '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="" width="130">
        <template #default="{ $index }">
          <ElButton link size="small" @click="move($index, -1)">上移</ElButton>
          <ElButton link size="small" @click="move($index, 1)">下移</ElButton>
          <ElButton link size="small" type="danger" @click="removeChild($index)">移除</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDivider content-position="left">组合价</ElDivider>
    <div class="ms-toolbar">
      <span>Σ 子项现价 <b>{{ formatCents(sumList) }}</b></span>
      <MoneyInput v-model="form.price_cents" />
      <span v-if="form.price_cents && sumList" class="ms-sub">相当于 {{ ((form.price_cents / sumList) * 10).toFixed(1) }} 折</span>
      <ElButton @click="runCheck">硬线校验</ElButton>
    </div>
    <template v-if="check">
      <ElAlert v-if="check.ok" type="success" :closable="false" show-icon title="组合价通过三条硬线" />
      <ElAlert
        v-for="(e, i) in check.errors ?? []"
        :key="i"
        type="error"
        :closable="false"
        show-icon
        :title="e.msg || PRICING_CODES[e.code] || e.code"
      />
      <p class="ms-sub">
        Σ 标价 {{ formatCents(check.sum_list_cents) }} · 底价 {{ formatCents(check.floor_cents) }} · 最大折扣 {{ check.max_discount_pct ?? '—' }}%
      </p>
      <ElTable v-if="check.allocations?.length" :data="check.allocations" size="small" border>
        <ElTableColumn label="子项" min-width="160">
          <template #default="{ row }">{{ row.title ?? `#${row.child_product_id ?? row.product_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="分摊" width="120">
          <template #default="{ row }">{{ formatCents(row.alloc_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="伙伴预计到手" width="130">
          <template #default="{ row }">{{ formatCents(row.net_cents) }}</template>
        </ElTableColumn>
      </ElTable>
    </template>

    <div class="curated-editor__actions">
      <ElButton type="primary" :loading="saving" @click="save">保存组合</ElButton>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.curated-editor {
  display: flex;
  flex-direction: column;
  gap: 8px;

  &__actions {
    display: flex;
    justify-content: flex-end;
    padding-top: 12px;
  }
}
</style>
