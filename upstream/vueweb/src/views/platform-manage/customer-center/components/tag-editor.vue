<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElDialog, ElInput, ElMessage, ElOption, ElPopconfirm, ElSelect, ElTag } from 'element-plus';
import { createTag, deleteTag, fetchTags, setCustomerTags, writeErrorMessage } from '@/service/api/customer-center';
import { TAG_COLOR_OPTIONS, tagType } from '../customer-center-utils';

/**
 * 客户标签（X3：A2 C 组「跟进与标签」，L1，custops 记审计 tag.create / tag.delete / customer.tags.update）。
 * 勾选后整体替换这家客户的标签（最多 20 个）；也可以新建、移除平台级标签（移除会同时从所有客户上摘掉）。
 */
defineOptions({ name: 'CustomerCenterTagEditor' });

const props = defineProps<{ companyId: number; current: Api.CustomerCenter.Tag[] }>();
const emit = defineEmits<{ saved: [tags: Api.CustomerCenter.Tag[]] }>();
const open = defineModel<boolean>({ default: false });

const MAX_TAGS = 20;
const all = ref<Api.CustomerCenter.TagItem[]>([]);
const chosen = ref<number[]>([]);
const loading = ref(false);
const saving = ref(false);
const newName = ref('');
const newColor = ref<Api.CustomerCenter.TagColor>('default');
const creating = ref(false);

const tooMany = computed(() => chosen.value.length > MAX_TAGS);

async function load() {
  loading.value = true;
  try {
    all.value = await fetchTags();
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '标签加载失败'));
  } finally {
    loading.value = false;
  }
}

watch(open, (v) => {
  if (!v) return;
  chosen.value = props.current.map((t) => t.id);
  newName.value = '';
  void load();
});

async function addTag() {
  const name = newName.value.trim();
  if (!name) return;
  creating.value = true;
  try {
    const t = await createTag(name, newColor.value);
    all.value = [...all.value, t];
    if (!tooMany.value) chosen.value = [...chosen.value, t.id];
    newName.value = '';
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '新建标签失败'));
  } finally {
    creating.value = false;
  }
}

async function removeTag(t: Api.CustomerCenter.TagItem) {
  try {
    await deleteTag(t.id);
    all.value = all.value.filter((x) => x.id !== t.id);
    chosen.value = chosen.value.filter((id) => id !== t.id);
    ElMessage.success(`已移除标签「${t.name}」`);
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '移除标签失败'));
  }
}

async function save() {
  if (tooMany.value) return;
  saving.value = true;
  try {
    const tags = await setCustomerTags(props.companyId, chosen.value);
    ElMessage.success('标签已更新');
    emit('saved', tags);
    open.value = false;
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '标签更新失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="open" title="客户标签" width="560px" append-to-body>
    <div v-loading="loading" class="cc-tag-editor">
      <ElCheckboxGroup v-model="chosen" class="cc-tag-editor__list">
        <div v-for="t in all" :key="t.id" class="cc-tag-editor__row">
          <ElCheckbox :value="t.id">
            <ElTag size="small" :type="tagType(t.color)">{{ t.name }}</ElTag>
            <span class="cc-muted ml-6px">{{ t.customers ?? 0 }} 家</span>
          </ElCheckbox>
          <ElPopconfirm
            :title="`从全部 ${t.customers ?? 0} 家客户上摘掉并移除「${t.name}」？`"
            width="260"
            confirm-button-text="移除"
            cancel-button-text="取消"
            @confirm="removeTag(t)"
          >
            <template #reference>
              <ElButton link type="danger" size="small">移除</ElButton>
            </template>
          </ElPopconfirm>
        </div>
        <div v-if="!all.length && !loading" class="cc-muted">还没有标签，先在下面新建一个</div>
      </ElCheckboxGroup>
      <div class="cc-tag-editor__new">
        <ElInput v-model="newName" maxlength="20" show-word-limit placeholder="新标签名称" class="flex-1" @keyup.enter="addTag" />
        <ElSelect v-model="newColor" class="w-100px">
          <ElOption v-for="o in TAG_COLOR_OPTIONS" :key="o.value" :value="o.value" :label="o.text">
            <ElTag size="small" :type="o.type">{{ o.text }}</ElTag>
          </ElOption>
        </ElSelect>
        <ElButton :loading="creating" :disabled="!newName.trim()" @click="addTag">新建标签</ElButton>
      </div>
      <div v-if="tooMany" class="cc-tag-editor__warn">一家客户最多 {{ MAX_TAGS }} 个标签</div>
    </div>
    <template #footer>
      <ElButton @click="open = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="tooMany" @click="save">确定</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.cc-tag-editor__list {
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-height: 320px;
  overflow: auto;
}

.cc-tag-editor__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.cc-tag-editor__new {
  display: flex;
  gap: 8px;
  margin-top: 14px;
}

.cc-tag-editor__warn {
  margin-top: 8px;
  color: var(--el-color-danger);
  font-size: 12px;
}
</style>
