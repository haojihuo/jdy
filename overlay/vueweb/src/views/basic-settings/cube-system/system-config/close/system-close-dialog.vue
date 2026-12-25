<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type SystemConfigItem,
  extractSystemAppErrorMessage,
  isSystemAppAuthError,
} from '@/service/api/system-app';
import { closeSystem, destroySystem, fetchCloseImpact, reopenSystem } from '@/service/api/system-close';
import { useAuthStore } from '@/store/modules/auth';
import ImpactList from './impact-list.vue';
import {
  CONFIRM_TEXT,
  type CloseImpact,
  type SystemCloseAction,
  confirmTextMatches,
  contentText,
  isOutcomeUnknown,
  isStateChanged,
  keepText,
  visibleRows,
} from './system-close-model';

defineOptions({ name: 'SystemCloseDialog' });

const emit = defineEmits<{ changed: [] }>();

const authStore = useAuthStore();

const visible = ref(false);
const action = ref<SystemCloseAction>('close');
/** 删除分两步：1 看影响，2 打确认文字 */
const step = ref<1 | 2>(1);
const target = ref<SystemConfigItem | null>(null);
const impact = ref<CloseImpact | null>(null);
const impactLoading = ref(false);
const impactError = ref('');
const typed = ref('');
const submitError = ref('');
const submitting = ref(false);
const inputRef = ref<{ focus: () => void } | null>(null);
let opened = 0;

const title = computed(() => {
  const name = `「${target.value?.name ?? ''}」`;
  if (action.value === 'close') return `关闭${name}`;
  if (action.value === 'reopen') return `恢复${name}`;
  return step.value === 1 ? `删除${name}` : `再次确认删除${name}`;
});

const confirmLabel = computed(() => {
  if (action.value === 'close') return '关闭系统';
  if (action.value === 'reopen') return '恢复';
  return step.value === 1 ? '继续删除' : '确认删除';
});

const autoRows = computed(() => visibleRows(impact.value?.auto ?? []));
const yourRows = computed(() => visibleRows(impact.value?.yours ?? []));

/** 不能继续删除的原因；空 = 可以继续 */
const deleteBlock = computed(() => {
  if (!impact.value) return '';
  if (!impact.value.canDestroy) return '只有企业超级管理员可以删除';
  return impact.value.summary?.closed === false ? '这个系统还在使用中，请先关闭' : '';
});

const confirmDisabled = computed(() => {
  if (action.value === 'reopen') return false;
  if (impactLoading.value) return true;
  // 查不到影响不挡关闭；删除必须先看到影响
  if (action.value === 'close') return false;
  if (!impact.value || deleteBlock.value) return true;
  return step.value === 2 && !confirmTextMatches(typed.value);
});

async function handleAuthError(error: unknown): Promise<boolean> {
  if (!isSystemAppAuthError(error)) return false;
  visible.value = false;
  ElMessage.warning('登录已失效，请重新登录');
  await authStore.resetStore();
  return true;
}

async function loadImpact() {
  const id = target.value?.id;
  if (!id) return;
  const mine = opened;
  impactLoading.value = true;
  impactError.value = '';
  try {
    const data = await fetchCloseImpact(id);
    if (mine === opened) impact.value = data;
  } catch (error) {
    if (mine !== opened || (await handleAuthError(error))) return;
    impactError.value = extractSystemAppErrorMessage(error);
  } finally {
    if (mine === opened) impactLoading.value = false;
  }
}

function open(next: SystemCloseAction, item: SystemConfigItem) {
  if (submitting.value) return;
  opened += 1;
  action.value = next;
  target.value = item;
  step.value = 1;
  impact.value = null;
  impactLoading.value = false;
  impactError.value = '';
  typed.value = '';
  submitError.value = '';
  visible.value = true;
  if (next !== 'reopen') loadImpact();
}

function finish() {
  visible.value = false;
  emit('changed');
}

async function run(item: SystemConfigItem) {
  if (action.value === 'close') {
    await closeSystem(item.id);
    ElMessage.success(`「${item.name}」已关闭，在「已关闭」里可以找到`);
  } else if (action.value === 'reopen') {
    await reopenSystem(item.id);
    ElMessage.success(`「${item.name}」已恢复`);
  } else {
    await destroySystem(item.id, typed.value);
    ElMessage.success(`「${item.name}」已删除`);
  }
}

