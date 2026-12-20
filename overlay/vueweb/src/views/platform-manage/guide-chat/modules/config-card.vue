<script setup lang="ts">
import { computed } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElIcon, ElTag, ElTooltip } from 'element-plus';
import {
  CircleCheckFilled,
  CircleCloseFilled,
  Clock,
  Document,
  Loading,
  RemoveFilled,
  WarningFilled,
} from '@element-plus/icons-vue';
import { isSafePath } from '../../sys-guide/modules/guide-view';
import {
  type StepView,
  canRedo,
  expiryText,
  isMoving,
  levelMeta,
  nextText,
  outcomeText,
  redoText,
  stateLabel,
  tweakText,
  undoText,
  valueText,
} from './config-card';
import { cardUnreadText } from './guide-files';

/**
 * 确认卡：改什么（改前 → 改后）、影响谁、什么时候生效、怎么改回来。
 * 内容都是服务端存好的，这里只显示；只有点了「同意执行」才会动数据。
 */
const props = defineProps<{ view: StepView; many: boolean; busy: boolean; now: number }>();
const emit = defineEmits<{
  approve: [];
  decline: [];
  fill: [text: string];
  review: [];
  withdraw: [];
}>();

const route = useRoute();
const router = useRouter();
const card = computed(() => props.view.card);
const state = computed(() => props.view.state);
const level = computed(() => levelMeta(card.value));
const open = computed(() => state.value === 'pending');
const submitting = computed(() => props.busy || state.value === 'executing');
const outcome = computed(() => outcomeText(card.value, state.value));
const expiry = computed(() => (open.value ? expiryText(card.value, props.now) : ''));
/** 没读完的附件单独醒目写出来；有明细时不再重复 PARTIAL_FILE 那条提醒 */
const unread = computed(() => (card.value.unread ?? []).map(cardUnreadText));
const warnings = computed(() =>
  card.value.warnings.filter((w) => w.code !== 'PARTIAL_FILE' || !unread.value.length),
);
const uncertain = computed(() => card.value.rows.some((r) => r.uncertain));
/** 执行完以数据库里读回来的为准；和卡上写的不一样也照实显示 */
const actual = computed(() => (state.value === 'done' ? (card.value.result?.rows ?? []) : []));
const creating = computed(
  () => card.value.rows.length > 0 && card.value.rows.every((r) => r.before === null),
);

const facts = computed(() =>
  [
    { label: '影响谁', text: card.value.impact.text },
    { label: '什么时候生效', text: card.value.effective },
    { label: '能不能改回来', text: card.value.undo },
    { label: '会不会亏', text: card.value.cost },
  ].filter((f) => f.text),
);

/** 审核单就在本页的，直接打开旁边的审核抽屉；走别的页面现有审核的，跳过去 */
const reviewPath = computed(() => {
  const path = card.value.review?.link?.path;
  return state.value === 'reviewing' && isSafePath(path) ? path : '';
});
const reviewHere = computed(() => reviewPath.value.split('?')[0] === route.path);

const tone = computed(() => {
  if (state.value === 'done') return 'ok';
  if (state.value === 'failed' || state.value === 'review_rejected') return 'bad';
  if (state.value === 'reviewing') return 'wait';
  return isMoving(state.value) ? 'busy' : 'off';
});
const icon = computed(
  () =>
    ({ ok: CircleCheckFilled, bad: CircleCloseFilled, wait: Clock, busy: Loading, off: RemoveFilled })[
      tone.value
    ],
);
const next = computed(() => nextText(card.value, state.value));
const redoable = computed(() => canRedo(state.value));
</script>

