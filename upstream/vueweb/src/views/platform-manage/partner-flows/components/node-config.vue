<script setup lang="ts">
import { computed, inject } from 'vue';
import { ElAlert, ElButton, ElIcon, ElInput, ElTag } from 'element-plus';
import { Close, Delete } from '@element-plus/icons-vue';
import { ACTOR_LABEL } from '@/service/api/partner-flow';
import { DESIGNER_KEY, NODE_META } from './model';
import ConfigEnterprise from './config/config-enterprise.vue';
import ConfigReview from './config/config-review.vue';
import ConfigPayment from './config/config-payment.vue';
import ConfigControl from './config/config-control.vue';
import ConfigAuto from './config/config-auto.vue';

/** 右侧配置面板：节点名称 + 本节点的问题 + 该类型固定的配置表单（P2 C9：每种节点一份配置表单） */
defineOptions({ name: 'PartnerNodeConfig' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const emit = defineEmits<{ remove: []; close: [] }>();

const ctx = inject(DESIGNER_KEY)!;
const meta = computed(() => NODE_META[props.node.type]);
const problems = computed(() => ctx.problems.value.get(props.node.id) ?? []);

const ENTERPRISE = ['form', 'upload', 'self_check', 'exam'];
const CONTROL = ['condition', 'wait', 'goto', 'subflow'];
const AUTO = ['action', 'notify', 'end_pass', 'end_reject', 'start'];
</script>

<template>
  <div class="pnc">
    <header class="pnc-head">
      <span class="pnc-icon"><ElIcon><component :is="meta.icon" /></ElIcon></span>
      <div class="pnc-head__main">
        <ElInput v-model="node.name" size="small" :disabled="ctx.readonly.value" maxlength="30" placeholder="节点名称（流程内唯一）" />
        <div class="pnc-sub">
          <ElTag size="small" effect="plain">{{ meta.label }}</ElTag>
          <span>{{ ACTOR_LABEL[meta.actor] }}办理</span>
          <span class="pnc-id">{{ node.id }}</span>
        </div>
      </div>
      <ElButton link :icon="Close" @click="emit('close')" />
    </header>

    <ElAlert
      v-for="(p, i) in problems"
      :key="i"
      :type="p.level === 'error' ? 'error' : 'warning'"
      :title="`${p.server ? '[发布校验] ' : ''}${p.text}`"
      :closable="false"
      show-icon
      class="pnc-problem"
    />

    <div class="pnc-body">
      <ElAlert v-if="meta.reserved" type="warning" :closable="false" show-icon title="该节点一期未开通，发布前请删除。" class="mb-8px" />
      <ConfigEnterprise v-if="ENTERPRISE.includes(node.type)" :node="node" />
      <ConfigReview v-else-if="node.type === 'review'" :node="node" />
      <ConfigPayment v-else-if="node.type === 'payment'" :node="node" />
      <ConfigControl v-else-if="CONTROL.includes(node.type)" :node="node" />
      <ConfigAuto v-else-if="AUTO.includes(node.type)" :node="node" />
    </div>

    <footer v-if="!ctx.readonly.value && node.type !== 'start'" class="pnc-foot">
      <ElButton type="danger" plain size="small" :icon="Delete" @click="emit('remove')">删除节点</ElButton>
    </footer>
  </div>
</template>

<style scoped>
.pnc {
  display: flex;
  flex-direction: column;
  height: 100%;
}

.pnc-head {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  padding: 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.pnc-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  font-size: 16px;
  border-radius: 8px;
  color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}

.pnc-head__main {
  flex: 1;
  min-width: 0;
}

.pnc-sub {
  display: flex;
  gap: 6px;
  align-items: center;
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pnc-id {
  margin-left: auto;
  font-family: ui-monospace, Menlo, monospace;
  color: var(--el-text-color-placeholder);
}

.pnc-problem {
  margin: 6px 12px 0;
  width: auto;
}

.pnc-body {
  flex: 1;
  padding: 12px;
  overflow-y: auto;
}

.pnc-foot {
  padding: 10px 12px;
  border-top: 1px solid var(--el-border-color-lighter);
}
</style>
