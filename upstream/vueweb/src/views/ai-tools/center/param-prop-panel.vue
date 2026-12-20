<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElIcon, ElInput, ElOption, ElSelect, ElSwitch } from 'element-plus';
import { Close, Delete, Plus } from '@element-plus/icons-vue';
import type { AiParamSpec, AiParamType } from '@/service/api/ai-tools';
import { KEY_PATTERN, PARAM_TYPE_METAS, PARAM_TYPE_META_MAP, TABLE_COLUMN_TYPES, nextParamKey } from './param-types';

/**
 * 右侧「字段设置」：选中哪个字段就编辑哪个。直接改传入的 reactive spec（父组件持有）。
 */

defineOptions({ name: 'ParamPropPanel' });

const props = defineProps<{
  spec: AiParamSpec;
  zone: 'inputs' | 'outputs';
  siblingKeys: string[];
  /** 标准证照 OCR 的输出、隐患识别的输入输出：只能改名称与说明 */
  locked?: boolean;
  /** 锁住时顶上那句话；不给按标准证照 OCR 说 */
  lockedNote?: string;
}>();

const emit = defineEmits<{
  (e: 'rename', oldKey: string, newKey: string): void;
  (e: 'remove'): void;
  (e: 'close'): void;
}>();

/** 父组件持有的 reactive 字段；这里就是要改它 */
const model = computed(() => props.spec);

const typeOptions = computed(() => (props.zone === 'outputs' ? PARAM_TYPE_METAS.filter((m) => m.outputOk) : PARAM_TYPE_METAS));
const meta = computed(() => PARAM_TYPE_META_MAP[model.value.type]);
/** 选项 / 是否 类输出后端强制为判断类（业务方案 §4.3） */
const forcedJudgement = computed(() => props.zone === 'outputs' && ['enum', 'multi_enum', 'boolean'].includes(model.value.type));
const judgement = computed(() => forcedJudgement.value || Boolean(model.value.judgement));

// 标识用本地草稿，失焦时再写回（边打边校验会把半截标识写进去）
const keyDraft = ref(props.spec.key);
watch(
  () => props.spec.key,
  (k) => {
    keyDraft.value = k;
  },
);

const keyError = computed(() => {
  const k = keyDraft.value.trim();
  if (!KEY_PATTERN.test(k)) return '小写字母开头，只能用小写字母、数字、下划线，不超过 32 位';
  if (props.siblingKeys.includes(k)) return '和另一个字段重名了';
  return '';
});

const keyHint = computed(() => (props.zone === 'inputs' ? `任务说明里用 {{${model.value.key}}} 引用` : 'AI 返回结果时用这个标识'));

function commitKey() {
  const k = keyDraft.value.trim();
  const old = model.value.key;
  if (keyError.value || k === old) {
    keyDraft.value = old;
    return;
  }
  model.value.key = k;
  emit('rename', old, k);
}

function onTypeChange(type: AiParamType) {
  const spec = model.value;
  spec.type = type;
  if (type === 'enum' || type === 'multi_enum') {
    if (!spec.enum?.length) spec.enum = ['选项一', '选项二'];
  } else {
    spec.enum = undefined;
  }
  if (type === 'table') {
    if (!spec.item?.length) spec.item = [{ key: 'c1', label: '列一', type: 'text' }];
  } else {
    spec.item = undefined;
  }
}

// 选项：用多行文本编辑，一行一个
const enumText = computed({
  get: () => (model.value.enum ?? []).join('\n'),
  set: (v: string) => {
    model.value.enum = v
      .split('\n')
      .map((s) => s.trim())
      .filter(Boolean);
  },
});

function addColumn() {
  const spec = model.value;
  if (!spec.item) spec.item = [];
  spec.item.push({
    key: nextParamKey(
      'c',
      spec.item.map((c) => c.key),
    ),
    label: `列${spec.item.length + 1}`,
    type: 'text',
  });
}

function removeColumn(idx: number) {
  model.value.item?.splice(idx, 1);
}

function setJudgement(v: string | number | boolean) {
  model.value.judgement = Boolean(v);
}

const columnTypeOptions = TABLE_COLUMN_TYPES.map((t) => PARAM_TYPE_META_MAP[t]);

const judgementHint = computed(() =>
  forcedJudgement.value ? '选项、是 / 否 类结果属于判断，填表时默认不勾选，需要人工确认后写入。' : '定级、定性、是否合格这类结论请打开：填表时需要人工确认后写入。',
);
</script>

