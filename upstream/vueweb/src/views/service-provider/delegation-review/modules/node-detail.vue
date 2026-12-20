<script setup lang="ts">
import { computed } from 'vue';
import {
  ElAlert,
  ElDescriptions,
  ElDescriptionsItem,
  ElEmpty,
  ElIcon,
  ElInput,
  ElRadio,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Right } from '@element-plus/icons-vue';
import { opMeta, typeMeta } from './review-utils';
import ValueCell from './value-cell.vue';

/**
 * 右侧：选中对象的明细。
 *  - 属性变更表（属性 / 修改前 / 修改后）
 *  - 删除字段：生产已有数据量 + 「隐藏（数据保留）/ 彻底移除」选择 → 写进发布参数 field_overrides
 *  - 字段类型变更：前后类型 + 是否在兼容矩阵内
 *  - 逐对象审核意见：驳回 / 通过时按逻辑键一并提交，伙伴能在对应对象上看到
 */
defineOptions({ name: 'DelegationReviewNodeDetail' });

const props = defineProps<{
  node: Api.PartnerSandbox.DiffNode | null;
  /** 该节点的审核意见 */
  comment: string;
  /** 删除字段的单独处理；undefined = 跟随发布时的默认处理 */
  fieldOverride?: 'hide' | 'remove';
  readonly?: boolean;
}>();

const emit = defineEmits<{
  'update:comment': [value: string];
  'update:fieldOverride': [value: 'hide' | 'remove'];
}>();

const isRemovedField = computed(() => props.node?.type === 'field' && props.node.op === 'removed');

const overrideValue = computed<'hide' | 'remove'>({
  get: () => props.fieldOverride ?? props.node?.removal_default ?? 'hide',
  set: (v) => emit('update:fieldOverride', v),
});

const commentValue = computed({
  get: () => props.comment,
  set: (v: string) => emit('update:comment', v),
});

const changes = computed(() => props.node?.changes ?? []);

/** 新增 / 删除的容器节点没有属性明细，列一下子对象的增删改数量，免得右侧空荡荡 */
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
  <div class="dr-detail">
    <ElEmpty v-if="!node" :image-size="90" description="在左侧选择一个对象查看变更明细" />

    <template v-else>
      <header class="dr-detail__head">
        <span class="dr-detail__icon"><ElIcon><component :is="typeMeta(node.type).icon" /></ElIcon></span>
        <div class="dr-detail__title">
          <div class="dr-detail__name">
            <span>{{ node.name || node.key }}</span>
            <ElTag :type="opMeta(node.op).tag" size="small" effect="light" round>{{ opMeta(node.op).label }}</ElTag>
            <ElTag v-if="node.is_new" size="small" type="success" effect="plain" round>新建</ElTag>
            <ElTag v-if="node.reference_only" size="small" type="info" effect="plain" round>只读引用</ElTag>
          </div>
          <p>{{ typeMeta(node.type).label }} · <code>{{ node.key }}</code></p>
        </div>
      </header>

      <ElAlert
        v-if="node.reference_only"
        type="info"
        :closable="false"
        show-icon
        title="这是只读克隆的外部系统，仅供沙箱里的关联引用，不会发布到生产。"
        class="dr-detail__block"
      />

      <!-- 字段类型变更 -->
      <section v-if="node.type_change" class="dr-detail__block">
        <h4>类型变更</h4>
        <div class="dr-type-change">
          <code>{{ node.type_change.from }}</code>
          <ElIcon><Right /></ElIcon>
          <code>{{ node.type_change.to }}</code>
          <ElTag v-if="node.type_change.compatible" type="success" size="small" round>兼容</ElTag>
          <ElTag v-else type="danger" size="small" round>不兼容</ElTag>
        </div>
        <p v-if="!node.type_change.compatible" class="dr-hint is-danger">
          不在兼容矩阵内，发布会被拦截。请让服务商改为「新增字段 + 隐藏旧字段」。
        </p>
      </section>

      <!-- 删除字段 -->
      <section v-if="isRemovedField" class="dr-detail__block dr-removed">
        <h4>删除字段的处理</h4>
        <ElDescriptions :column="1" size="small" border>
          <ElDescriptionsItem label="生产已有数据">
            <template v-if="node.data_count === null || node.data_count === undefined">未统计</template>
            <template v-else>
              <b :class="{ 'is-warn': node.data_count > 0 }">{{ node.data_count }}</b> 条
            </template>
          </ElDescriptionsItem>
        </ElDescriptions>
        <ElRadioGroup v-model="overrideValue" :disabled="readonly" class="dr-removed__radio">
          <ElRadio value="hide">隐藏（默认，数据保留，可随时恢复）</ElRadio>
          <ElRadio value="remove">彻底移除（字段从表单定义删除）</ElRadio>
        </ElRadioGroup>
        <p v-if="overrideValue === 'remove' && (node.data_count ?? 0) > 0" class="dr-hint is-danger">
          彻底移除后，已有 {{ node.data_count }} 条数据里的这个字段将无法在页面上查看。
        </p>
      </section>

      <!-- 属性变更 -->
      <section v-if="changes.length" class="dr-detail__block">
        <h4>属性变更（{{ changes.length }}）</h4>
        <ElTable :data="changes" size="small" border class="dr-change-table">
          <ElTableColumn label="属性" width="150">
            <template #default="{ row }">
              <div class="dr-prop">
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

      <section v-else-if="node.children?.length" class="dr-detail__block">
        <h4>下级对象</h4>
        <div class="dr-child-stats">
          <span class="is-added">新增 {{ childStats.added }}</span>
          <span class="is-modified">修改 {{ childStats.modified }}</span>
          <span class="is-removed">删除 {{ childStats.removed }}</span>
          <span>共 {{ node.children.length }}</span>
        </div>
      </section>

      <p v-else-if="!node.type_change && !isRemovedField" class="dr-hint">
        {{ node.op === 'added' ? '新增对象，没有可对比的旧版本。' : node.op === 'removed' ? '该对象将被删除。' : '没有属性级变更明细。' }}
      </p>

      <!-- 逐对象意见 -->
      <section class="dr-detail__block">
        <h4>对这个对象的意见</h4>
        <ElInput
          v-model="commentValue"
          type="textarea"
          :rows="3"
          maxlength="500"
          show-word-limit
          :disabled="readonly"
          placeholder="选填。驳回或通过时会挂在这个对象上一并发给服务商"
        />
      </section>
    </template>
  </div>
</template>

<style scoped lang="scss">
.dr-detail {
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
  }
}

.dr-type-change {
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

.dr-removed {
  &__radio {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    margin-top: 10px;
  }

  b.is-warn {
    color: var(--el-color-warning);
  }
}

.dr-prop {
  display: flex;
  flex-direction: column;

  small {
    font-size: 11px;
    color: var(--el-text-color-placeholder);
    word-break: break-all;
  }
}

.dr-change-table :deep(.cell) {
  line-height: 1.5;
}

.dr-child-stats {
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

.dr-hint {
  margin: 10px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  &.is-danger {
    color: var(--el-color-danger);
  }
}
</style>
