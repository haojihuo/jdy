<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElIcon } from 'element-plus';
import { ArrowDown, ArrowUp } from '@element-plus/icons-vue';
import type { AiStudioProposal } from '@/service/api/ai-studio';
import { describeOps } from '../composables/describe-ops';
import { useTechDetails } from '../composables/use-tech-details';
import CardShell from './chat/card-shell.vue';
import QuestionCard from './question-card.vue';
import { countParts, countTotal, groupChip, isUnresolved, legacyPlanOf, planSummaryOf } from './plan-preview/plan-model';

defineOptions({ name: 'AiStudioProposalCard' });

const props = defineProps<{
  proposal: AiStudioProposal;
  busy: boolean;
  /** 栏目 key → 栏目名，把操作集说成人话 */
  formNames: Record<string, string>;
  /** 工作台对话里：方案带计划时换成计划版（按单据分组 + 查看原型图）。悬浮窗不开，保持原样 */
  planMode?: boolean;
}>();

const emit = defineEmits<{
  (e: 'accept'): void;
  (e: 'reject'): void;
  (e: 'answer', answers: Record<string, string>): void;
  /** 计划版：查看原型图（可指定先看哪张单） */
  (e: 'preview', tab?: string): void;
  /** 计划版：我还要改 */
  (e: 'refine'): void;
  /** 计划版：处理会失效项 */
  (e: 'resolve', itemId: string, choice: string): void;
}>();

/** 操作集的人话版，默认折叠：方案条目已经说清要改什么，这个给想核对细节的人 */
const showOps = ref(false);
/** 「看技术细节」：方案原话（服务端放在 tech 里）和技术说法的操作清单 */
const { on: tech } = useTechDetails();
type TechPart = Pick<AiStudioProposal, 'analysis' | 'assumptions' | 'plan'>;
const shown = computed<TechPart>(() => {
  const raw = (props.proposal as AiStudioProposal & { tech?: Partial<TechPart> }).tech;
  if (!tech.value || !raw) return { ...props.proposal, plan: legacyPlanOf(props.proposal) };
  return {
    analysis: raw.analysis ?? props.proposal.analysis,
    assumptions: raw.assumptions ?? props.proposal.assumptions,
    plan: raw.plan ?? legacyPlanOf(props.proposal),
  };
});
const opsText = computed(() => describeOps(props.proposal.ops, props.formNames, tech.value));

const hasOpenQuestions = computed(() => props.proposal.open_questions.length > 0);

/** 删步骤、删表、整条换审批这类会丢东西的改动：正文里已用业务话列出会丢掉什么，只问一句「可以 / 不要」 */
const destructive = computed(() => (props.proposal as AiStudioProposal & { kind?: string }).kind === 'confirm_destructive');
const title = computed(() => {
  if (destructive.value) return '这样改会丢掉一些内容，先跟你确认';
  return shown.value.plan.summary || '我的方案';
});

// ---------- 计划版（契约 43 · 8.2） ----------

const summary = computed(() => (props.planMode ? planSummaryOf(props.proposal) : null));
/** 只被引用、不改的单据不列 */
const groups = computed(() => (summary.value?.groups ?? []).filter((g) => !g.related_only && g.items.length));
const pendingInvalid = computed(() => (summary.value?.invalid ?? []).filter(isUnresolved));
const losses = computed(() => summary.value?.losses ?? []);
</script>

