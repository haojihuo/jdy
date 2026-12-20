<script setup lang="ts">
import { computed, ref } from 'vue';
import type { ExternalConnection } from '../../../api/connections';

const props = defineProps<{
  connections: ExternalConnection[];
  modelValue: number | null;
  loading?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', id: number | null): void;
  (e: 'edit', row: ExternalConnection): void;
  (e: 'delete', row: ExternalConnection): void;
}>();

const keyword = ref('');

const filtered = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  if (!kw) return props.connections;
  return props.connections.filter(
    (c) =>
      c.connection_name.toLowerCase().includes(kw) ||
      c.host.toLowerCase().includes(kw) ||
      (c.default_database || '').toLowerCase().includes(kw),
  );
});

function select(id: number): void {
  emit('update:modelValue', id);
}
</script>

<template>
  <div class="conn-select">
    <div class="conn-select__toolbar">
      <input v-model="keyword" type="search" class="search" placeholder="搜索连接..." />
    </div>
    <p v-if="loading" class="hint">连接加载中...</p>
    <ul v-else-if="filtered.length" class="cards">
      <li
        v-for="c in filtered"
        :key="c.id"
        class="card"
        :class="{ 'card--active': modelValue === c.id }"
        @click="select(c.id)"
      >
        <div class="card__title">{{ c.connection_name }}</div>
        <div class="card__meta">{{ c.host }}:{{ c.port }}</div>
        <div v-if="c.default_database" class="card__db">默认库：{{ c.default_database }}</div>
        <div class="card__actions" @click.stop>
          <button type="button" class="link" @click="emit('edit', c)">编辑</button>
          <button type="button" class="link danger" @click="emit('delete', c)">删除</button>
        </div>
      </li>
    </ul>
    <p v-else class="hint">暂无数据库连接，请先新建。</p>
  </div>
</template>

<style scoped>
.conn-select {
  min-width: 0;
  overflow: hidden;
}
.conn-select__toolbar {
  margin-bottom: 10px;
}
.search {
  width: 100%;
  height: 34px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
  box-sizing: border-box;
}
.cards {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.card {
  padding: 10px 12px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  cursor: pointer;
  background: #fff;
  min-width: 0;
  overflow: hidden;
}
.card__title,
.card__meta,
.card__db {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.card--active {
  border-color: #1677ff;
  background: #eff6ff;
}
.card__title {
  font-weight: 600;
  font-size: 14px;
  color: #0f172a;
}
.card__meta,
.card__db {
  margin-top: 4px;
  font-size: 12px;
  color: #64748b;
}
.card__actions {
  margin-top: 8px;
  display: flex;
  gap: 10px;
}
.link {
  border: none;
  background: none;
  padding: 0;
  font-size: 12px;
  color: #1677ff;
  cursor: pointer;
}
.link.danger {
  color: #dc2626;
}
.hint {
  margin: 0;
  font-size: 13px;
  color: #64748b;
}
</style>
