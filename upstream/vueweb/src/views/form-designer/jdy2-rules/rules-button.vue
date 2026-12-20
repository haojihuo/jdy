<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { fetchFormRules, isFormRulesDisabled } from '@/service/api/jdy2-form-rules';
import RulesDrawer from './rules-drawer.vue';
import { useJdy2RulesScope } from './scope';

/**
 * 表单校验规则（Z2）：设计器表头的「数据校验」入口。
 * 没有系统 / 栏目（新建未保存的表单）、功能关闭（接口 404 FORM_RULES_DISABLED）、没有设计权限（403）时不显示。
 */
defineOptions({ name: 'Jdy2RulesButton' });

const scope = useJdy2RulesScope();
const systemId = computed(() => Number(scope?.systemId.value) || 0);
const columnId = computed(() => Number(scope?.columnId.value) || 0);
const available = ref(false);
const count = ref(0);
const drawerVisible = ref(false);

async function probe() {
  available.value = false;
  if (systemId.value <= 0 || columnId.value <= 0) return;
  try {
    const res = await fetchFormRules({ systemId: systemId.value, columnId: columnId.value });
    count.value = (res.rules ?? []).filter(r => r.enabled).length;
    available.value = true;
  } catch (e) {
    const status = (e as { response?: { status?: number } })?.response?.status;
    // 功能关闭 / 无权限：隐藏入口；其它错误（网络抖动）照样显示，打开抽屉时再报
    available.value = !(isFormRulesDisabled(e) || status === 403 || status === 401);
  }
}

onMounted(probe);
watch([systemId, columnId], probe);
</script>

<template>
  <template v-if="available">
    <ElBadge :value="count" :hidden="!count" type="primary">
      <ElButton @click="drawerVisible = true">数据校验</ElButton>
    </ElBadge>
    <RulesDrawer
      v-model="drawerVisible"
      :system-id="systemId"
      :column-id="columnId"
      :dirty="Boolean(scope?.dirty.value)"
      @changed="count = $event"
    />
  </template>
</template>