<template>
  <CardShell
    v-if="summary"
    class="pcard"
    :title="title"
    :meta="proposal.version > 1 ? `第 ${proposal.version} 版` : ''"
  >
    <div v-if="proposal.version > 1 && summary.since_previous_summary" class="pcard__since">
      {{ summary.since_previous_summary }}
    </div>
    <div v-if="summary.headline" class="pcard__scope">{{ summary.headline }}</div>

    <div v-for="group in groups" :key="group.form" class="pcard__grp">
      <div class="pcard__grp-h">
        {{ group.name }}
        <span v-if="group.is_new" class="pcard__new">新的单据</span>
        <span v-if="proposal.version > 1 && group.changed_since_previous" class="pchip is-move">这版有变化</span>
      </div>
      <ul class="pcard__items">
        <li v-for="(item, i) in group.items" :key="i">
          <span class="pchip" :class="`is-${groupChip(item.status).tone}`">{{ groupChip(item.status).label }}</span>
          <span>{{ item.text }}</span>
        </li>
      </ul>
    </div>

    <div v-if="countTotal(summary.counts)" class="pcard__counts">
      一共 {{ countTotal(summary.counts) }} 处：
      <template v-for="(part, i) in countParts(summary.counts)" :key="part.text">
        <template v-if="i"> · </template><em :class="`tx-${part.tone}`">{{ part.text }}</em>
      </template>
    </div>

    <div v-if="losses.length" class="pcard__loss">
      <b>会丢掉的</b>
      <ul>
        <li v-for="(text, i) in losses" :key="i">{{ text }}</li>
      </ul>
    </div>

    <div v-if="summary.invalid_count > 0" class="pcard__pend">
      <b>有 {{ summary.invalid_count }} 处会失效，要你定</b>
      <template v-if="pendingInvalid.length">
        <div v-for="item in pendingInvalid" :key="item.id" class="pcard__pend-item">
          {{ item.text }}
          <div class="pcard__opts">
            <ElButton
              v-for="opt in item.options"
              :key="opt.key"
              size="small"
              :title="opt.effect"
              :disabled="busy"
              @click="emit('resolve', item.id, opt.key)"
            >
              {{ opt.label }}{{ opt.recommended ? '（推荐）' : '' }}
            </ElButton>
          </div>
        </div>
      </template>
      <div v-else class="pcard__opts">
        <ElButton size="small" :disabled="busy" @click="emit('preview', groups.find((g) => g.items.some((i) => i.status === 'invalid'))?.form)">
          去原型里选处理办法
        </ElButton>
      </div>
    </div>

    <QuestionCard
      v-if="hasOpenQuestions"
      class="plan__questions"
      :questions="proposal.open_questions"
      :busy="busy"
      @submit="(answers) => emit('answer', answers)"
    />

    <div class="pcard__note">几张单据一起改：要么全部改好，要么一处都不动。</div>
    <p v-if="summary.coverage_note" class="pcard__coverage">{{ summary.coverage_note }}</p>

    <template #footer>
      <ElButton size="small" type="primary" plain :disabled="busy" @click="emit('preview')">查看原型图</ElButton>
      <span class="pcard__sep" />
      <ElButton size="small" :disabled="busy" @click="emit('reject')">不要了</ElButton>
      <ElButton size="small" :disabled="busy" @click="emit('refine')">我还要改</ElButton>
      <ElButton size="small" type="primary" :disabled="busy" @click="emit('accept')">就这样做</ElButton>
    </template>
  </CardShell>

  <CardShell
    v-else
    :title="title"
    :meta="proposal.version > 1 ? `第 ${proposal.version} 版` : ''"
  >
    <p v-if="shown.analysis" class="plan__analysis">{{ shown.analysis }}</p>

    <div v-if="destructive && shown.plan.items.length" class="plan__after">改完以后是这样：</div>
    <ol class="plan__items">
      <li v-for="(item, index) in shown.plan.items" :key="index">
        <b>{{ item.title }}</b><template v-if="item.detail">：{{ item.detail }}</template>
      </li>
    </ol>

    <div v-if="shown.assumptions.length" class="plan__assume">
      这些是我默认的，不对就告诉我：
      <ul>
        <li v-for="(a, index) in shown.assumptions" :key="index">{{ a }}</li>
      </ul>
    </div>

    <QuestionCard
      v-if="hasOpenQuestions"
      class="plan__questions"
      :questions="proposal.open_questions"
      :busy="busy"
      @submit="(answers) => emit('answer', answers)"
    />

    <template v-if="opsText.length">
      <button type="button" class="plan__toggle" :aria-expanded="showOps" @click="showOps = !showOps">
        {{ showOps ? '收起' : `会改 ${opsText.length} 处，看看是哪些` }}
        <ElIcon :size="12"><component :is="showOps ? ArrowUp : ArrowDown" /></ElIcon>
      </button>
      <ul v-if="showOps" class="plan__ops">
        <li v-for="(line, index) in opsText" :key="index">{{ line }}</li>
      </ul>
    </template>

    <template v-if="destructive" #footer>
      <ElButton size="small" type="primary" :disabled="busy" @click="emit('accept')">可以</ElButton>
      <ElButton size="small" :disabled="busy" @click="emit('reject')">不要</ElButton>
    </template>
    <template v-else #footer>
      <ElButton size="small" type="primary" :disabled="busy" @click="emit('accept')">
        {{ hasOpenQuestions ? '按推荐的来，开始执行' : '同意，开始执行' }}
      </ElButton>
      <ElButton size="small" :disabled="busy" @click="emit('reject')">先不改</ElButton>
    </template>
  </CardShell>
