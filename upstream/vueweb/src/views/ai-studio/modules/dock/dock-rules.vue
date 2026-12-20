<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElTag } from 'element-plus';
import type { AiCompanyRulesView } from '@/service/api/ai-rules';
import DockEmpty from './dock-empty.vue';

/** 正在生效的企业规则，只读；要改去「生成规则」页 */
defineOptions({ name: 'AiStudioDockRules' });

const props = defineProps<{ view: AiCompanyRulesView | null; canManage: boolean }>();

const router = useRouter();
const ROUTE: string = 'ai-settings_rules';

const rules = computed(() => (props.view?.company ?? []).filter((r) => r.enabled));
const offCount = computed(() => (props.view?.company.length ?? 0) - rules.value.length);
const canGo = computed(() => router.hasRoute(ROUTE));

/** 开新页签：工作台里多半正生成到一半，不能把它换掉 */
function goRules() {
  window.open(router.resolve({ name: ROUTE as never }).href, '_blank', 'noopener');
}
</script>

<template>
  <DockEmpty
    v-if="!rules.length"
    title="企业还没有启用的规则"
    hint="把统一的要求定成规则，比如「每张表单都要有负责人」，AI 每次生成都会照着做。"
  >
    <ElButton v-if="canGo" size="small" @click="goRules">{{ canManage ? '去设置规则' : '看看生成规则' }}</ElButton>
  </DockEmpty>

  <div v-else>
    <div class="mb-2 flex items-center gap-2">
      <span class="min-w-0 flex-1 text-13px text-[var(--el-text-color-secondary)]">
        {{ rules.length }} 条规则正在生效<template v-if="offCount">，另有 {{ offCount }} 条已停用</template>
      </span>
      <ElButton v-if="canGo" size="small" @click="goRules">{{ canManage ? '去设置' : '查看全部' }}</ElButton>
    </div>
    <ul class="dock-rules m-0 list-none rd-8px p-0">
      <li v-for="r in rules" :key="r.id" class="px-3 py-2.5">
        <div class="flex items-start gap-2">
          <span class="min-w-0 flex-1 text-14px font-500 leading-snug">{{ r.title }}</span>
          <ElTag size="small" effect="plain" :type="r.checkable ? 'success' : 'info'">
            {{ r.checkable ? '程序自动检查' : '提醒 AI 遵守' }}
          </ElTag>
        </div>
        <p v-if="r.content && r.content !== r.title" class="mb-0 mt-0.5 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">
          {{ r.content }}
        </p>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.dock-rules {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-rules li + li {
  border-top: 1px solid var(--el-border-color-lighter);
}
</style>
