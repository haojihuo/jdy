<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { VueDraggable } from 'vue-draggable-plus';
import {
  ElButton,
  ElColorPicker,
  ElDatePicker,
  ElInput,
  ElInputNumber,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSlider,
  ElSwitch,
  ElTooltip,
} from 'element-plus';
import type { JsonSchema, LibraryItemDto } from '@/service/api/website';
import type { PageTreeNode } from '../website-view';
import { LIBRARY_ALIGN_KEY, LIBRARY_PICK_KEY } from '../library/library-view';
import { libraryItemOf } from './asset-cache';
import ImageInput from './image-input.vue';
import LinkInput from './link-input.vue';
import RichtextInput from './richtext-input.vue';
import {
  defaultValue,
  enumOptions,
  fieldHelp,
  fieldLabel,
  fieldPlaceholder,
  fieldWidget,
  itemSummary,
  orderedKeys,
  resolveSchema,
} from './schema-utils';

/**
 * 企业官网 S3：按 JSON Schema 渲染一个参数（递归：object 分组、array 卡片列表）。
 * 值直接读写 owner[name]（owner 是编辑器里的响应式草稿），改了就 emit('change') 一路冒泡到编辑器做保存 / 预览。
 */
defineOptions({ name: 'SchemaField' });

const props = withDefaults(
  defineProps<{
    schema: JsonSchema;
    root: JsonSchema;
    owner: Record<string, unknown> | unknown[];
    name: string | number;
    path: string;
    pages: PageTreeNode[];
    errors: Record<string, string>;
    required?: boolean;
    /** 数组项里的单值（不显示标签） */
    bare?: boolean;
  }>(),
  { required: false, bare: false },
);

const emit = defineEmits<{ change: [] }>();

const s = computed(() => resolveSchema(props.schema, props.root));
const keyName = computed(() => (typeof props.name === 'string' ? props.name : ''));
const widget = computed(() => fieldWidget(s.value, keyName.value));
const label = computed(() => fieldLabel(s.value, keyName.value || `第 ${Number(props.name) + 1} 项`));
const help = computed(() => fieldHelp(s.value));
const placeholder = computed(() => fieldPlaceholder(s.value) || (s.value.description && s.value.description.length <= 30 ? s.value.description : ''));
const options = computed(() => enumOptions(s.value));
const error = computed(() => props.errors[props.path] || '');

const bag = computed(() => props.owner as unknown as Record<string | number, unknown>);

/** 写回：对象里的非必填字段清空 = 删掉这个键（不往配置里塞空串，免得服务端按格式校验空值） */
function write(v: unknown): void {
  const owner = bag.value;
  const empty = v === '' || v === null || v === undefined;
  if (empty && !Array.isArray(props.owner) && !props.required) delete owner[props.name];
  else owner[props.name] = v;
  emit('change');
}

const value = computed<unknown>({
  get: () => bag.value[props.name],
  set: (v) => write(v),
});

const str = computed<string>({
  get: () => (typeof value.value === 'string' ? value.value : value.value == null ? '' : String(value.value)),
  set: (v) => {
    value.value = v;
  },
});
const num = computed<number | undefined>({
  get: () => (typeof value.value === 'number' ? value.value : undefined),
  set: (v) => {
    value.value = v ?? null;
  },
});
const sliderNum = computed<number | number[]>({
  get: () => (typeof value.value === 'number' ? value.value : (s.value.default as number | undefined) ?? s.value.minimum ?? 0),
  set: (v) => {
    value.value = Array.isArray(v) ? v[0] : v;
  },
});
const bool = computed<boolean>({
  get: () => (typeof value.value === 'boolean' ? value.value : s.value.default === true),
  set: (v) => {
    value.value = v;
  },
});
const choice = computed<string | number | boolean | undefined>({
  get: () => (value.value === undefined ? (s.value.default as string | number | boolean | undefined) : (value.value as string | number | boolean)),
  set: (v) => {
    value.value = v;
  },
});

