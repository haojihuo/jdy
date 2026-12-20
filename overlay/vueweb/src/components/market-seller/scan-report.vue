<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElEmpty, ElRadioButton, ElRadioGroup, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import { GATE_NAMES, QR_VIEW_SINGLE_FIX, hintOf, isQrViewSingleRef, refLabel } from './scan-hints';

/**
 * 扫描报告（伙伴「打包报告」、平台「审核工作台 · 机审」共用）。
 *
 *   <ScanReport :report="build.report" />                     数组
 *   <ScanReport :report="{ lint: [...], leak: [...] }" />     按闸门分组的对象
 *
 * 每条显示：级别、问题、定位（对象 + JSON 路径 / 文件）、怎么改。error 挡住上架，warning 进人审。
 * 「打印模板 qrConfigId 引用查看单条二维码」的包外引用单独置顶给出修复步骤（总控联调清单 MK → MF2）。
 */
defineOptions({ name: 'MarketScanReport' });

type Issue = Api.MarketPartner.ScanIssue;

const props = withDefaults(
  defineProps<{
    report?: Issue[] | Record<string, Issue[] | unknown> | null;
    /** 平台审核：显示命中值（伙伴端也显示，便于定位；值本来就是他自己的数据） */
    showValue?: boolean;
    maxHeight?: number | string;
  }>(),
  { report: null, showValue: true, maxHeight: 460 },
);

const GROUP_GATE: Record<string, string> = { lint: 'G1', leak: 'G2', pii: 'G3', content: 'G4', pack: 'PACK', export: 'PACK' };

const all = computed<(Issue & { _gate: string })[]>(() => {
  const r = props.report;
  if (!r) return [];
  const out: (Issue & { _gate: string })[] = [];
  const push = (list: unknown, groupGate?: string) => {
    if (!Array.isArray(list)) return;
    for (const raw of list) {
      if (!raw || typeof raw !== 'object') continue;
      const it = raw as Issue;
      const gate = String(it.gate ?? groupGate ?? hintOf(it.code)?.gate ?? 'PACK');
      out.push({ ...it, level: String(it.level ?? 'warning').toLowerCase(), _gate: gate });
    }
  };
  if (Array.isArray(r)) push(r);
  else {
    const obj = r as Record<string, unknown>;
    if (Array.isArray(obj.items)) push(obj.items);
    for (const [k, v] of Object.entries(obj)) {
      if (k === 'items') continue;
      push(v, GROUP_GATE[k] ?? (k.toUpperCase().startsWith('G') ? k.toUpperCase() : undefined));
    }
  }
  const rank: Record<string, number> = { error: 0, warning: 1, info: 2 };
  return out.sort((a, b) => (rank[a.level] ?? 3) - (rank[b.level] ?? 3));
});

const level = ref<'all' | 'error' | 'warning'>('all');
const rows = computed(() => (level.value === 'all' ? all.value : all.value.filter((i) => i.level === level.value)));
const errorCount = computed(() => all.value.filter((i) => i.level === 'error').length);
const warnCount = computed(() => all.value.filter((i) => i.level === 'warning').length);

const qrRefs = computed(() => all.value.filter((i) => isQrViewSingleRef(i)));

const gateSummary = computed(() => {
  const map = new Map<string, { errors: number; warnings: number }>();
  for (const i of all.value) {
    const g = map.get(i._gate) ?? { errors: 0, warnings: 0 };
    if (i.level === 'error') g.errors += 1;
    else if (i.level === 'warning') g.warnings += 1;
    map.set(i._gate, g);
  }
  return [...map.entries()].map(([gate, v]) => ({ gate, name: GATE_NAMES[gate] ?? gate, ...v }));
});

function locate(i: Issue): string {
  const parts = [refLabel(i.ref), i.file, i.path].filter(Boolean);
  return parts.join(' · ') || '—';
}

function fixOf(i: Issue): string {
  if (isQrViewSingleRef(i)) return '见上方「打印模板引用了查看单条二维码」的修复步骤';
  return hintOf(i.code)?.fix ?? '';
}
</script>

