<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { InfoFilled, Search } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { fetchCategories, fetchCustomers } from './api';
import type { CustomerCategory, CustomerItem, SelectedCustomer } from './types';

defineOptions({ name: 'CustomerSelector' });

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    readonly?: boolean;
    initialSelected?: SelectedCustomer[];
  }>(),
  { readonly: false, initialSelected: () => [] },
);

const emit = defineEmits<{
  confirm: [selected: SelectedCustomer[]];
}>();

const categories = ref<CustomerCategory[]>([]);
const activeKey = ref('all');
const keyword = ref('');
const listLoading = ref(false);
const categoryLoading = ref(false);
const items = ref<CustomerItem[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(20);
const selectedMap = ref<Map<number, CustomerItem>>(new Map());

const isReadonlyAll = computed(() => props.readonly && props.initialSelected.length === 0);

function activePlanId() {
  const cat = categories.value.find((c) => c.key === activeKey.value);
  return cat ? cat.planId : null;
}

async function loadCategories() {
  categoryLoading.value = true;
  try {
    categories.value = await fetchCategories();
  } catch {
    ElMessage.error('获取客户分类失败');
  } finally {
    categoryLoading.value = false;
  }
}

async function loadList() {
  listLoading.value = true;
  try {
    const res = await fetchCustomers({
      planId: activePlanId(),
      keyword: keyword.value.trim(),
      page: page.value,
      limit: pageSize.value,
    });
    items.value = res.items;
    total.value = res.total;
  } catch {
    ElMessage.error('获取企业列表失败');
  } finally {
    listLoading.value = false;
  }
}

function handleCategoryClick(key: string) {
  if (activeKey.value === key) return;
  activeKey.value = key;
  page.value = 1;
  loadList();
}

function handleSearch() {
  page.value = 1;
  loadList();
}

function handlePageChange(p: number) {
  page.value = p;
  loadList();
}

function handleSizeChange(size: number) {
  pageSize.value = size;
  page.value = 1;
  loadList();
}

function isSelected(item: CustomerItem) {
  if (isReadonlyAll.value) return true;
  return selectedMap.value.has(item.companyId);
}

function toggleSelect(item: CustomerItem) {
  if (props.readonly) return;
  const map = new Map(selectedMap.value);
  if (map.has(item.companyId)) {
    map.delete(item.companyId);
  } else {
    map.set(item.companyId, item);
  }
  selectedMap.value = map;
}

function isAllSelected() {
  if (isReadonlyAll.value) return true;
  return items.value.length > 0 && items.value.every((i) => selectedMap.value.has(i.companyId));
}

function toggleSelectAll(checked: boolean) {
  if (props.readonly) return;
  const map = new Map(selectedMap.value);
  if (checked) {
    items.value.forEach((i) => map.set(i.companyId, i));
  } else {
    items.value.forEach((i) => map.delete(i.companyId));
  }
  selectedMap.value = map;
}

function handleConfirm() {
  if (props.readonly) {
    visible.value = false;
    return;
  }
  const result: SelectedCustomer[] = [];
  selectedMap.value.forEach((item) => {
    result.push({ id: String(item.companyId), name: item.companyName });
  });
  emit('confirm', result);
  visible.value = false;
}

watch(visible, (val) => {
  if (val) {
    activeKey.value = 'all';
    keyword.value = '';
    page.value = 1;

    if (props.readonly && props.initialSelected.length === 0) {
      selectedMap.value = new Map();
    } else {
      const map = new Map<number, CustomerItem>();
      props.initialSelected.forEach((s) => {
        const numId = Number(s.id);
        map.set(numId, {
          companyId: numId,
          companyName: s.name,
          planName: null,
          certificationStatus: '',
          adminCount: 0,
          employeeCount: 0,
        });
      });
      selectedMap.value = map;
    }

    loadCategories();
    nextTick(() => loadList());
  }
});
</script>

<template>
  <StandardDialog v-model="visible" title="选择企业" width="900px" :show-fullscreen="false">
    <div v-if="readonly" class="customer-selector__readonly-banner">
      <ElIcon class="customer-selector__readonly-banner-icon"><InfoFilled /></ElIcon>
      <div v-if="isReadonlyAll">
        <div class="customer-selector__readonly-banner-title">当前选择范围：全部企业</div>
        <div class="customer-selector__readonly-banner-desc">
          系统将自动包含全部企业，无需逐个选择。
        </div>
      </div>
      <div v-else>
        <div class="customer-selector__readonly-banner-title">
          当前选择范围：指定企业（{{ selectedMap.size }}家）
        </div>
        <div class="customer-selector__readonly-banner-desc">
          以下勾选的企业为该任务的接收范围。
        </div>
      </div>
    </div>

    <div class="customer-selector">
      <div class="customer-selector__sidebar">
        <div class="customer-selector__sidebar-title">客户类型</div>
        <div v-if="categoryLoading" class="customer-selector__sidebar-loading">加载中...</div>
        <ul v-else class="customer-selector__category-list">
          <li
            v-for="cat in categories"
            :key="cat.key"
            class="customer-selector__category-item"
            :class="{ 'is-active': activeKey === cat.key }"
            @click="handleCategoryClick(cat.key)"
          >
            <span class="customer-selector__category-label">{{ cat.label }}</span>
            <span class="customer-selector__category-count">{{ cat.count }}</span>
          </li>
        </ul>
      </div>

      <div class="customer-selector__main">
        <div class="customer-selector__toolbar">
          <ElInput
            v-model="keyword"
            placeholder="搜索企业名称"
            :prefix-icon="Search"
            clearable
            style="width: 240px"
            @keyup.enter="handleSearch"
            @clear="handleSearch"
          />
          <label class="customer-selector__select-all">
            <ElCheckbox
              :model-value="isAllSelected()"
              :indeterminate="!readonly && selectedMap.size > 0 && !isAllSelected()"
              :disabled="readonly"
              @change="toggleSelectAll($event as boolean)"
            />
            <span>全选企业</span>
          </label>
        </div>

        <ElTable v-loading="listLoading" :data="items" border style="width: 100%" height="400">
          <ElTableColumn width="50" align="center">
            <template #header>
              <ElCheckbox
                :model-value="isAllSelected()"
                :indeterminate="!readonly && selectedMap.size > 0 && !isAllSelected()"
                :disabled="readonly"
                @change="toggleSelectAll($event as boolean)"
              />
            </template>
            <template #default="{ row }">
              <ElCheckbox
                :model-value="isSelected(row)"
                :disabled="readonly"
                @change="toggleSelect(row)"
              />
            </template>
          </ElTableColumn>
          <ElTableColumn
            prop="companyName"
            label="企业名称"
            min-width="200"
            show-overflow-tooltip
          />
          <ElTableColumn prop="planName" label="当前套餐" width="120" show-overflow-tooltip>
            <template #default="{ row }">
              {{ row.planName || '-' }}
            </template>
          </ElTableColumn>
          <ElTableColumn prop="certificationStatus" label="认证状态" width="100" align="center">
            <template #default="{ row }">
              <ElTag v-if="row.certificationStatus === 'verified'" type="success" size="small">
                已认证
              </ElTag>
              <ElTag v-else size="small">未认证</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="人数" width="100" align="center">
            <template #default="{ row }">
              {{ row.adminCount + row.employeeCount }}
            </template>
          </ElTableColumn>
        </ElTable>

        <div class="customer-selector__pagination">
          <ElPagination
            v-model:current-page="page"
            v-model:page-size="pageSize"
            :total="total"
            :page-sizes="[20, 50, 100]"
            layout="total, sizes, prev, pager, next"
            @current-change="handlePageChange"
            @size-change="handleSizeChange"
          />
        </div>
      </div>
    </div>

    <template #footer>
      <div class="customer-selector__footer">
        <span v-if="isReadonlyAll" class="customer-selector__footer-info">
          已选择：全部企业（共{{ total }}家）
        </span>
        <span v-else-if="readonly" class="customer-selector__footer-info">
          已选择：指定企业（{{ selectedMap.size }}家）
        </span>
        <span v-else class="customer-selector__footer-info">
          已选 {{ selectedMap.size }} 家企业
        </span>
        <div class="customer-selector__footer-actions">
          <ElButton @click="visible = false">取消</ElButton>
          <ElButton
            type="primary"
            :disabled="!readonly && selectedMap.size === 0"
            @click="handleConfirm"
          >
            确定
          </ElButton>
        </div>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.customer-selector__readonly-banner {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 14px;
  margin-bottom: 12px;
  background: #eff6ff;
  border: 1px solid #bfdbfe;
  border-radius: 6px;
  color: #1e40af;
}

.customer-selector__readonly-banner-icon {
  flex-shrink: 0;
  margin-top: 2px;
  font-size: 16px;
  color: var(--el-color-primary);
}

.customer-selector__readonly-banner-title {
  font-size: 13px;
  font-weight: 600;
  line-height: 1.4;
}

.customer-selector__readonly-banner-desc {
  font-size: 12px;
  color: #3b82f6;
  line-height: 1.4;
  margin-top: 2px;
}

.customer-selector {
  display: flex;
  height: 480px;
  gap: 0;
}

.customer-selector__sidebar {
  flex: 0 0 180px;
  border-right: 1px solid #e6eaf0;
  padding: 0;
  overflow-y: auto;
}

.customer-selector__sidebar-title {
  padding: 12px 16px 8px;
  font-size: 13px;
  font-weight: 600;
  color: #374151;
}

.customer-selector__sidebar-loading {
  padding: 20px 16px;
  color: #9ca3af;
  font-size: 13px;
}

.customer-selector__category-list {
  list-style: none;
  margin: 0;
  padding: 0;
}

.customer-selector__category-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 16px;
  cursor: pointer;
  font-size: 13px;
  color: #4b5563;
  transition: background-color 0.15s;

  &:hover {
    background: #f3f4f6;
  }

  &.is-active {
    background: #eff6ff;
    color: var(--el-color-primary);
    font-weight: 500;
  }
}

.customer-selector__category-count {
  flex-shrink: 0;
  min-width: 24px;
  height: 20px;
  line-height: 20px;
  text-align: center;
  font-size: 12px;
  border-radius: 10px;
  background: #e5e7eb;
  color: #6b7280;

  .is-active & {
    background: #dbeafe;
    color: var(--el-color-primary);
  }
}

.customer-selector__main {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  padding: 12px 0 0 16px;
}

.customer-selector__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
  padding-right: 4px;
}

.customer-selector__select-all {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: #374151;
  cursor: pointer;
  user-select: none;
}

.customer-selector__selected-count {
  font-size: 13px;
  color: #6b7280;
}

.customer-selector__pagination {
  display: flex;
  justify-content: flex-end;
  padding: 12px 4px 0 0;
}

.customer-selector__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
}

.customer-selector__footer-info {
  font-size: 13px;
  color: #6b7280;
}

.customer-selector__footer-actions {
  display: flex;
  gap: 8px;
}
</style>