/** 平台素材（product/50）只给大图类参数：logo、二维码这类不出现；首屏以外的横幅固定白字，默认只列配白字的图 */
const platformImage = computed(() => ['image', 'background_image', 'poster'].includes(keyName.value));
const onLibraryPick = inject(LIBRARY_PICK_KEY, null);
const libraryAlign = inject(LIBRARY_ALIGN_KEY, null);
function needsLeft(ref: unknown, name: string): boolean {
  const item = libraryAlign && typeof ref === 'string' ? libraryItemOf(ref) : null;
  return item ? libraryAlign!.needsLeft(item, name) : false;
}
const leftTip = computed(() => needsLeft(value.value, keyName.value));
/** 列表项折叠时看不到里面的提示，在标题旁显示一个小点 */
function itemNeedsLeft(item: unknown): boolean {
  return Boolean(item) && typeof item === 'object' && !Array.isArray(item) && needsLeft((item as Record<string, unknown>).image, 'image');
}
function pickedLibrary(item: LibraryItemDto, previous: string): void {
  onLibraryPick?.({ item, previous, owner: bag.value, name: keyName.value });
  emit('change');
}

/**
 * object / array 没值时先给一个「游离」的缺省值显示，真改了才挂回 owner（只看不改不会往配置里加键）。
 */
let detachedObject: Record<string, unknown> | null = null;
let detachedList: unknown[] | null = null;
const objectValue = computed<Record<string, unknown>>(() => {
  const v = bag.value[props.name];
  if (v && typeof v === 'object' && !Array.isArray(v)) return v as Record<string, unknown>;
  if (!detachedObject) {
    const d = defaultValue(s.value, props.root);
    detachedObject = d && typeof d === 'object' && !Array.isArray(d) ? (d as Record<string, unknown>) : {};
    // 缺省值里的空串 / null 不带进配置
    Object.keys(detachedObject).forEach((k) => {
      const x = detachedObject![k];
      if (x === '' || x === null || (Array.isArray(x) && x.length === 0)) delete detachedObject![k];
    });
  }
  return detachedObject;
});
function onObjectChange(): void {
  if (bag.value[props.name] !== objectValue.value) bag.value[props.name] = objectValue.value;
  emit('change');
}
function attachList(list: unknown[]): void {
  if (bag.value[props.name] !== list) bag.value[props.name] = list;
}
const listValue = computed<unknown[]>({
  get: () => {
    const v = bag.value[props.name];
    if (Array.isArray(v)) return v;
    if (!detachedList) detachedList = [];
    return detachedList;
  },
  set: (v) => {
    bag.value[props.name] = v;
    emit('change');
  },
});

const itemSchema = computed(() => resolveSchema(s.value.items || {}, props.root));
const maxItems = computed(() => (typeof s.value.maxItems === 'number' ? s.value.maxItems : 50));
const minItems = computed(() => (typeof s.value.minItems === 'number' ? s.value.minItems : 0));
const isInteger = computed(() => (Array.isArray(s.value.type) ? s.value.type.includes('integer') : s.value.type === 'integer'));

// 列表项稳定 key（对象项用 WeakMap 记，基础类型用下标）
const ids = new WeakMap<object, number>();
let seq = 0;
function itemKey(item: unknown, i: number): string | number {
  if (item && typeof item === 'object') {
    if (!ids.has(item)) ids.set(item, ++seq);
    return `o${ids.get(item)}`;
  }
  return `i${i}`;
}

const open = ref<Set<unknown>>(new Set());
function toggle(item: unknown): void {
  const next = new Set(open.value);
  if (next.has(item)) next.delete(item);
  else next.add(item);
  open.value = next;
}

function addItem(): void {
  if (listValue.value.length >= maxItems.value) return;
  const item = defaultValue(itemSchema.value, props.root);
  attachList(listValue.value);
  listValue.value.push(item);
  if (item && typeof item === 'object') open.value = new Set([...open.value, item]);
  emit('change');
}
function removeItem(i: number): void {
  if (listValue.value.length <= minItems.value) return;
  attachList(listValue.value);
  listValue.value.splice(i, 1);
  emit('change');
}
function moveItem(i: number, d: number): void {
  const j = i + d;
  if (j < 0 || j >= listValue.value.length) return;
  const arr = listValue.value;
  attachList(arr);
  [arr[i], arr[j]] = [arr[j], arr[i]];
  emit('change');
}

const tags = computed<string[]>({
  get: () => (Array.isArray(value.value) ? (value.value as unknown[]).map((x) => String(x)) : []),
  set: (v) => {
    value.value = v.slice(0, maxItems.value);
  },
});
</script>

