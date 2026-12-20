<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import {
  ElButton,
  ElCollapse,
  ElCollapseItem,
  ElDrawer,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { fetchDelegationDataChanges, rollbackDelegationDataChanges } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { fmtTime } from '@/components/delegation/delegation-dict';

/**
 * 数据变更账本（数据维护委托）：按批次分组，可按「单条 / 某批 / 整张委托」回滚。
 * 回滚 = 后端按前镜像逆序回放；记录在委托之后又被别人改过的会跳过并列出，不覆盖（P5 §3.6）。
 */
defineOptions({ name: 'DelegationDataChanges' });

const props = defineProps<{ id: number; canRollback: boolean }>();
const { handlePartnerError } = usePartnerError();

const rows = ref<Api.PartnerDelegation.DataChange[]>([]);
const total = ref(0);
const truncated = ref(false);
const loading = ref(false);
const working = ref(false);
const selected = ref<number[]>([]);
const diffRow = ref<Api.PartnerDelegation.DataChange | null>(null);

const OP: Record<string, { label: string; type: 'success' | 'warning' | 'danger' }> = {
  create: { label: '新增', type: 'success' },
  update: { label: '修改', type: 'warning' },
  delete: { label: '删除', type: 'danger' },
};

const batches = computed(() => {
  const map = new Map<string, Api.PartnerDelegation.DataChange[]>();
  for (const r of rows.value) {
    const k = r.batch_id || `single-${r.id}`;
    if (!map.has(k)) map.set(k, []);
    map.get(k)!.push(r);
  }
  return [...map.entries()].map(([key, items]) => ({ key, items, isBatch: !key.startsWith('single-') }));
});

const diffFields = computed(() => {
  const r = diffRow.value;
  if (!r) return [];
  const keys = new Set([...Object.keys(r.before ?? {}), ...Object.keys(r.after ?? {})]);
  return [...keys].map((k) => {
    const b = r.before?.[k];
    const a = r.after?.[k];
    return { key: k, before: show(b), after: show(a), changed: JSON.stringify(b) !== JSON.stringify(a) };
  });
});

function show(v: unknown): string {
  if (v === null || v === undefined) return '—';
  return typeof v === 'object' ? JSON.stringify(v) : String(v);
}

async function load() {
  loading.value = true;
  try {
    // 逐页取全（原来只取第一页 20 条，审核 / 回滚时看不全，R3 P2）
    const list = await fetchDelegationDataChanges(props.id);
    rows.value = [...list];
    total.value = list.total;
    truncated.value = list.truncated;
  } catch (e) {
    handlePartnerError(e, '数据变更加载失败');
  } finally {
    loading.value = false;
  }
}

async function rollback(body: { ids?: number[]; batch_id?: string; all?: boolean }, what: string) {
  try {
    await ElMessageBox.confirm(
      `确定回滚${what}？系统按变更前的内容逆序恢复；之后又被别人改过的记录会跳过，不会覆盖。`,
      '回滚数据变更',
      { type: 'warning', confirmButtonText: '回滚', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  working.value = true;
  try {
    const r = await rollbackDelegationDataChanges(props.id, body);
    const extra = [r.skipped.length ? `跳过 ${r.skipped.length} 条（之后被改过）` : '', r.failed.length ? `失败 ${r.failed.length} 条` : '']
      .filter(Boolean)
      .join('，');
    (r.failed.length ? ElMessage.warning : ElMessage.success)(`已回滚 ${r.ok} 条${extra ? `；${extra}` : ''}`);
    selected.value = [];
    await load();
  } catch (e) {
    handlePartnerError(e, '回滚失败');
  } finally {
    working.value = false;
  }
}

watch(() => props.id, load);
onMounted(load);
</script>

<template>
  <div v-loading="loading">
    <div class="mb-10px flex items-center gap-8px">
      <ElButton size="small" @click="load">刷新</ElButton>
      <template v-if="canRollback">
        <ElButton size="small" type="warning" :disabled="!selected.length" :loading="working" @click="rollback({ ids: selected }, `选中的 ${selected.length} 条`)">
          回滚选中
        </ElButton>
        <ElButton size="small" type="danger" plain :disabled="!rows.length" :loading="working" @click="rollback({ all: true }, '整张委托的全部变更')">
          回滚全部
        </ElButton>
      </template>
      <span class="text-12px text-#909399">删除一律为软删，可恢复；回滚只回数据，不影响结构</span>
      <span v-if="total" class="ml-auto text-12px text-#909399">共 {{ total }} 条</span>
    </div>
    <div v-if="truncated" class="mb-8px text-12px text-#e6a23c">
      变更较多，这里只显示最近 {{ rows.length }} 条；「回滚全部」仍按完整账本处理。
    </div>
    <ElEmpty v-if="!rows.length && !loading" description="还没有数据变更" :image-size="60" />
    <ElCollapse v-else>
      <ElCollapseItem v-for="b in batches" :key="b.key" :name="b.key">
        <template #title>
          <span class="mr-8px">{{ b.isBatch ? `批次 ${b.key}` : `单条 #${b.items[0].id}` }}</span>
          <span class="text-12px text-#909399">{{ b.items.length }} 条 · {{ fmtTime(b.items[0].created_at) }} · {{ b.items[0].user_name || `#${b.items[0].user_id}` }}</span>
          <ElButton
            v-if="canRollback && b.isBatch"
            link
            type="warning"
            size="small"
            class="ml-12px"
            :loading="working"
            @click.stop="rollback({ batch_id: b.key }, `批次 ${b.key}`)"
          >
            回滚本批
          </ElButton>
        </template>
        <ElTable :data="b.items" size="small" border @selection-change="(list: Api.PartnerDelegation.DataChange[]) => { selected = [...new Set([...selected.filter((id) => !b.items.some((x) => x.id === id)), ...list.map((x) => x.id)])]; }">
          <ElTableColumn v-if="canRollback" type="selection" width="40" :selectable="(r: Api.PartnerDelegation.DataChange) => !r.rolled_back_at" />
          <ElTableColumn label="操作" width="70">
            <template #default="{ row }">
              <ElTag size="small" :type="OP[row.op]?.type">{{ OP[row.op]?.label || row.op }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="位置" min-width="150">
            <template #default="{ row }">系统 #{{ row.system_id }} / 栏目 #{{ row.column_id }}</template>
          </ElTableColumn>
          <ElTableColumn label="记录" prop="instance_id" min-width="160" />
          <ElTableColumn label="时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="回滚" width="150">
            <template #default="{ row }">
              <span v-if="row.rolled_back_at" class="text-12px">{{ row.rollback_result || '已回滚' }} · {{ fmtTime(row.rolled_back_at) }}</span>
              <span v-else class="text-12px text-#909399">—</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="70">
            <template #default="{ row }">
              <ElButton link type="primary" size="small" @click="diffRow = row">前后对比</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElCollapseItem>
    </ElCollapse>

    <ElDrawer :model-value="Boolean(diffRow)" title="前后对比" size="560px" append-to-body @update:model-value="(v: boolean) => { if (!v) diffRow = null; }">
      <ElTable :data="diffFields" size="small" border>
        <ElTableColumn label="字段" prop="key" width="140" />
        <ElTableColumn label="变更前">
          <template #default="{ row }"><span :class="row.changed ? 'text-#f56c6c' : ''">{{ row.before }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="变更后">
          <template #default="{ row }"><span :class="row.changed ? 'text-#67c23a' : ''">{{ row.after }}</span></template>
        </ElTableColumn>
      </ElTable>
    </ElDrawer>
  </div>
</template>
