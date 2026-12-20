<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import type { CleanFilters, FilterGroupNode, FilterTreeChild } from '../../../types/cleanNode';
import { newFilterCondition, newFilterGroupShell } from '../../../utils/filterTree';
import FilterCondition from './FilterCondition.vue';
import type { FilterFieldOption } from './FilterCondition.vue';
import FilterGroupRecursive from './FilterGroup.vue';

const props = defineProps<{
  /** 条件组：根或子组均为 { logic, children } */
  modelValue: CleanFilters;
  fieldOptions: FilterFieldOption[];
  depth: number;
}>();

const emit = defineEmits<{
  'update:modelValue': [v: CleanFilters];
}>();

const addMenuOpen = ref(false);
const rootEl = ref<HTMLElement | null>(null);

const depthClass = computed(() => {
  const d = Math.min(props.depth, 5);
  return `filter-group--d${d}`;
});

function closeAddMenu(): void {
  addMenuOpen.value = false;
}

function onDocPointerDown(ev: PointerEvent): void {
  if (!addMenuOpen.value || !rootEl.value) return;
  const t = ev.target as Node;
  if (!rootEl.value.contains(t)) closeAddMenu();
}

onMounted(() => {
  document.addEventListener('pointerdown', onDocPointerDown, true);
});
onUnmounted(() => {
  document.removeEventListener('pointerdown', onDocPointerDown, true);
});

function setLogic(logic: 'AND' | 'OR'): void {
  emit('update:modelValue', { ...props.modelValue, logic });
}

function setChildren(next: FilterTreeChild[]): void {
  const safe = next.length > 0 ? next : [newFilterCondition()];
  emit('update:modelValue', { ...props.modelValue, children: safe });
}

function updateChild(i: number, ch: FilterTreeChild): void {
  const list = [...props.modelValue.children];
  list[i] = ch;
  setChildren(list);
}

function removeAt(i: number): void {
  const list = props.modelValue.children.filter((_, j) => j !== i);
  setChildren(list);
}

function addSiblingCondition(): void {
  closeAddMenu();
  setChildren([...props.modelValue.children, newFilterCondition()]);
}

function addChildGroup(): void {
  closeAddMenu();
  setChildren([...props.modelValue.children, newFilterGroupShell()]);
}

function toggleAddMenu(): void {
  addMenuOpen.value = !addMenuOpen.value;
}
</script>

