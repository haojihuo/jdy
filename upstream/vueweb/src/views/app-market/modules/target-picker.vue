<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElInput, ElOption, ElRadio, ElRadioGroup, ElSelect, ElTreeSelect } from 'element-plus';
import { fetchDesignableSystemApps } from '@/service/api/system-app';
import type { SystemAppDto } from '@/service/api/system-app';
import { fetchSystemColumnTree } from '@/service/api/system-column';
import type { TreeNode } from '@/service/api/system-column';

/**
 * 装到哪（安装向导第 1 步、确认订单「下单后立即安装」共用；M3 §4.1，形态按 MI InstallService::targetKind）：
 *   new_system  新建一个系统（可改名）；
 *   into_system 装进已有系统（parent_column_id：放在哪个栏目下，不选 = 根目录）；
 *   onto_form   挂到已有系统的某张表单（column_id = 目标表单栏目）：审批 / 打印 / 数据工厂模板、可挂表单的 AI 小工具；
 *   tool        装进企业的「AI 小工具」库；bundle 组合按子项默认位置装。
 * 可选形态优先用 MI 向导回的 target_kinds（kinds 属性），没有时按商品类型推断。
 */
defineOptions({ name: 'MarketTargetPicker' });

const props = withDefaults(
  defineProps<{
    productType?: string | null;
    subtype?: string | null;
    defaultName?: string;
    disabled?: boolean;
    /** MI 向导 wizard.target_kinds；空 = 按商品类型推断 */
    allowedKinds?: Api.Market.TargetKind[] | null;
    /** 托管安装的系统不能作为目标（wizard.managed_targets） */
    excludeSystems?: number[] | null;
  }>(),
  { productType: null, subtype: null, defaultName: '', disabled: false, allowedKinds: null, excludeSystems: null },
);

const model = defineModel<Api.Market.InstallTarget>({ required: true });

const systems = ref<SystemAppDto[]>([]);
const tree = ref<TreeNode[]>([]);

const KIND_LABEL: Record<Api.Market.TargetKind, string> = {
  new_system: '新建一个系统',
  into_system: '装进已有系统',
  onto_form: '挂到已有系统的某张表单',
  tool: '装进「AI 小工具」',
  bundle: '按组合里各项的默认位置安装',
};

const isTool = computed(() => props.productType === 'AI_TOOL');
const isTemplate = computed(() => props.productType === 'TEMPLATE');
const needForm = computed(() => isTemplate.value && ['approval', 'print', 'dataflow'].includes(props.subtype ?? ''));
const kinds = computed<{ value: Api.Market.TargetKind; label: string }[]>(() => {
  let list: Api.Market.TargetKind[];
  if (props.allowedKinds?.length) list = props.allowedKinds;
  else if (isTool.value) list = ['tool', 'onto_form'];
  else if (needForm.value) list = ['onto_form'];
  else if (props.productType === 'BUNDLE') list = ['bundle'];
  else list = ['new_system', 'into_system'];
  return list.filter((k) => KIND_LABEL[k]).map((k) => ({ value: k, label: KIND_LABEL[k] }));
});
const isSystemTarget = computed(() => model.value.kind === 'into_system' || model.value.kind === 'onto_form');
const systemOptions = computed(() => systems.value.filter((s) => !(props.excludeSystems ?? []).includes(s.id)));