async function onConfirm() {
  const item = target.value;
  // 弹窗收起的动画里按钮还在，这时再点不算
  if (!item || !visible.value || submitting.value || confirmDisabled.value) return;
  if (action.value === 'delete' && step.value === 1) {
    step.value = 2;
    await nextTick();
    inputRef.value?.focus();
    return;
  }
  submitting.value = true;
  submitError.value = '';
  try {
    await run(item);
    finish();
  } catch (error) {
    if (await handleAuthError(error)) return;
    if (isOutcomeUnknown(error)) {
      ElMessage.warning('没有收到处理结果，已为您刷新列表，请看看是否已经生效');
      finish();
    } else if (isStateChanged(error)) {
      ElMessage.warning(extractSystemAppErrorMessage(error));
      finish();
    } else {
      submitError.value = extractSystemAppErrorMessage(error);
    }
  } finally {
    submitting.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="title"
    width="min(500px, calc(100vw - 32px))"
    class="system-close-dialog"
    append-to-body
    align-center
    :close-on-click-modal="false"
    :close-on-press-escape="!submitting"
    :show-close="!submitting"
  >
    <div class="max-h-60vh overflow-y-auto text-14px leading-24px">
      <p v-if="action === 'reopen'" class="m-0">
        恢复后，原来有权限的人可以继续使用，暂停的审批接着办。
      </p>

      <template v-else-if="action === 'close' || step === 1">
        <p v-if="action === 'close'" class="m-0">
          关闭后所有人都看不到、打不开它。数据全部保留，仍占用套餐的应用数、数据条数和空间，可以随时恢复。
        </p>
        <p v-if="impactLoading" class="m-0 mt-12px text-[var(--el-text-color-secondary)]">正在查看影响…</p>
        <div v-else-if="impactError" class="mt-12px" role="alert">
          <span class="text-[var(--el-color-warning)]">
            影响暂时查不到（{{ impactError }}）{{ action === 'close' ? '，仍可以关闭，请自行确认。' : '，查到后才能继续删除。' }}
          </span>
          <ElButton link type="primary" @click="loadImpact">重试</ElButton>
        </div>
        <template v-else-if="impact">
          <template v-if="action === 'delete'">
            <p class="m-0">将删除：{{ contentText(impact.summary) }}。</p>
            <p class="m-0">{{ keepText(impact.summary) }}</p>
          </template>
          <ImpactList :title="action === 'close' ? '关闭后会受影响的' : '一起停掉的'" :rows="autoRows" />
          <ImpactList title="要您自己处理的" :rows="yourRows" />
          <p
            v-if="!autoRows.length && !yourRows.length"
            class="m-0 mt-12px text-[var(--el-text-color-secondary)]"
          >
            没有在办的审批，也没有别的地方在用它。
          </p>
          <p v-if="action === 'delete' && deleteBlock" class="m-0 mt-12px text-[var(--el-color-danger)]" role="alert">
            {{ deleteBlock }}
          </p>
        </template>
      </template>

      <template v-else>
        <p class="m-0">{{ keepText(impact?.summary ?? null) }}请输入下面这句话：</p>
        <p class="m-0 mt-8px font-600">{{ CONFIRM_TEXT }}</p>
        <ElInput
          ref="inputRef"
          v-model="typed"
          class="mt-8px"
          maxlength="60"
          autocomplete="off"
          aria-label="照着上面这句话输入"
          placeholder="照着上面这句话输入"
          :disabled="submitting"
          @input="submitError = ''"
          @keydown.enter.prevent="onConfirm"
        />
      </template>
      <p v-if="submitError" class="m-0 mt-8px text-13px text-[var(--el-color-danger)]" role="alert">
        {{ submitError }}
      </p>
    </div>
    <template #footer>
      <ElButton :disabled="submitting" @click="visible = false">取消</ElButton>
      <ElButton
        :type="action === 'delete' ? 'danger' : 'primary'"
        :loading="submitting"
        :disabled="confirmDisabled"
        @click="onConfirm"
      >
        {{ confirmLabel }}
      </ElButton>
    </template>
  </ElDialog>
</template>
