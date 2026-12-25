<script setup lang="ts">
import { computed } from 'vue';
import { ElTag } from 'element-plus';
import { OP_LABEL, SYSTEM_MODE_LABEL } from './delegation-dict';
import { extName } from '@/utils/ext-name';

/** 委托范围只读展示（企业详情、伙伴详情、平台详情共用） */
defineOptions({ name: 'DelegationScopeView' });

const props = defineProps<{ scope: Api.PartnerDelegation.Scope }>();

const objects = computed(() => {
  const o = props.scope.objects;
  return [
    { key: 'publish_config', label: '发布配置', on: o.publish_config },
    { key: 'data_factory', label: '数据工厂', on: o.data_factory },
    { key: 'ai_tools', label: extName.center, on: o.ai_tools },
    { key: 'ai_studio', label: 'AI 生成系统', on: o.ai_studio },
  ].filter((x) => x.on);
});
</script>

<template>
  <div class="dlg-scope">
    <div v-if="!scope.systems.length" class="text-13px text-#909399">未指定系统（新建系统类委托在沙箱里新建）</div>
    <div v-for="s in scope.systems" :key="s.system_id" class="dlg-scope__sys">
      <div class="dlg-scope__sys-head">
        <span class="font-medium">{{ s.system_name || `系统 #${s.system_id}` }}</span>
        <ElTag size="small" effect="plain">{{ SYSTEM_MODE_LABEL[s.mode] || s.mode }}</ElTag>
      </div>
      <div v-for="c in s.columns" :key="c.column_id" class="dlg-scope__col">
        <span class="dlg-scope__col-name">{{ c.column_name || `栏目 #${c.column_id}` }}</span>
        <ElTag v-for="op in c.ops" :key="op" size="small" :type="op === 'delete' ? 'danger' : op === 'view' ? 'info' : 'primary'">
          {{ OP_LABEL[op] || op }}
        </ElTag>
      </div>
    </div>
    <div v-if="objects.length" class="mt-8px flex flex-wrap items-center gap-6px text-13px">
      <span class="text-#606266">另授权：</span>
      <ElTag v-for="o in objects" :key="o.key" size="small" type="warning" effect="plain">{{ o.label }}</ElTag>
    </div>
    <div v-if="scope.sensitive_fields.length" class="mt-8px text-13px text-#606266">
      敏感字段打码：{{ scope.sensitive_fields.map((f) => f.field_name || f.field_code).join('、') }}
    </div>
    <div class="mt-6px text-12px text-#909399">
      数据导出永不在委托范围内；一次删除超过 {{ scope.bulk_delete_confirm || 50 }} 条需要企业二次确认。
      <template v-if="scope.with_sample_data">沙箱会克隆脱敏样例数据（每表 ≤ 200 条）。</template>
    </div>
  </div>
</template>

<style scoped>
.dlg-scope__sys {
  padding: 8px 12px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
}
.dlg-scope__sys-head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 4px;
}
.dlg-scope__col {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  padding: 2px 0 2px 12px;
  font-size: 13px;
}
.dlg-scope__col-name {
  min-width: 120px;
  color: var(--el-text-color-regular);
}
</style>
