<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioPlanField, AiStudioPlanForm, AiStudioPlanInvalid } from '@/service/api/ai-studio';
import PreviewFlow from './preview-flow.vue';
import {
  type FlashSets,
  cardChip,
  fieldBadge,
  fieldTone,
  impactText,
  isMove,
  isUnresolved,
  typeText,
} from './plan-model';

/**
 * 一张单据的详细页：画成填写页的样子（标签 + 输入框），按状态上色、挂角标。
 * 改了的写「改前 → 改后」，删的打删除线，挪的紫字，跟着变的首行蓝字写原因，
 * 会失效的橙虚线闪动并给三个处理办法。
 */
defineOptions({ name: 'AiStudioPreviewForm' });

const props = defineProps<{
  form: AiStudioPlanForm;
  invalid: AiStudioPlanInvalid[];
  flash: FlashSets;
  tech: boolean;
  busy: boolean;
  names: Record<string, string>;
}>();

const emit = defineEmits<{ resolve: [itemId: string, choice: string]; open: [form: string] }>();

const chip = computed(() => cardChip({ state: props.form.state, kind: props.form.kind }));
const isReport = computed(() => props.form.kind === 'report');
const records = computed(() => impactText(props.form.records));

function invalidOf(field: AiStudioPlanField): AiStudioPlanInvalid | null {
  if (field.status !== 'invalid') return null;
  return props.invalid.find((i) => i.id === field.invalid_id || i.item === field.id) ?? null;
}

function chosenLabel(item: AiStudioPlanInvalid): string {
  const choice = typeof item.resolved === 'string' ? item.resolved : item.resolved?.choice;
  return item.options.find((o) => o.key === choice)?.label ?? '';
}

function isFull(field: AiStudioPlanField): boolean {
  return Boolean(field.full_row || field.children?.length || field.status === 'invalid' || isReport.value);
}

function flashClass(field: AiStudioPlanField): string {
  if (props.flash.items.has(field.id)) return 'is-flash';
  if (props.flash.viewItems.has(field.id)) return 'is-flash is-view';
  return '';
}

function flashText(field: AiStudioPlanField): string {
  if (props.flash.items.has(field.id)) return '这版有变化';
  if (props.flash.viewItems.has(field.id)) return '和刚才不一样';
  return '';
}

function moveTarget(field: AiStudioPlanField): string {
  const key = field.move?.to_form ?? field.move?.from_form ?? '';
  return key && props.names[key] ? key : '';
}
</script>

