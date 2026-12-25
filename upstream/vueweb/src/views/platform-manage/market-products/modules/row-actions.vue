<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElDropdown, ElDropdownItem, ElDropdownMenu, ElTag } from 'element-plus';
import { leftText, requestActionName } from '@/components/market-govern';
import type { BoardRow } from '@/service/api/market-govern';
import { rowButtons } from './board-rules';
import type { RowButton } from './board-rules';

/** 一个商品现在能做什么：只按后端给的 actions 显示。列表和详情共用 */
defineOptions({ name: 'ProductRowActions' });
const props = defineProps<{ row: Pick<BoardRow, 'actions' | 'owner' | 'pending' | 'title' | 'status'> }>();
const emit = defineEmits<{ act: [b: RowButton] }>();

const router = useRouter();
const buttons = computed(() => rowButtons(props.row));
const pendingTip = computed(() => {
  const p = props.row.pending;
  return p ? [p.requested_by_name && `${p.requested_by_name}发起`, leftText(p.expires_at), '点开去处理'].filter(Boolean).join('，') : '';
});
const pick = (key: string) => {
  const b = buttons.value.more.find((x) => x.key === key);
  if (b?.enabled) emit('act', b);
};
</script>

<template>
  <div class="pra" @click.stop>
    <button v-if="row.pending" type="button" class="pra__pending" :title="pendingTip" @click="router.push('/platform-manage/market-todo?tab=pending')">
      <ElTag type="warning">{{ requestActionName(row.pending.action) }}待审批</ElTag>
    </button>
    <ElButton v-for="b in buttons.main" :key="b.key" size="small" :type="b.danger ? 'danger' : b.key === 'submit' ? 'primary' : 'default'" plain @click="emit('act', b)">{{ b.label }}</ElButton>
    <ElDropdown v-if="buttons.more.length" trigger="click" @command="pick">
      <ElButton size="small" text :aria-label="`${row.title} 的更多操作`">更多</ElButton>
      <template #dropdown>
        <ElDropdownMenu>
          <ElDropdownItem v-for="b in buttons.more" :key="b.key" :command="b.key" :disabled="!b.enabled">
            <span>{{ b.label }}<small v-if="b.why" class="pra__why">{{ b.why }}</small></span>
          </ElDropdownItem>
        </ElDropdownMenu>
      </template>
    </ElDropdown>
    <span v-if="!row.pending && !buttons.main.length && !buttons.more.length" class="pra__none">—</span>
  </div>
</template>

<style scoped>
.pra {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  cursor: default;
}

.pra .el-button + .el-button {
  margin-left: 0;
}

.pra__pending {
  padding: 0;
  border: 0;
  background: none;
  cursor: pointer;
}

.pra__why {
  display: block;
  max-width: 240px;
  font-size: 12px;
  line-height: 1.5;
  white-space: normal;
}

.pra__none {
  color: var(--el-text-color-secondary);
}
</style>