</template>

<style scoped lang="scss">
@use './plan-preview/plan-vars.scss' as *;

.pcard {
  @include plan-vars;
}

.pcard__since {
  margin-bottom: 8px;
  padding: 6px 10px;
  border-radius: 6px;
  background: #f3f0ff;
  color: #5b21b6;
}

.pcard__scope {
  margin: 0 0 8px;
  padding: 7px 10px;
  border-radius: 6px;
  background: #f5f7fa;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.pcard__grp {
  margin-top: 8px;
}

.pcard__grp-h {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 3px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.pcard__new {
  font-size: 11px;
  font-weight: 600;
  color: var(--plan-add);
}

.pcard__items {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin: 0;
  padding: 0 0 0 2px;
  list-style: none;

  li {
    display: flex;
    align-items: flex-start;
    gap: 6px;
  }
}

.pchip {
  flex: none;
  margin-top: 2px;
  padding: 0 6px;
  border: 1px solid;
  border-radius: 3px;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
  white-space: nowrap;

  &.is-add {
    border-color: var(--plan-add-line);
    background: var(--plan-add-soft);
    color: var(--plan-add);
  }

  &.is-mod {
    border-color: var(--plan-mod-line);
    background: var(--plan-mod-soft);
    color: var(--plan-mod);
  }

  &.is-del {
    border-color: var(--plan-del-line);
    background: var(--plan-del-soft);
    color: var(--plan-del);
  }

  &.is-pend {
    border-color: var(--plan-pend-line);
    background: var(--plan-pend-soft);
    color: var(--plan-pend-text);
  }

  &.is-move {
    border-color: var(--plan-move-line);
    background: var(--plan-move-soft);
    color: var(--plan-move);
  }

  &.is-same {
    border-color: #cbd5e1;
    background: var(--plan-rel-soft);
    color: var(--plan-rel-text);
  }
}

.pcard__counts {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  em {
    font-style: normal;
    font-weight: 600;
  }
}

.tx-add {
  color: var(--plan-add);
}

.tx-mod {
  color: var(--plan-mod);
}

.tx-del {
  color: var(--plan-del);
}

.tx-pend {
  color: var(--plan-pend-text);
}

.pcard__loss {
  margin-top: 10px;
  padding: 8px 10px;
  border: 1px solid var(--plan-del-line);
  border-radius: 6px;
  background: var(--plan-del-soft);
  color: var(--plan-del-text);

  b {
    display: block;
    margin-bottom: 2px;
  }

  ul {
    margin: 0;
    padding-left: 18px;
    list-style: disc;
  }
}

.pcard__pend {
  margin-top: 10px;
  padding: 8px 10px;
  border: 2px solid #f97316;
  border-radius: 6px;
  background: var(--plan-pend-soft);
  color: var(--plan-pend-dark);

  b {
    display: block;
    margin-bottom: 2px;
  }
}

.pcard__pend-item + .pcard__pend-item {
  margin-top: 8px;
}

.pcard__opts {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.pcard__note {
  margin-top: 8px;
  padding: 8px 10px;
  border: 1px solid var(--plan-warn-line);
  border-radius: 6px;
  background: var(--plan-warn-soft);
  color: var(--plan-warn);
}

.pcard__coverage {
  margin: 8px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pcard__sep {
  flex: 1;
}

.plan__analysis {
  margin: 0 0 8px;
  white-space: pre-wrap;
}

.plan__after {
  margin-bottom: 4px;
  color: var(--el-text-color-secondary);
}

.plan__items {
  margin: 0;
  padding-left: 20px;
  list-style: decimal;

  li + li {
    margin-top: 4px;
  }

  b {
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.plan__assume {
  margin-top: 10px;
  color: var(--el-text-color-secondary);

  ul {
    margin: 0;
    padding-left: 18px;
    list-style: disc;
  }
}

.plan__questions {
  margin-top: 12px;
}

.plan__toggle {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-top: 10px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font: inherit;
  cursor: pointer;
}

.plan__ops {
  margin: 4px 0 0;
  padding-left: 18px;
  list-style: disc;
}
</style>
