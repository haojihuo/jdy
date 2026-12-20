<template>
  <PgPage title="示例">
    <PgGrid :cols="2">
      <PgStat label="总数" :value="total" />
      <PgCard title="列表">
        <div v-for="row in items" :key="row._id" class="line" @click="pick(row)">{{ sdk.text(row.location) }}</div>
      </PgCard>
    </PgGrid>
  </PgPage>
</template>

<script setup>
import { computed, ref } from 'vue';
import { sdk, useQuery } from 'page-sdk';

const keyword = ref('');
const { items, total } = useQuery('hazards', () => ({ keyword: keyword.value }));
const picked = ref(null);
const count = computed(() => items.value.length);

function pick(row) {
  picked.value = row;
  sdk.toast(`选了 ${count.value} 条里的一条`);
}
</script>

<style scoped>
.line {
  padding: 4px 0;
  color: var(--pg-text);
}
</style>
