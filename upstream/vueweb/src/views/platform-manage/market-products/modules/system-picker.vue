<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElOption, ElSelect } from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import { PRODUCT_STATUS, metaOf, sellerErrorText } from '@/components/market-seller';
import { type PackedSystem, fetchPackedSystems } from '@/service/api/market-admin';
import { type SystemAppDto, fetchSystemAppList } from '@/service/api/system-app';

/** 选平台企业自己的一个系统来打包：按名称或编号搜。warn-packed = 提醒这个系统已经有商品了 */
defineOptions({ name: 'MarketSystemPicker' });

const props = defineProps<{ warnPacked?: boolean; disabled?: boolean }>();
const emit = defineEmits<{ openProduct: [id: number] }>();
const model = defineModel<number | undefined>();

const loading = ref(false);
const error = ref('');
const systems = ref<SystemAppDto[]>([]);
const packed = ref<PackedSystem[]>([]);
const packedError = ref('');
const keyword = ref('');

const shown = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  return k ? systems.value.filter((s) => s.name.toLowerCase().includes(k) || String(s.id).includes(k)) : systems.value;
});
const mine = computed(() => (props.warnPacked ? packed.value.filter((x) => x.system_id === model.value) : []));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    systems.value = (await fetchSystemAppList()) ?? [];
  } catch (e) {
    error.value = sellerErrorText(e, '系统列表没有读到');
  } finally {
    loading.value = false;
  }
  if (!props.warnPacked) return;
  try {
    const r = await fetchPackedSystems();
    packed.value = r.items ?? [];
    packedError.value = r.error ?? '';
  } catch (e) {
    packedError.value = sellerErrorText(e, '查不到哪些系统打过包');
  }
}
onMounted(load);
</script>

<template>
  <div class="sp">
    <ElSelect
      v-model="model"
      filterable
      :filter-method="(k: string) => (keyword = k)"
      :loading="loading"
      :disabled="disabled"
      placeholder="按名称或编号搜索"
      no-data-text="没有系统"
      @visible-change="keyword = ''"
    >
      <ElOption v-for="s in shown" :key="s.id" :value="s.id" :label="`${s.name}（编号 ${s.id}）`">
        <div class="sp__opt">
          <span class="sp__name">{{ s.name }}</span>
          <span class="ms-sub">编号 {{ s.id }}{{ packed.some((x) => x.system_id === s.id) ? ' · 已有商品' : '' }}{{ s.updated_at ? ` · 更新于 ${formatDateTime(s.updated_at)}` : '' }}</span>
        </div>
      </ElOption>
    </ElSelect>
    <div v-if="error" class="ms-sub">{{ error }} <ElButton link type="primary" @click="load">重试</ElButton></div>
    <ElAlert v-if="mine.length" type="warning" :closable="false" show-icon title="这个系统已经有商品了，要出新版本请到它的详情里打，不要重复建">
      <div v-for="x in mine" :key="x.product_id">
        {{ x.title }}（{{ metaOf(PRODUCT_STATUS, x.status).label }}）
        <ElButton link type="primary" @click="emit('openProduct', x.product_id)">打开商品</ElButton>
      </div>
    </ElAlert>
    <div v-else-if="packedError && warnPacked" class="ms-sub">{{ packedError }}。选之前请先在列表里搜一下有没有同名商品。</div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.sp {
  display: grid;
  gap: 6px;
  width: 100%;
  line-height: 1.6;

  &__opt {
    display: flex;
    gap: 12px;
    justify-content: space-between;
  }

  &__name {
    overflow: hidden;
    text-overflow: ellipsis;
  }
}
</style>