watch(
  kinds,
  (ks) => {
    if (ks.length && !ks.some((k) => k.value === model.value.kind)) {
      model.value = { kind: ks[0].value, name: ks[0].value === 'new_system' ? props.defaultName || null : null };
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (isTool.value) return;
  fetchDesignableSystemApps()
    .then((list) => {
      systems.value = list;
    })
    .catch(() => undefined);
});

watch(
  () => model.value.system_id,
  async (sid) => {
    tree.value = [];
    if (!sid || !isSystemTarget.value) return;
    try {
      tree.value = await fetchSystemColumnTree(sid);
    } catch {
      tree.value = [];
    }
  },
  { immediate: true },
);

/** 栏目只显示分组；表单选择只允许叶子表单 */
function filterTree(nodes: TreeNode[], wantForm: boolean): { value: number; label: string; disabled?: boolean; children?: unknown[] }[] {
  return nodes
    .filter((n) => (wantForm ? n.kind === 'group' || n.kind === 'form' : n.kind === 'group'))
    .map((n) => ({
      value: n.column_id ?? Number(n.id),
      label: n.name,
      disabled: wantForm ? n.kind !== 'form' : false,
      children: n.children?.length ? filterTree(n.children, wantForm) : undefined,
    }));
}

const columnOptions = computed(() => filterTree(tree.value, false));
const formOptions = computed(() => filterTree(tree.value, true));

function setKind(k: Api.Market.TargetKind) {
  const keepSystem = k === 'into_system' || k === 'onto_form';
  model.value = {
    kind: k,
    name: k === 'new_system' ? model.value.name || props.defaultName || null : null,
    system_id: keepSystem ? model.value.system_id : null,
    add_missing: model.value.add_missing,
  };
}

function setSystem(id: number) {
  model.value = { ...model.value, system_id: id, column_id: null, parent_column_id: null };
}
</script>

<template>
  <div class="mtp">
    <ElRadioGroup v-if="kinds.length > 1" :model-value="model.kind" :disabled="disabled" @change="(v) => setKind(v as Api.Market.TargetKind)">
      <ElRadio v-for="k in kinds" :key="k.value" :value="k.value">{{ k.label }}</ElRadio>
    </ElRadioGroup>
    <p v-else-if="kinds.length" class="mtp__only">{{ kinds[0].label }}</p>

    <div v-if="model.kind === 'new_system'" class="mtp__row">
      <span>系统名称</span>
      <ElInput v-model="model.name" :disabled="disabled" maxlength="40" placeholder="默认用商品名，可以改" class="mtp__ctl" />
    </div>

    <template v-if="isSystemTarget">
      <div class="mtp__row">
        <span>选择系统</span>
        <ElSelect :model-value="model.system_id ?? undefined" :disabled="disabled" filterable placeholder="选一个你能设计的系统" class="mtp__ctl" @change="setSystem">
          <ElOption v-for="s in systemOptions" :key="s.id" :label="s.name" :value="s.id" />
        </ElSelect>
      </div>
      <div v-if="model.kind === 'into_system' && model.system_id" class="mtp__row">
        <span>放在栏目</span>
        <ElTreeSelect
          v-model="model.parent_column_id"
          :data="columnOptions"
          :disabled="disabled"
          check-strictly
          clearable
          default-expand-all
          placeholder="不选就放在根目录"
          class="mtp__ctl"
        />
      </div>
      <div v-if="model.kind === 'onto_form' && model.system_id" class="mtp__row">
        <span>选择表单</span>
        <ElTreeSelect
          v-model="model.column_id"
          :data="formOptions"
          :disabled="disabled"
          default-expand-all
          placeholder="选一张表单"
          class="mtp__ctl"
        />
      </div>
      <p v-if="model.kind === 'into_system'" class="mtp__hint">装进已有系统时按「复制」方式装，装好后可以随便改；字段对不上的会在下一步提示你对应。</p>
    </template>
  </div>
</template>

<style scoped lang="scss">
.mtp {
  display: flex;
  flex-direction: column;
  gap: 12px;

  &__only {
    margin: 0;
    font-size: 13px;
    font-weight: 600;
  }

  &__row {
    display: flex;
    align-items: center;
    gap: 12px;

    > span {
      flex: 0 0 64px;
      font-size: 13px;
      color: var(--el-text-color-secondary);
    }
  }

  &__ctl {
    width: min(360px, 100%);
  }

  &__hint {
    margin: 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}
</style>
