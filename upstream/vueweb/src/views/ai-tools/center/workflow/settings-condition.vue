<script setup lang="ts">
import { computed, watch } from 'vue';
import { ElIcon, ElInput } from 'element-plus';
import { Close, Plus } from '@element-plus/icons-vue';
import type { AiWfBranch, AiWfNode } from '@/service/api/ai-tools';
import ConditionRows from './condition-rows.vue';
import { ELSE_PORT, type WfContext, findNode, newBranch, nodeTitle, outgoing, varGroups } from './model';

/**
 * 条件判断节点：分支从上到下依次判断，第一个成立的走它的出口；都不成立走「否则」。
 * 每个分支在画布上有自己的出口，从出口拉线到下一个节点。
 */

defineOptions({ name: 'WfSettingsCondition' });

const props = defineProps<{
  node: AiWfNode;
  ctx: WfContext;
  maxBranches: number;
}>();

watch(
  () => props.node,
  (node) => {
    if (!node.branches) node.branches = [];
  },
  { immediate: true },
);

const n = computed(() => props.node);
const wfRef = computed(() => props.ctx.wf);
const branches = computed<AiWfBranch[]>(() => n.value.branches ?? []);
const groups = computed(() => varGroups(props.ctx, props.node.id));

/** 这个出口后面接到了哪些节点 */
function targets(port: string): string {
  return outgoing(props.ctx.wf, props.node.id)
    .filter((e) => e.port === port)
    .map((e) => findNode(props.ctx.wf, e.to))
    .filter((x): x is AiWfNode => Boolean(x))
    .map(nodeTitle)
    .join('、');
}

function add() {
  branches.value.push(newBranch(branches.value));
}

function remove(idx: number) {
  const [gone] = branches.value.splice(idx, 1);
  // 分支没了，从它出口拉出去的线也一起去掉
  if (!gone) return;
  const { edges } = wfRef.value;
  edges.splice(0, edges.length, ...edges.filter((e) => !(e.from === n.value.id && e.port === gone.id)));
}
</script>

<template>
  <div class="ns-sections">
    <p class="atx-hint ns-p">从上到下依次判断，第一个成立的走它的出口；都不成立走「否则」。判断用的是规则，不花额度。</p>

    <section v-for="(b, idx) in branches" :key="b.id" class="ns-sec wc-branch">
      <div class="wc-branch__head">
        <span class="wc-branch__no">{{ idx === 0 ? '如果' : '否则如果' }}</span>
        <ElInput v-model="b.name" maxlength="40" placeholder="给这种情况起个名字" :aria-label="`第 ${idx + 1} 个分支的名称`" />
        <button type="button" class="atx-icon-btn is-danger" :disabled="branches.length <= 1" :aria-label="`删除分支「${b.name}」`" @click="remove(idx)">
          <ElIcon><Close /></ElIcon>
        </button>
      </div>
      <ConditionRows :group="b" :groups="groups" :label="`分支「${b.name || idx + 1}」`" />
      <p class="wc-goto" :class="{ 'is-missing': !targets(b.id) }">
        <template v-if="targets(b.id)">成立时走到：{{ targets(b.id) }}</template>
        <template v-else>还没有连线：在画布上从「{{ b.name || '这个分支' }}」的出口拉一条线到下一个节点</template>
      </p>
    </section>

    <button type="button" class="atx-link" :disabled="branches.length >= maxBranches" @click="add">
      <ElIcon><Plus /></ElIcon>
      再加一种情况
    </button>

    <section class="ns-sec wc-branch">
      <div class="wc-branch__head">
        <span class="wc-branch__no">否则</span>
        <span class="atx-hint">上面的情况都不成立</span>
      </div>
      <p class="wc-goto" :class="{ 'is-missing': !targets(ELSE_PORT) }">
        <template v-if="targets(ELSE_PORT)">走到：{{ targets(ELSE_PORT) }}</template>
        <template v-else>还没有连线：从「否则」的出口拉一条线到下一个节点</template>
      </p>
    </section>
  </div>
</template>

<style scoped lang="scss">
.wc-branch {
  padding: 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}

.wc-branch__head {
  display: flex;
  gap: 8px;
  align-items: center;
  margin-bottom: 10px;
}

.wc-branch__no {
  flex: 0 0 auto;
  font-size: 13px;
  font-weight: 600;
  color: var(--at-ink);
}

.wc-goto {
  margin: 10px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-muted);

  &.is-missing {
    color: var(--at-amber);
  }

  .wc-branch__head + & {
    margin-top: 0;
  }
}
</style>