<template>
  <section class="card" :class="[`is-${state}`, { 'is-l3': open && card.level === 'L3' }]">
    <header class="card__head">
      <span v-if="many" class="card__step">第 {{ card.step }} 步</span>
      <h4>{{ card.title }}</h4>
      <ElTooltip :content="card.level_reason" :disabled="!card.level_reason" placement="top">
        <ElTag :type="level.type" size="small" :tabindex="card.level_reason ? 0 : undefined">
          {{ card.level }} {{ level.label }}
        </ElTag>
      </ElTooltip>
      <span v-if="expiry" class="card__expiry">{{ expiry }}</span>
    </header>
    <p v-if="card.summary" class="card__summary">{{ card.summary }}</p>

    <table v-if="card.rows.length" class="card__table">
      <thead>
        <tr>
          <th>{{ creating ? '新增内容' : '要改什么' }}</th>
          <th v-if="!creating">现在</th>
          <th>{{ creating ? '填写的值' : '改成' }}</th>
          <th v-if="actual.length">实际结果</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(r, i) in card.rows" :key="r.key">
          <td class="card__label">{{ r.label }}</td>
          <td v-if="!creating" class="card__old">{{ valueText(r.before) }}</td>
          <td>
            <span class="card__new">{{ r.after === null ? '删除' : valueText(r.after) }}</span>
            <ElTag v-if="r.uncertain" type="warning" size="small" class="ml-6px">请核对</ElTag>
            <div v-if="r.source" class="card__source">来自{{ r.source }}</div>
          </td>
          <td v-if="actual.length">
            {{ valueText((actual.find((a) => a.key === r.key) ?? actual[i])?.after) }}
          </td>
        </tr>
      </tbody>
    </table>

    <div v-if="unread.length" class="card__unread" role="note">
      <strong>
        <ElIcon><WarningFilled /></ElIcon>附件没有读完
      </strong>
      <p v-for="(u, i) in unread" :key="i">{{ u }}</p>
      <p>没读的内容没有算进这张卡，请对照原文件核对。</p>
    </div>

    <ul v-if="open && (warnings.length || uncertain)" class="card__warn">
      <li v-for="w in warnings" :key="w.code">
        <ElIcon><WarningFilled /></ElIcon><span>{{ w.text }}</span>
      </li>
      <li v-if="uncertain">
        <ElIcon><WarningFilled /></ElIcon>
        <span>标了「请核对」的内容可能读错，或者是推算出来的，请对照原文件再决定</span>
      </li>
    </ul>

    <dl v-if="facts.length && (open || state === 'reviewing')" class="card__facts">
      <template v-for="f in facts" :key="f.label">
        <dt>{{ f.label }}</dt>
        <dd>{{ f.text }}</dd>
      </template>
    </dl>

    <p v-if="card.sources.length" class="card__from">
      <ElIcon><Document /></ElIcon>这张卡参考了附件：{{ card.sources.join('、') }}
    </p>

    <div v-if="outcome && !open" class="card__outcome" :class="`is-${tone}`" role="status">
      <ElIcon :class="{ 'is-loading': tone === 'busy' }"><component :is="icon" /></ElIcon>
      <div>
        <strong>{{ stateLabel(card, state) }}</strong>
        <span>{{ outcome }}</span>
        <p v-if="next">{{ next }}</p>
        <p v-if="state === 'withdrawn' && card.review?.note">撤回原因：{{ card.review.note }}</p>
      </div>
    </div>

    <footer v-if="open || state === 'executing'" class="card__foot">
      <ElTooltip :content="view.blocked" :disabled="!view.blocked" placement="top">
        <span>
          <ElButton
            type="primary"
            size="small"
            :loading="submitting"
            :disabled="!!view.blocked"
            @click="emit('approve')"
          >
            {{ submitting ? '正在执行' : '同意执行' }}
          </ElButton>
        </span>
      </ElTooltip>
      <ElButton size="small" :disabled="submitting" @click="emit('decline')">不做</ElButton>
      <ElButton size="small" :disabled="submitting" @click="emit('fill', tweakText(card))">
        我要改一下
      </ElButton>
      <span class="card__hint">{{ view.blocked || level.after }}</span>
    </footer>
    <footer v-else-if="redoable || state === 'done' || reviewPath" class="card__foot">
      <ElButton v-if="reviewHere" size="small" @click="emit('review')">看审核进度</ElButton>
      <ElButton v-if="reviewHere" size="small" :loading="busy" @click="emit('withdraw')">
        撤回
      </ElButton>
      <a
        v-if="reviewPath && !reviewHere"
        :href="router.resolve(reviewPath).href"
        target="_blank"
        rel="noopener"
        class="card__link"
      >
        打开{{ card.review?.link?.label || '审核页面' }}
      </a>
      <ElButton v-if="redoable" size="small" @click="emit('fill', redoText(card))">
        重新准备这一步
      </ElButton>
      <ElButton v-if="state === 'done'" size="small" text @click="emit('fill', undoText(card))">
        想改回去
      </ElButton>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.card {
  min-width: 0;
  padding: 12px 14px 14px;
  border: 1px solid var(--el-border-color);
  border-radius: 10px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.6;

  &.is-l3 {
    border-color: var(--el-color-warning-light-5);
  }
}

.card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 8px;

  h4 {
    margin: 0;
    color: var(--el-text-color-primary);
    font-size: 14px;
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.card__step {
  color: var(--el-color-primary);
  font-weight: 600;
}

.card__expiry {
  margin-left: auto;
  color: var(--el-color-warning);
  font-size: 12px;
}

.card__summary {
  margin: 4px 0 0;
}

.card__table {
  width: 100%;
  margin-top: 10px;
  border-collapse: collapse;

  th,
  td {
    padding: 6px 10px;
    border: 1px solid var(--el-border-color-lighter);
    text-align: left;
    vertical-align: top;
    overflow-wrap: anywhere;
  }

  th {
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
    font-weight: 500;
  }
}

.card__label {
  width: 28%;
}

.card__old {
  color: var(--el-text-color-secondary);
}

.card__new {
  color: var(--el-text-color-primary);
  font-weight: 600;
}

.card__source {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.card__warn {
  margin: 10px 0 0;
  padding: 8px 12px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-text-color-primary);
  list-style: none;

  li {
    display: flex;
    gap: 6px;
  }

  .el-icon {
    flex: none;
    margin-top: 3px;
    color: var(--el-color-warning);
  }
}

.card__unread {
  margin-top: 10px;
  padding: 8px 12px;
  border: 1px solid var(--el-color-warning);
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-text-color-primary);

  strong {
    display: flex;
    align-items: center;
    gap: 6px;
    font-weight: 600;
  }

  .el-icon {
    color: var(--el-color-warning);
  }

  p {
    margin: 2px 0 0;
  }
}

.card__facts {
  display: grid;
  grid-template-columns: 84px minmax(0, 1fr);
  gap: 4px 12px;
  margin: 10px 0 0;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    overflow-wrap: anywhere;
  }
}

.card__from {
  display: flex;
  align-items: center;
  gap: 5px;
  margin: 10px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.card__outcome {
  --tone: var(--el-text-color-secondary);

  display: flex;
  gap: 8px;
  margin-top: 10px;

  &.is-ok {
    --tone: var(--el-color-success);
  }

  &.is-bad {
    --tone: var(--el-color-danger);
  }

  &.is-wait {
    --tone: var(--el-color-warning);
  }

  &.is-busy {
    --tone: var(--el-color-primary);
  }

  .el-icon {
    flex: none;
    margin-top: 3px;
    color: var(--tone);
    font-size: 15px;
  }

  strong {
    margin-right: 8px;
    color: var(--el-text-color-primary);
    font-weight: 600;
  }

  p {
    margin: 0;
  }
}

.card__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 12px;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.card__hint {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.card__link {
  color: var(--el-color-primary);
}
</style>
