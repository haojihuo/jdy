<script setup lang="ts">
const groups = [
  {
    title: '数据集',
    items: [{ key: 'cube', label: 'CUBE 魔方应用' }],
  },
  {
    title: '数据源',
    items: [
      { key: 'file', label: '从文件' },
      { key: 'database', label: '从数据库' },
    ],
  },
];

defineProps<{
  activeKey?: string;
  /** 当前套餐不能新建外部数据源 */
  externalLocked?: boolean;
}>();

const emit = defineEmits<{
  (e: 'select', key: string): void;
}>();
</script>

<template>
  <div class="menu">
    <div v-for="group in groups" :key="group.title" class="menu__group">
      <h3 class="menu__group-title">{{ group.title }}</h3>
      <button
        v-for="item in group.items"
        :key="item.key"
        type="button"
        class="menu__item"
        :class="{ 'menu__item--active': activeKey === item.key }"
        @click="emit('select', item.key)"
      >
        {{ item.label }}
        <small v-if="externalLocked && item.key !== 'cube'" class="menu__lock">基础版起可用</small>
      </button>
    </div>
  </div>
</template>

<style scoped>
.menu {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.menu__group-title {
  margin: 0 0 10px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--df-text-tertiary);
}

.menu__item {
  display: block;
  width: 100%;
  margin-bottom: 6px;
  padding: 10px 12px;
  font-size: 13px;
  font-weight: 500;
  color: var(--df-text-primary);
  text-align: left;
  background: var(--df-bg-color);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-md);
  cursor: pointer;
  transition:
    border-color 0.15s ease,
    background 0.15s ease,
    color 0.15s ease,
    box-shadow 0.15s ease;
}

.menu__lock {
  display: block;
  margin-top: 2px;
  font-size: 11px;
  font-weight: 400;
  color: var(--df-text-tertiary);
}

.menu__item:last-child {
  margin-bottom: 0;
}

.menu__item:hover {
  border-color: var(--df-primary-color);
  color: var(--df-primary-color);
  background: var(--df-primary-soft);
}

.menu__item--active {
  border-color: var(--df-primary-color);
  color: var(--df-primary-color);
  background: var(--df-primary-soft-strong);
  box-shadow: var(--df-shadow-sm);
}
</style>