<template>
  <div class="sf" :class="[`sf--${widget}`, { 'sf--error': error }]">
    <!-- 分组 -->
    <template v-if="widget === 'object'">
      <fieldset class="sf-group">
        <legend v-if="!props.bare" class="sf-group__title">{{ label }}</legend>
        <p v-if="help" class="sf-help">{{ help }}</p>
        <SchemaField
          v-for="k in orderedKeys(s)"
          :key="k"
          :schema="s.properties![k]"
          :root="props.root"
          :owner="objectValue"
          :name="k"
          :path="props.path ? `${props.path}.${k}` : k"
          :pages="props.pages"
          :errors="props.errors"
          :required="(s.required || []).includes(k)"
          @change="onObjectChange"
        />
      </fieldset>
    </template>

    <!-- 卡片列表 -->
    <template v-else-if="widget === 'list'">
      <div class="sf-label">
        <span>{{ label }}</span>
        <span class="sf-count">{{ listValue.length }}{{ s.maxItems ? ` / ${s.maxItems}` : '' }}</span>
      </div>
      <p v-if="help" class="sf-help">{{ help }}</p>
      <VueDraggable v-model="listValue" :animation="150" handle=".sf-item__drag" class="sf-list">
        <div v-for="(item, i) in listValue" :key="itemKey(item, i)" class="sf-item">
          <div class="sf-item__head">
            <span class="sf-item__drag" title="拖动排序">⋮⋮</span>
            <span class="sf-item__name" @click="toggle(item)">{{ itemSummary(item, i) }}</span>
            <ElTooltip v-if="itemNeedsLeft(item) && !open.has(item)" content="这张图适合文字靠左，点开可以一键改" placement="top"><button type="button" class="sf-item__dot" aria-label="这张图适合文字靠左，点开查看" @click="toggle(item)" /></ElTooltip>
            <ElTooltip content="上移" placement="top"><button type="button" class="sf-icon" @click="moveItem(i, -1)">▲</button></ElTooltip>
            <ElTooltip content="下移" placement="top"><button type="button" class="sf-icon" @click="moveItem(i, 1)">▼</button></ElTooltip>
            <button type="button" class="sf-icon sf-icon--danger" :disabled="listValue.length <= minItems" title="删除" @click="removeItem(i)">✕</button>
          </div>
          <div v-if="open.has(item) || !(item && typeof item === 'object')" class="sf-item__body">
            <SchemaField
              :schema="itemSchema"
              :root="props.root"
              :owner="listValue"
              :name="i"
              :path="`${props.path}.${i}`"
              :pages="props.pages"
              :errors="props.errors"
              bare
              @change="attachList(listValue); emit('change')"
            />
          </div>
        </div>
      </VueDraggable>
      <ElButton class="w-full" size="small" :disabled="listValue.length >= maxItems" @click="addItem">+ 添加{{ itemSchema.title || '一项' }}</ElButton>
    </template>

    <!-- 单值 -->
    <template v-else>
      <div class="sf-label">
        <span v-if="!props.bare">{{ label }}<em v-if="props.required" class="sf-req">*</em></span>
        <span v-if="widget !== 'richtext' && s.maxLength && typeof value === 'string'" class="sf-count">{{ Array.from(str).length }} / {{ s.maxLength }}</span>
      </div>
      <ElInput v-if="widget === 'text' || widget === 'email' || widget === 'tel'" v-model="str" :placeholder="placeholder" :maxlength="s.maxLength" clearable />
      <ElInput
        v-else-if="widget === 'textarea'"
        v-model="str"
        type="textarea"
        :autosize="{ minRows: 2, maxRows: 8 }"
        :placeholder="placeholder"
        :maxlength="s.maxLength"
      />
      <RichtextInput v-else-if="widget === 'richtext'" v-model="str" :placeholder="placeholder" />
      <ImageInput v-else-if="widget === 'image'" v-model="str" :compact="props.bare" :platform="platformImage" :platform-text="keyName === 'background_image' ? 'light' : ''" :left-tip="leftTip" @library="pickedLibrary" @to-left="libraryAlign?.toLeft()" />
      <ImageInput v-else-if="widget === 'file'" v-model="str" kind="file" :compact="props.bare" />
      <div v-else-if="widget === 'color'" class="flex items-center gap-8px">
        <ElColorPicker v-model="str" :predefine="['#1F5FBF', '#F29B30', '#0F766E', '#111827', '#2563EB', '#DC2626']" />
        <ElInput v-model="str" class="w-120px" placeholder="#RRGGBB" maxlength="9" />
      </div>
      <LinkInput v-else-if="widget === 'link'" v-model="str" :pages="props.pages" :placeholder="placeholder" />
      <ElSelect v-else-if="widget === 'page'" v-model="str" class="w-full" clearable placeholder="选择本站页面">
        <ElOption v-for="p in props.pages" :key="p.key" :value="p.key" :label="`${p.depth ? '　' : ''}${p.title}`" />
      </ElSelect>
      <ElDatePicker v-else-if="widget === 'date'" v-model="str" type="date" value-format="YYYY-MM-DD" class="w-full" />
      <ElInputNumber
        v-else-if="widget === 'number'"
        v-model="num"
        :min="s.minimum"
        :max="s.maximum"
        :step="s.multipleOf || 1"
        :precision="isInteger ? 0 : undefined"
        controls-position="right"
        class="w-full"
      />
      <ElSlider v-else-if="widget === 'slider'" v-model="sliderNum" :min="s.minimum" :max="s.maximum" :step="s.multipleOf || 1" show-input size="small" />
      <ElSwitch v-else-if="widget === 'switch'" v-model="bool" />
      <ElRadioGroup v-else-if="widget === 'radio'" v-model="choice" size="small">
        <ElRadioButton v-for="o in options" :key="String(o.value)" :value="o.value">{{ o.label }}</ElRadioButton>
      </ElRadioGroup>
      <ElSelect v-else-if="widget === 'select'" v-model="choice" class="w-full">
        <ElOption v-for="o in options" :key="String(o.value)" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElSelect
        v-else-if="widget === 'tags'"
        v-model="tags"
        class="w-full"
        multiple
        filterable
        allow-create
        default-first-option
        :reserve-keyword="false"
        placeholder="输入后回车添加"
      />
      <div v-else-if="widget === 'images'" class="sf-images">
        <div v-for="(_, i) in listValue" :key="i" class="flex items-center gap-6px">
          <SchemaField :schema="itemSchema" :root="props.root" :owner="listValue" :name="i" :path="`${props.path}.${i}`" :pages="props.pages" :errors="props.errors" bare @change="attachList(listValue); emit('change')" />
          <button type="button" class="sf-icon sf-icon--danger" title="删除" @click="removeItem(i)">✕</button>
        </div>
        <ElButton size="small" :disabled="listValue.length >= maxItems" @click="addItem">+ 添加图片</ElButton>
      </div>
      <div v-else class="sf-unknown">这个参数暂不支持在这里修改（类型 {{ s.type || '未知' }}）</div>
      <p v-if="help && !props.bare" class="sf-help">{{ help }}</p>
    </template>
    <p v-if="error" class="sf-error">{{ error }}</p>
  </div>