<template>
  <div class="fpage" :class="`is-${form.state}`">
    <div class="fpage__head">
      <h3>{{ form.name }}</h3>
      <span class="chip" :class="`is-${chip.tone}`">{{ form.state === 'new' ? '新的单据 · 整张新增' : chip.label }}</span>
    </div>
    <p v-if="form.header_note" class="fpage__note">{{ form.header_note }}</p>
    <p v-if="records" class="fpage__records">{{ records }}</p>

    <div class="fpage__sec">{{ isReport ? '统计项' : '填写页' }}</div>
    <div class="fpage__grid">
      <div
        v-for="field in form.fields"
        :key="field.id"
        class="f"
        :class="[`is-${fieldTone(field.status)}`, { 'is-full': isFull(field) }, flashClass(field)]"
        :data-item="field.id"
      >
        <span v-if="fieldBadge(field.status)" class="f__badge">{{ fieldBadge(field.status) }}</span>
        <span v-if="flashText(field)" class="f__vchg">{{ flashText(field) }}</span>

        <div v-if="field.status === 'affected' && field.cause" class="f__cause">{{ field.cause.text }}</div>

        <div class="f__label">
          <i v-if="field.required">*</i>{{ field.label }}
          <span v-if="field.estimated" class="f__est">预计</span>
        </div>

        <div v-if="field.children?.length" class="f__input is-table">
          <div class="f__sub-title">{{ typeText(field.type, tech) }}，每行填：</div>
          <table class="f__sub">
            <thead>
              <tr>
                <th v-for="child in field.children" :key="child.id" :class="`is-${fieldTone(child.status)}`">
                  {{ child.label }}<template v-if="fieldBadge(child.status)">（{{ fieldBadge(child.status) }}）</template>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr><td v-for="child in field.children" :key="child.id" /></tr>
            </tbody>
          </table>
        </div>
        <div v-else class="f__input">{{ typeText(field.type, tech) }}</div>

        <div v-if="isMove(field.status) && field.move" class="f__move">
          <button
            v-if="moveTarget(field)"
            type="button"
            class="f__link"
            @click="emit('open', moveTarget(field))"
          >
            {{ field.move.text }}
          </button>
          <template v-else>{{ field.move.text }}</template>
          <div v-if="field.move.data?.text" class="f__move-data">{{ field.move.data.text }}</div>
        </div>

        <div v-if="field.status !== 'affected' && field.cause" class="f__cause">{{ field.cause.text }}</div>

        <div v-if="field.before" class="f__chg">
          <s>{{ typeText(field.before, tech) }}</s><span class="f__arrow">→</span><b>{{ typeText(field.type, tech) }}</b>
        </div>
        <div v-if="field.text" class="f__chg">{{ field.text }}</div>
        <div v-if="field.warn" class="f__warn">{{ field.warn }}</div>
        <div v-if="impactText(field.impact)" class="f__impact">{{ impactText(field.impact) }}</div>

        <template v-if="invalidOf(field)">
          <div class="f__chg">{{ invalidOf(field)!.text }}</div>
          <div v-if="invalidOf(field)!.note" class="f__warn">{{ invalidOf(field)!.note }}</div>
          <div v-if="isUnresolved(invalidOf(field)!)" class="f__opts">
            <b>处理办法：</b>
            <ElButton
              v-for="opt in invalidOf(field)!.options"
              :key="opt.key"
              size="small"
              :type="opt.recommended ? 'primary' : undefined"
              :title="opt.effect"
              :disabled="busy"
              @click="emit('resolve', invalidOf(field)!.id, opt.key)"
            >
              {{ opt.label }}{{ opt.recommended ? '（推荐）' : '' }}
            </ElButton>
          </div>
          <div v-else class="f__chg">已选：{{ chosenLabel(invalidOf(field)!) }}</div>
        </template>
      </div>
    </div>

    <template v-if="form.flow">
      <div class="fpage__sec">流程</div>
      <PreviewFlow :flow="form.flow" :names="names" />
    </template>

    <template v-if="form.prints.length">
      <div class="fpage__sec">打印样式</div>
      <ul class="fpage__prints">
        <li v-for="(print, i) in form.prints" :key="i" :class="`tx-${fieldTone(print.status)}`">
          {{ print.name }}<template v-if="print.cause">：{{ print.cause }}</template>
        </li>
      </ul>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use './plan-vars.scss' as *;

.fpage {
  padding: 16px 18px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;

  &.is-related {
    border: 2px dashed #cbd5e1;
    background: var(--plan-rel-soft);

    .f {
      border-color: #e2e8f0;
    }

    .f__label {
      color: var(--plan-rel-text);
    }
  }

  &.is-new {
    border: 2px solid var(--plan-add);
    background: #fbfffc;
  }

  &.is-removed {
    border: 2px solid var(--plan-del);
    background: var(--plan-del-soft);
  }
}

.fpage__head {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 6px;

  h3 {
    margin: 0;
    font-size: 16px;
  }
}

