<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import type { OpsModule } from '@/service/api/ops-config';
import { KIND_TEXT, internalLink, keyTag, keyText, probeTag, probeText } from './ops-config-view';

/**
 * 平台后台 W4：一个模块的详情（依赖键、健康探针、结论、操作、去配置）。总览页展开行和各通道页共用。
 * 只渲染接口给的字段；密钥项只显示「已配置 / 未配置」。所有操作按钮本期都是只读提示（D6：第一波不做写操作）。
 */
defineOptions({ name: 'OpsModuleDetail' });

const props = defineProps<{ module: OpsModule }>();

const link = computed(() => internalLink(props.module.configure.link));
</script>

<template>
  <div class="ops-module-detail">
    <div v-if="module.messages.length" class="mb-2">
      <div v-for="(m, i) in module.messages" :key="i" class="text-13px leading-22px">
        <ElTag size="small" :type="m.level === 'red' ? 'danger' : 'warning'" class="mr-2">{{ m.level === 'red' ? '红' : '黄' }}</ElTag>
        <span>{{ m.text }}</span>
      </div>
    </div>
    <div v-if="module.note" class="mb-2 text-12px text-[var(--el-text-color-secondary)]">{{ module.note }}</div>

    <ElTable v-if="module.keys.length" :data="module.keys" size="small" class="mb-2" :border="false">
      <ElTableColumn label="依赖 / 开关" min-width="160">
        <template #default="{ row }">{{ row.label }}</template>
      </ElTableColumn>
      <ElTableColumn label="配置键" min-width="220">
        <template #default="{ row }">
          <code class="text-12px">{{ row.src }}:{{ row.key }}</code>
          <ElTag v-if="row.secret" size="small" type="info" effect="plain" class="ml-1">密钥</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="当前" min-width="200">
        <template #default="{ row }">
          <ElTag size="small" :type="keyTag(row)">{{ keyText(row) }}</ElTag>
          <span v-if="row.masked" class="ml-1 text-12px text-[var(--el-text-color-secondary)]">（已脱敏）</span>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElTable v-if="module.probes.length" :data="module.probes" size="small" class="mb-2" :border="false">
      <ElTableColumn label="健康检查" min-width="160">
        <template #default="{ row }">{{ row.label }}</template>
      </ElTableColumn>
      <ElTableColumn label="结果" min-width="260">
        <template #default="{ row }">
          <ElTag size="small" :type="probeTag(row)">{{ row.ok === null ? '未探测' : row.ok ? '正常' : '异常' }}</ElTag>
          <span class="ml-2 text-12px">{{ probeText(row) }}</span>
        </template>
      </ElTableColumn>
    </ElTable>

    <div v-if="module.actions.length" class="mb-2 flex flex-wrap gap-2">
      <ElTooltip v-for="a in module.actions" :key="a.id" :content="a.reason || '本期不提供'" placement="top">
        <span>
          <ElButton size="small" disabled>{{ a.label }}</ElButton>
        </span>
      </ElTooltip>
    </div>

    <div class="text-12px leading-20px text-[var(--el-text-color-regular)]">
      <span class="mr-2 text-[var(--el-text-color-secondary)]">{{ KIND_TEXT[module.kind] }}</span>
      <span v-if="module.configure.how">去配置：{{ module.configure.how }}</span>
      <code v-if="module.configure.script" class="ml-1">{{ module.configure.script }}</code>
      <RouterLink v-if="link" :to="link" class="ml-2 text-[var(--el-color-primary)]">打开配置页 →</RouterLink>
    </div>
  </div>
</template>