</template>

<style scoped lang="scss">
.sf {
  margin-bottom: 14px;
}
.sf-label {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 13px;
  color: var(--el-text-color-regular);
  margin-bottom: 6px;
}
.sf-req {
  color: var(--el-color-danger);
  font-style: normal;
  margin-left: 2px;
}
.sf-count {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.sf-help {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin: 4px 0 0;
  line-height: 1.5;
}
.sf-error {
  font-size: 12px;
  color: var(--el-color-danger);
  margin-top: 4px;
}
.sf--error :deep(.el-input__wrapper),
.sf--error :deep(.el-textarea__inner) {
  box-shadow: 0 0 0 1px var(--el-color-danger) inset;
}
.sf-group {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 10px 10px 0;
  margin: 0;
}
.sf-group__title {
  font-size: 13px;
  font-weight: 600;
  padding: 0 4px;
}
.sf-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 6px;
}
.sf-item {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-bg-color);
}
.sf-item__head {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 6px 8px;
  font-size: 13px;
}
.sf-item__drag {
  cursor: grab;
  color: var(--el-text-color-placeholder);
  user-select: none;
}
.sf-item__dot {
  flex-shrink: 0;
  width: 16px;
  height: 16px;
  padding: 0;
  border: 4px solid transparent;
  border-radius: 50%;
  background: var(--el-color-warning) padding-box;
  cursor: pointer;
}
.sf-item__name {
  flex: 1;
  cursor: pointer;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.sf-item__body {
  padding: 4px 10px 0;
  border-top: 1px dashed var(--el-border-color-lighter);
}
.sf-icon {
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  font-size: 11px;
  padding: 0 3px;
  cursor: pointer;
  &:disabled {
    opacity: 0.3;
    cursor: not-allowed;
  }
}
.sf-icon--danger:hover {
  color: var(--el-color-danger);
}
.sf-images {
  display: flex;
  flex-direction: column;
  gap: 6px;
  :deep(.sf) {
    margin-bottom: 0;
  }
}
.sf-unknown {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
