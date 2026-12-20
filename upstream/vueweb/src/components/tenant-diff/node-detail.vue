<script setup lang="ts">
import { computed } from 'vue';
import { ElAlert, ElDescriptions, ElDescriptionsItem, ElEmpty, ElIcon, ElSkeleton, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Right } from '@element-plus/icons-vue';
import { opMeta, typeMeta } from './diff-utils';
import ValueCell from './value-cell.vue';
import type { DiffNode } from './types';

/**
 * 选中对象的明细（从 G 的 node-detail.vue 复制抽取，MZ11）：属性变更表、字段类型变更、删除字段的已有数据量。
 * G 页面里的「逐对象审核意见」「删除字段处理选择」属于委托发布流程，这里只读不带；需要的调用方用 #extra 插槽自己放。
 */
defineOptions({ name: 'TenantDiffNodeDetail' });

const props = withDefaults(defineProps<{ node: DiffNode | null; loading?: boolean }>(), { loading: false });

const changes = computed(() => props.node?.changes ?? []);
const isRemovedField = computed(() => props.node?.type === 'field' && props.node.op === 'removed');

const childStats = computed(() => {
  const s = { added: 0, modified: 0, removed: 0 };
  (props.node?.children ?? []).forEach((c) => {
    if (c.op === 'added') s.added += 1;
    else if (c.op === 'modified') s.modified += 1;
    else if (c.op === 'removed') s.removed += 1;
  });
  return s;
});
</script>

<template>
  <div class="td-detail">
    <ElEmpty v-if="!node" :image-size="90" description="在左侧选择一个对象查看变更明细" />

    <template v-else>
      <header class="td-detail__head">
        <span class="td-detail__icon"><ElIcon><component :is="typeMeta(node.type).icon" /></ElIcon></span>
        <div class="td-detail__title">
          <div class="td-detail__name">
            <span>{{ node.name || node.key }}</span>
            <ElTag :type="opMeta(node.op).tag" size="small" effect="light" round>{{ opMeta(node.op).label }}</ElTag>
            <ElTag v-if="node.is_new" size="small" type="success" effect="plain" round>新建</ElTag>
            <ElTag v-if="node.reference_only" size="small" type="info" effect="plain" round>只读引用</ElTag>
          </div>
          <p>{{ typeMeta(node.type).label }} · <code>{{ node.key }}</code></p>
        </div>
      </header>

      <ElSkeleton v-if="loading" :rows="4" animated />
      <template v-else>
        <ElAlert v-if="node.reference_only" type="info" :closable="false" show-icon title="只读引用的外部对象，不随本次变更生效。" class="td-detail__block" />

        <section v-if="node.type_change" class="td-detail__block">
          <h4>类型变更</h4>
          <div class="td-type-change">
            <code>{{ node.type_change.from }}</code>
            <ElIcon><Right /></ElIcon>
            <code>{{ node.type_change.to }}</code>
            <ElTag v-if="node.type_change.compatible" type="success" size="small" round>兼容</ElTag>
            <ElTag v-else type="danger" size="small" round>不兼容</ElTag>
          </div>
          <p v-if="!node.type_change.compatible" class="td-hint is-danger">不在兼容矩阵内：请改为「新增字段 + 隐藏旧字段」。</p>
        </section>

        <section v-if="isRemovedField" class="td-detail__block">
          <h4>删除字段</h4>
          <ElDescriptions :column="1" size="small" border>
            <ElDescriptionsItem label="已有数据">
              <template v-if="node.data_count === null || node.data_count === undefined">未统计</template>
              <template v-else><b :class="{ 'is-warn': node.data_count > 0 }">{{ node.data_count }}</b> 条</template>
            </ElDescriptionsItem>
            <ElDescriptionsItem v-if="node.removal_default" label="默认处理">
              {{ node.removal_default === 'remove' ? '彻底移除' : '隐藏（数据保留）' }}
            </ElDescriptionsItem>
          </ElDescriptions>
        </section>

        <section v-if="changes.length" class="td-detail__block">
          <h4>属性变更（{{ changes.length }}）</h4>
          <ElTable :data="changes" size="small" border class="td-change-table">
            <ElTableColumn label="属性" width="150">
              <template #default="{ row }">
                <div class="td-prop">
                  <span>{{ row.label || row.path }}</span>
                  <small v-if="row.label && row.path !== row.label">{{ row.path }}</small>
                </div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="修改前" min-width="180">
              <template #default="{ row }"><ValueCell :value="row.before" tone="before" /></template>
            </ElTableColumn>
            <ElTableColumn label="修改后" min-width="180">
              <template #default="{ row }"><ValueCell :value="row.after" tone="after" /></template>
            </ElTableColumn>
          </ElTable>
        </section>

        <section v-else-if="node.children?.length" class="td-detail__block">
          <h4>下级对象</h4>
          <div class="td-child-stats">
            <span class="is-added">新增 {{ childStats.added }}</span>
            <span class="is-modified">修改 {{ childStats.modified }}</span>
            <span class="is-removed">删除 {{ childStats.removed }}</span>
            <span>共 {{ node.children.length }}</span>
          </div>
        </section>

        <p v-else-if="!node.type_change && !isRemovedField" class="td-hint">
          {{ node.op === 'added' ? '新增对象，没有可对比的旧版本。' : node.op === 'removed' ? '该对象将被删除。' : '没有属性级变更明细。' }}
        </p>
      </template>

      <slot name="extra" :node="node" />
    </template>
  </div>
</template>

<style scoped lang="scss">
.td-detail {
  padding: 16px 18px 20px;

  &__head {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 14px;
  }

  &__icon {
    display: grid;
    place-items: center;
    flex: none;
    width: 38px;
    height: 38px;
    border-radius: 12px;
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
    font-size: 20px;
  }

  &__title {
    min-width: 0;

    p {
      margin: 4px 0 0;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    code {
      font-size: 12px;
    }
  }

  &__name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    font-size: 16px;
    font-weight: 600;
    word-break: break-all;
  }

  &__block {
    margin-top: 16px;

    h4 {
      margin: 0 0 8px;
      font-size: 13px;
      font-weight: 600;
      color: var(--el-text-color-regular);
    }

    b.is-warn {
      color: var(--el-color-warning);
    }
  }
}

.td-type-change {
  display: flex;
  align-items: center;
  gap: 8px;

  code {
    padding: 2px 8px;
    border-radius: 6px;
    background: var(--el-fill-color-light);
    font-size: 12px;
  }
}

.td-prop {
  display: flex;
  flex-direction: column;

  small {
    font-size: 11px;
    color: var(--el-text-color-placeholder);
    word-break: break-all;
  }
}

.td-change-table :deep(.cell) {
  line-height: 1.5;
}

.td-child-stats {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  font-size: 13px;
  color: var(--el-text-color-secondary);

  .is-added {
    color: var(--el-color-success);
  }

  .is-modified {
    color: var(--el-color-warning);
  }

  .is-removed {
    color: var(--el-color-danger);
  }
}

.td-hint {
  margin: 10px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  &.is-danger {
    color: var(--el-color-danger);
  }
}
</style>