.fpage__note,
.fpage__records {
  margin: 0 0 6px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.fpage__sec {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 18px 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  &::after {
    height: 1px;
    flex: 1;
    background: var(--el-border-color-lighter);
    content: '';
  }
}

.fpage__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.fpage__prints {
  margin: 0;
  padding-left: 18px;
  font-size: 13px;
  list-style: disc;
}

.chip {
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

  &.is-rel {
    border-color: #cbd5e1;
    background: var(--plan-rel-soft);
    color: var(--plan-rel-text);
  }
}

.f {
  position: relative;
  min-width: 0;
  padding: 9px 11px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: #fff;

  &.is-full {
    grid-column: 1 / -1;
  }

  &.is-add {
    border: 2px solid var(--plan-add);
    background: var(--plan-add-soft);

    .f__badge {
      background: var(--plan-add);
    }

    .f__chg {
      color: var(--plan-add-text);
    }
  }

  &.is-mod {
    border: 2px solid var(--plan-mod);
    background: var(--plan-mod-soft);

    .f__badge {
      background: var(--plan-mod);
    }

    .f__chg {
      color: var(--plan-mod-text);
    }
  }

  &.is-del {
    border: 2px solid var(--plan-del);
    background: var(--plan-del-soft);

    .f__badge {
      background: var(--plan-del);
    }

    .f__label,
    .f__input {
      color: #b91c1c;
      text-decoration: line-through;
    }

    .f__chg {
      color: var(--plan-del-text);
    }
  }

  &.is-pend {
    border: 2px dashed var(--plan-pend);
    background: var(--plan-pend-soft);
    animation: plan-pend 1.6s infinite;

    .f__badge {
      background: var(--plan-pend);
    }

    .f__chg {
      color: var(--plan-pend-dark);
    }
  }

  &.is-flash {
    @include plan-flash;
  }
}

@keyframes plan-pend {
  50% {
    box-shadow: 0 0 0 4px rgb(234 88 12 / 18%);
  }
}

.f__badge {
  position: absolute;
  top: 8px;
  right: 8px;
  padding: 0 6px;
  border-radius: 3px;
  color: #fff;
  font-size: 11px;
  font-weight: 600;
  line-height: 18px;
}

.f__vchg {
  position: absolute;
  top: -9px;
  left: 10px;
  padding: 0 6px;
  border-radius: 3px;
  background: var(--plan-move);
  color: #fff;
  font-size: 11px;
  line-height: 17px;
}

.f__label {
  margin-bottom: 5px;
  padding-right: 64px;
  font-size: 13px;
  font-weight: 500;
  color: var(--el-text-color-primary);

  i {
    margin-right: 2px;
    font-style: normal;
    color: #f56c6c;
  }
}

.f__est {
  margin-left: 6px;
  padding: 0 4px;
  border-radius: 3px;
  background: var(--plan-add-soft);
  color: var(--plan-add);
  font-size: 11px;
  font-weight: 400;
}

.f__input {
  display: flex;
  min-height: 30px;
  align-items: center;
  padding: 4px 9px;
  border: 1px solid #e4e7ed;
  border-radius: 4px;
  background: #fff;
  color: #a8abb2;
  font-size: 12px;

  &.is-table {
    display: block;
    padding: 6px;
  }
}

.f__sub-title {
  margin-bottom: 4px;
}

.f__sub {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;

  th,
  td {
    padding: 5px 8px;
    border: 1px solid #e4e7ed;
    font-weight: normal;
    text-align: left;
  }

  th {
    background: #f5f7fa;
    color: var(--el-text-color-regular);

    &.is-add {
      background: var(--plan-add-soft);
      color: var(--plan-add);
    }

    &.is-mod {
      background: var(--plan-mod-soft);
      color: var(--plan-mod);
    }

    &.is-del {
      background: var(--plan-del-soft);
      color: var(--plan-del);
      text-decoration: line-through;
    }
  }

  td {
    height: 26px;
  }
}

.f__cause {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 600;
  color: var(--plan-mod);

  .is-del > &,
  .is-pend > & {
    margin: 6px 0 0;
    color: var(--plan-del);
  }
}

.f__move {
  margin-top: 6px;
  font-size: 12px;
  font-weight: 600;
  color: var(--plan-move);
}

.f__move-data {
  margin-top: 2px;
  font-weight: 400;
}

.f__link {
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  cursor: pointer;

  &:hover {
    text-decoration: underline;
  }
}

.f__chg {
  margin-top: 7px;
  font-size: 12px;
  line-height: 1.6;

  s {
    color: var(--el-text-color-secondary);
  }

  b {
    font-weight: 600;
  }
}

.f__arrow {
  margin: 0 4px;
  font-weight: 700;
}

.f__warn {
  margin-top: 6px;
  padding: 4px 7px;
  border-radius: 4px;
  background: var(--plan-warn-soft);
  color: var(--plan-warn);
  font-size: 12px;
}

.f__impact {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.f__opts {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 8px;

  b {
    font-size: 12px;
    color: var(--plan-pend-dark);
  }

  .el-button + .el-button {
    margin-left: 0;
  }
}

.tx-del {
  color: var(--plan-del-text);
}

.tx-mod {
  color: var(--plan-mod-text);
}

.tx-add {
  color: var(--plan-add-text);
}
</style>
