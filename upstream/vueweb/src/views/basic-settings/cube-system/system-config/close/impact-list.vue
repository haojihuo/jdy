<script setup lang="ts">
import type { ImpactRow } from './system-close-model';

defineOptions({ name: 'SystemImpactList' });

defineProps<{ title: string; rows: ImpactRow[] }>();
</script>

<template>
  <section v-if="rows.length" class="mt-12px">
    <p class="m-0 text-14px font-600">{{ title }}</p>
    <ul class="m-0 mt-6px pl-18px text-13px leading-22px">
      <li v-for="row in rows" :key="row.key" class="[overflow-wrap:anywhere]">
        {{ row.label }}：
        <span v-if="row.count === null" class="text-[var(--el-color-warning)]">暂时查不到，请自行确认</span>
        <template v-else>
          <b>{{ row.count }}</b>
          <span v-if="row.items.length" class="text-[var(--el-text-color-secondary)]">
            （{{ row.items.join('、') }}{{ row.count > row.items.length ? ' 等' : '' }}）
          </span>
        </template>
      </li>
    </ul>
  </section>
</template>