<template>
  <div class="scan-report">
    <ElEmpty v-if="!all.length" description="没有发现问题" :image-size="72" />
    <template v-else>
      <div class="scan-report__bar">
        <div class="scan-report__gates">
          <span v-for="g in gateSummary" :key="g.gate" class="scan-report__gate" :class="{ 'is-bad': g.errors }">
            {{ g.name }}
            <b v-if="g.errors">{{ g.errors }} 阻断</b>
            <i v-if="g.warnings">{{ g.warnings }} 提示</i>
          </span>
        </div>
        <ElRadioGroup v-model="level" size="small">
          <ElRadioButton value="all">全部 {{ all.length }}</ElRadioButton>
          <ElRadioButton value="error">阻断 {{ errorCount }}</ElRadioButton>
          <ElRadioButton value="warning">提示 {{ warnCount }}</ElRadioButton>
        </ElRadioGroup>
      </div>

      <ElAlert v-if="qrRefs.length" type="error" :closable="false" show-icon class="scan-report__qr">
        <template #title>打印模板引用了「查看单条」二维码，导出失败（{{ qrRefs.length }} 处）</template>
        <div class="scan-report__qr-body">
          <p v-for="line in QR_VIEW_SINGLE_FIX.split('\n')" :key="line">{{ line }}</p>
          <p class="scan-report__qr-where">
            涉及：
            <span v-for="(q, idx) in qrRefs" :key="idx">{{ refLabel(q.ref) || q.path }}{{ idx < qrRefs.length - 1 ? '、' : '' }}</span>
          </p>
        </div>
      </ElAlert>

      <ElTable :data="rows" size="small" :max-height="maxHeight" border>
        <ElTableColumn label="级别" width="76">
          <template #default="{ row }">
            <ElTag v-if="row.level === 'error'" type="danger" size="small">阻断</ElTag>
            <ElTag v-else-if="row.level === 'warning'" type="warning" size="small">提示</ElTag>
            <ElTag v-else type="info" size="small">信息</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="问题" min-width="220">
          <template #default="{ row }">
            <div class="scan-report__title">{{ hintOf(row.code)?.name ?? row.code }}</div>
            <div class="scan-report__msg">{{ row.msg || row.what || '' }}</div>
            <code class="scan-report__code">{{ row.code }}</code>
          </template>
        </ElTableColumn>
        <ElTableColumn label="定位" min-width="200">
          <template #default="{ row }">
            <ElTooltip :content="locate(row)" placement="top" :show-after="400">
              <span class="scan-report__loc">{{ locate(row) }}</span>
            </ElTooltip>
            <div v-if="showValue && row.value" class="scan-report__value">命中：{{ row.value }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="怎么改" min-width="240">
          <template #default="{ row }">
            <span class="scan-report__fix" :class="{ 'is-qr': isQrViewSingleRef(row) }">{{ fixOf(row) || '—' }}</span>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>
  </div>
</template>

<style scoped lang="scss">
.scan-report {
  display: flex;
  flex-direction: column;
  gap: 10px;

  &__bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  &__gates {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  &__gate {
    padding: 2px 10px;
    border-radius: 999px;
    font-size: 12px;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-regular);

    b {
      margin-left: 4px;
      color: var(--el-color-danger);
      font-weight: 600;
    }

    i {
      margin-left: 4px;
      font-style: normal;
      color: var(--el-color-warning);
    }

    &.is-bad {
      background: var(--el-color-danger-light-9);
    }
  }

  &__qr-body p {
    margin: 2px 0;
    line-height: 1.6;
  }

  &__qr-where {
    color: var(--el-text-color-secondary);
  }

  &__title {
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__msg {
    font-size: 12px;
    color: var(--el-text-color-regular);
  }

  &__code {
    font-size: 11px;
    color: var(--el-text-color-placeholder);
  }

  &__loc {
    display: inline-block;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-family: var(--el-font-family-monospace, monospace);
    font-size: 12px;
  }

  &__value {
    font-size: 12px;
    color: var(--el-color-danger);
    word-break: break-all;
  }

  &__fix {
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-regular);

    &.is-qr {
      color: var(--el-color-danger);
    }
  }
}
</style>