<template>
  <div class="ppp">
    <header class="ppp__head">
      <h2 class="atx-h3">字段设置</h2>
      <span class="atx-tag atx-tag--blue">{{ zone === 'inputs' ? '输入字段' : '输出字段' }}</span>
      <button type="button" class="atx-icon-btn ppp__close" aria-label="收起字段设置" @click="emit('close')">
        <ElIcon><Close /></ElIcon>
      </button>
    </header>

    <p v-if="locked" class="ppp__locked">{{ lockedNote || '标准证照 OCR 的输出项固定，这里只能修改名称与填写说明。' }}</p>

    <label class="ppp__field">
      <span class="ppp__label">字段名称</span>
      <ElInput v-model="model.label" maxlength="64" placeholder="例如：设备名称" />
    </label>

    <label class="ppp__field">
      <span class="ppp__label">字段标识</span>
      <ElInput v-model="keyDraft" :disabled="locked" placeholder="in1" class="ppp__mono" @blur="commitKey" @keyup.enter="commitKey" />
      <span class="ppp__hint" :class="{ 'is-error': keyError }" role="status">{{ keyError || keyHint }}</span>
    </label>

    <label class="ppp__field">
      <span class="ppp__label">字段类型</span>
      <ElSelect :model-value="model.type" :disabled="locked" @update:model-value="onTypeChange">
        <ElOption v-for="m in typeOptions" :key="m.type" :label="m.label" :value="m.type">
          <span class="ppp__opt">
            <ElIcon><component :is="m.icon" /></ElIcon>
            {{ m.label }}
            <small>{{ m.controls }}</small>
          </span>
        </ElOption>
      </ElSelect>
      <span class="ppp__hint">{{ meta?.hint }}</span>
    </label>

    <label class="ppp__field">
      <span class="ppp__label">填写说明</span>
      <ElInput
        v-model="model.description"
        type="textarea"
        :autosize="{ minRows: 3, maxRows: 8 }"
        maxlength="500"
        :placeholder="zone === 'inputs' ? '这份资料是什么、重点看哪里' : '怎么填、格式要求、找不到时怎么办'"
      />
      <span class="ppp__hint">帮助 AI 理解这个字段的含义</span>
    </label>

    <label v-if="model.type === 'enum' || model.type === 'multi_enum'" class="ppp__field">
      <span class="ppp__label">选项</span>
      <ElInput v-model="enumText" type="textarea" :autosize="{ minRows: 4, maxRows: 10 }" :disabled="locked" placeholder="合格&#10;不合格&#10;待复查" />
      <span class="ppp__hint">一行一个。AI 只能从这些选项里选；挂到表单时会再按目标字段的选项核对一遍。</span>
    </label>

    <div v-if="model.type === 'table'" class="ppp__field">
      <span class="ppp__label">列</span>
      <div v-for="(col, idx) in model.item ?? []" :key="idx" class="ppp__col">
        <ElInput v-model="col.label" placeholder="列名" :aria-label="`第 ${idx + 1} 列的名称`" />
        <ElSelect v-model="col.type" class="ppp__col-type" :disabled="locked" :aria-label="`第 ${idx + 1} 列的类型`">
          <ElOption v-for="m in columnTypeOptions" :key="m.type" :label="m.label" :value="m.type" />
        </ElSelect>
        <button type="button" class="atx-icon-btn is-danger" :disabled="locked" :aria-label="`删除第 ${idx + 1} 列`" @click="removeColumn(idx)">
          <ElIcon><Close /></ElIcon>
        </button>
      </div>
      <button type="button" class="atx-link ppp__add" :disabled="locked" @click="addColumn">
        <ElIcon><Plus /></ElIcon>
        添加一列
      </button>
      <span class="ppp__hint">列标识自动生成（c1、c2…）；挂到子表时按列名对应。</span>
    </div>

    <div v-if="zone === 'inputs'" class="ppp__switch">
      <div>
        <span class="ppp__label">必填</span>
        <span class="ppp__hint">没有值时不调用 AI，直接提示填写</span>
      </div>
      <ElSwitch v-model="model.required" aria-label="必填" />
    </div>

    <div v-else class="ppp__switch">
      <div>
        <span class="ppp__label">需人工确认</span>
        <span class="ppp__hint">{{ judgementHint }}</span>
      </div>
      <ElSwitch :model-value="judgement" :disabled="forcedJudgement || locked" aria-label="需人工确认" @update:model-value="setJudgement" />
    </div>

    <button v-if="!locked" type="button" class="atx-link is-danger ppp__remove" @click="emit('remove')">
      <ElIcon><Delete /></ElIcon>
      删除字段
    </button>
  </div>
</template>

<style scoped lang="scss">
.ppp {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.ppp__head {
  display: flex;
  gap: 8px;
  align-items: center;
}

.ppp__close {
  margin-left: auto;
}

.ppp__locked {
  padding: 8px 12px;
  margin: 0;
  font-size: 13px;
  color: var(--at-muted);
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}

.ppp__field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.ppp__label {
  font-size: 13px;
  font-weight: 500;
  color: var(--at-text);
}

.ppp__hint {
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-faint);

  &.is-error {
    color: var(--at-red);
  }
}

.ppp__mono :deep(.el-input__inner) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
}

.ppp__opt {
  display: flex;
  gap: 8px;
  align-items: center;

  small {
    margin-left: auto;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}

.ppp__col {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 104px 28px;
  gap: 8px;
  align-items: center;
}

.ppp__add {
  align-self: flex-start;
}

.ppp__switch {
  display: flex;
  gap: 16px;
  align-items: flex-start;
  justify-content: space-between;
  padding-top: 16px;
  border-top: 1px solid var(--at-line-soft);

  > div {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }

  .el-switch {
    flex: 0 0 auto;
  }
}

.ppp__remove {
  align-self: flex-start;
  padding-top: 16px;
  margin-top: 0;
  width: 100%;
  border-top: 1px solid var(--at-line-soft);
  border-radius: 0;
}
</style>