<template>
  <div ref="rootEl" class="filter-group" :class="depthClass">
    <div class="filter-group__layout">
      <!-- 左侧：逻辑轨 + 竖线 -->
      <aside class="filter-group__rail" aria-hidden="true">
        <div class="filter-group__rail-line filter-group__rail-line--up" />
        <div class="filter-group__logic-wrap">
          <select
            class="filter-group__logic"
            :value="modelValue.logic"
            title="组内关系"
            @change="setLogic(($event.target as HTMLSelectElement).value as 'AND' | 'OR')"
          >
            <option value="AND">且 (AND)</option>
            <option value="OR">或 (OR)</option>
          </select>
        </div>
        <div class="filter-group__rail-line filter-group__rail-line--down" />
      </aside>

      <div class="filter-group__main">
        <div class="filter-group__head">
          <span class="filter-group__head-title">{{ depth === 0 ? '条件列表' : '子条件组' }}</span>
        </div>

        <div class="filter-group__body">
          <template v-for="(child, i) in modelValue.children" :key="child.id ?? `${depth}-${i}`">
            <div class="filter-group__row-wrap">
              <span class="filter-group__row-dot" aria-hidden="true" />
              <FilterCondition
                v-if="child.type !== 'group'"
                :model-value="child"
                :field-options="fieldOptions"
                @update:model-value="(v) => updateChild(i, v)"
                @remove="removeAt(i)"
              />
              <div v-else class="filter-group__nest">
                <FilterGroupRecursive
                  :model-value="{ logic: child.logic, children: child.children }"
                  :field-options="fieldOptions"
                  :depth="depth + 1"
                  @update:model-value="
                    (b) =>
                      updateChild(i, {
                        type: 'group',
                        id: child.id,
                        logic: b.logic,
                        children: b.children,
                      } as FilterGroupNode)
                  "
                />
                <button
                  type="button"
                  class="filter-group__rm-nest"
                  title="删除子组"
                  @click="removeAt(i)"
                >
                  <svg class="filter-group__svg" viewBox="0 0 24 24" aria-hidden="true">
                    <path
                      fill="currentColor"
                      d="M9 3h6a1 1 0 0 1 1 1v1h5v2H3V5h5V4a1 1 0 0 1 1-1zm-1 6h2v9H8V9zm4 0h2v9h-2V9zm4 0h2v9h-2V9zM7 8h10l-1 12H8L7 8z"
                    />
                  </svg>
                </button>
              </div>
            </div>
          </template>

          <div class="filter-group__add">
            <button type="button" class="filter-group__add-btn" @click="toggleAddMenu">
              <svg
                class="filter-group__svg filter-group__svg--sm"
                viewBox="0 0 24 24"
                aria-hidden="true"
              >
                <path fill="currentColor" d="M11 5h2v6h6v2h-6v6h-2v-6H5v-2h6V5z" />
              </svg>
              添加
            </button>
            <Transition name="filter-menu">
              <div v-if="addMenuOpen" class="filter-group__menu" role="menu">
                <button
                  type="button"
                  class="filter-group__menu-item"
                  role="menuitem"
                  @click="addSiblingCondition"
                >
                  同层级条件
                </button>
                <button
                  type="button"
                  class="filter-group__menu-item"
                  role="menuitem"
                  @click="addChildGroup"
                >
                  子级条件组
                </button>
              </div>
            </Transition>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.filter-group {
  --rail: #d8dee9;
  --rail-dot: #94a3b8;
  border-radius: 12px;
  padding: 2px;
  margin-bottom: 12px;
  background: linear-gradient(145deg, #f8fafc 0%, #f1f5f9 100%);
  box-shadow:
    inset 0 1px 0 rgba(255, 255, 255, 0.75),
    0 1px 3px rgba(15, 23, 42, 0.06);
}
.filter-group--d1 {
  background: linear-gradient(145deg, #f1f5f9 0%, #e8edf4 100%);
}
.filter-group--d2 {
  background: linear-gradient(145deg, #eef2f7 0%, #e2e8f0 100%);
}
.filter-group--d3,
.filter-group--d4,
.filter-group--d5 {
  background: linear-gradient(145deg, #ecf0f6 0%, #e2e8f0 100%);
}

.filter-group__layout {
  display: flex;
  align-items: stretch;
  gap: 0;
  min-height: 0;
}

.filter-group__rail {
  flex: 0 0 52px;
  display: flex;
  flex-direction: column;
  align-items: center;
  position: relative;
  padding: 12px 0 12px 8px;
}

.filter-group__rail-line {
  flex: 1 1 12px;
  width: 2px;
  min-height: 8px;
  background: var(--rail);
  border-radius: 2px;
}
.filter-group__rail-line--up {
  flex: 0 0 10px;
  margin-bottom: 6px;
}
.filter-group__rail-line--down {
  flex: 1 1 24px;
  margin-top: 6px;
  min-height: 16px;
}

.filter-group__logic-wrap {
  flex-shrink: 0;
  z-index: 1;
  filter: drop-shadow(0 1px 2px rgba(15, 23, 42, 0.08));
}
.filter-group__logic {
  appearance: none;
  padding: 6px 26px 6px 10px;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background-color: #fff;
  background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2394a3b8' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");
  background-repeat: no-repeat;
  background-position: right 8px center;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
  cursor: pointer;
  min-width: 88px;
}
.filter-group__logic:hover {
  border-color: #94a3b8;
}

.filter-group__main {
  flex: 1;
  min-width: 0;
  padding: 10px 14px 12px 4px;
}
.filter-group__head {
  margin-bottom: 8px;
}
.filter-group__head-title {
  font-size: 11px;
  font-weight: 600;
  color: #64748b;
  text-transform: uppercase;
  letter-spacing: 0.06em;
}

.filter-group__body {
  position: relative;
}

.filter-group__row-wrap {
  position: relative;
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding-left: 4px;
  margin-bottom: 2px;
}
.filter-group__row-dot {
  flex: 0 0 8px;
  width: 8px;
  height: 8px;
  margin-top: 18px;
  border-radius: 50%;
  background: #fff;
  border: 2px solid var(--rail-dot);
  box-shadow: 0 0 0 2px #f1f5f9;
  z-index: 1;
}
.filter-group__row-wrap::before {
  content: '';
  position: absolute;
  left: 7px;
  top: 0;
  bottom: -2px;
  width: 2px;
  background: var(--rail);
  border-radius: 1px;
  opacity: 0.85;
}
.filter-group__row-wrap:last-of-type::before {
  bottom: 50%;
}

.filter-group__nest {
  position: relative;
  flex: 1;
  min-width: 0;
  padding-right: 40px;
}

.filter-group__rm-nest {
  position: absolute;
  right: 4px;
  top: 10px;
  width: 32px;
  height: 32px;
  border: none;
  border-radius: 8px;
  background: transparent;
  cursor: pointer;
  color: #94a3b8;
  display: flex;
  align-items: center;
  justify-content: center;
  transition:
    background 0.15s,
    color 0.15s;
}
.filter-group__rm-nest:hover {
  color: #dc2626;
  background: #fef2f2;
}
.filter-group__svg {
  width: 18px;
  height: 18px;
  display: block;
}
.filter-group__svg--sm {
  width: 14px;
  height: 14px;
}

.filter-group__add {
  position: relative;
  margin-top: 10px;
  padding-left: 18px;
}
.filter-group__add-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 14px;
  border-radius: 10px;
  border: 1px dashed #94a3b8;
  background: #fff;
  cursor: pointer;
  color: #475569;
  font-size: 13px;
  font-weight: 500;
  transition:
    border-color 0.15s,
    background 0.15s,
    color 0.15s;
}
.filter-group__add-btn:hover {
  border-color: #3b82f6;
  color: #2563eb;
  background: #eff6ff;
}

.filter-group__menu {
  position: absolute;
  left: 18px;
  top: calc(100% + 6px);
  z-index: 40;
  min-width: 176px;
  padding: 6px;
  background: #fff;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  box-shadow: 0 12px 32px rgba(15, 23, 42, 0.14);
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.filter-group__menu-item {
  border: none;
  background: transparent;
  text-align: left;
  padding: 10px 12px;
  font-size: 13px;
  color: #334155;
  border-radius: 8px;
  cursor: pointer;
  transition: background 0.12s;
}
.filter-group__menu-item:hover {
  background: #f1f5f9;
  color: #0f172a;
}

.filter-menu-enter-active,
.filter-menu-leave-active {
  transition:
    opacity 0.12s ease,
    transform 0.12s ease;
}
.filter-menu-enter-from,
.filter-menu-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}
</style>
