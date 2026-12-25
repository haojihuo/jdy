<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接（后端版），替换原来存在浏览器本地的演示弹窗。
 * 能搭建这个应用的管理员可以生成、复制、停用 / 启用、删除链接；其他人打开只看到提示。
 * 拿到链接的人不用登录就能打开填写，提交的记录以生成链接的人名义保存，修改历史里来源显示「分享链接」。
 */
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { fetchCounterActive } from '@/service/api/counters';
import {
  type FormShareItem,
  buildFormShareUrl,
  createFormShare,
  deleteFormShare,
  fetchFormShares,
  formShareErrorMessage,
  setFormShareEnabled,
} from '@/service/api/jdy2-form-share';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'Jdy2ShareLinkDialog' });

const visible = defineModel<boolean>('visible', { required: true });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    formTitle?: string;
  }>(),
  { systemAppId: undefined, columnId: undefined, formTitle: '' },
);

const loading = ref(false);
const creating = ref(false);
const loadError = ref('');
const items = ref<FormShareItem[]>([]);
/** 有效期（天），0 = 长期有效 */
const expiresDays = ref(30);
/** 最多收几份，0 = 不限 */
const maxSubmissions = ref(0);

/** 这张表单有启用中的自动加减：外面的人填了会被拦，先说清楚 */
const counterActive = ref(false);

async function agreeCounter(): Promise<boolean> {
  if (!counterActive.value) return true;
  try {
    await ElMessageBox.confirm('这张表单设了「自动加减」，外面的人通过链接填的单子会提交不了。要收外部填写的，请另建一张表单。', '链接打得开，但是提交不了', {
      type: 'warning',
      confirmButtonText: '仍然继续',
      cancelButtonText: '取消',
    });
    return true;
  } catch {
    return false;
  }
}

const scopeReady = computed(
  () => Number(props.systemAppId) > 0 && Number(props.columnId) > 0,
);

const STATUS_TEXT: Record<string, string> = {
  active: '可用',
  disabled: '已停用',
  expired: '已过期',
  full: '份数已满',
};

function statusText(s: string): string {
  return STATUS_TEXT[s] || s;
}

function formatTime(iso: string | null): string {
  if (!iso) return '长期有效';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return iso;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

async function load(): Promise<void> {
  if (!scopeReady.value) return;
  loading.value = true;
  loadError.value = '';
  try {
    items.value = await fetchFormShares(Number(props.systemAppId), Number(props.columnId));
  } catch (error) {
    items.value = [];
    loadError.value = formShareErrorMessage(error, '读取分享链接失败');
  } finally {
    loading.value = false;
  }
}

async function create(): Promise<void> {
  if (!scopeReady.value || creating.value) return;
  if (!(await agreeCounter())) return;
  creating.value = true;
  try {
    const item = await createFormShare(Number(props.systemAppId), Number(props.columnId), {
      expires_in_days: expiresDays.value > 0 ? expiresDays.value : null,
      max_submissions: maxSubmissions.value > 0 ? maxSubmissions.value : null,
    });
    items.value = [item, ...items.value];
    await copy(item);
  } catch (error) {
    ElMessage.error(formShareErrorMessage(error, '生成分享链接失败'));
  } finally {
    creating.value = false;
  }
}

async function copy(item: FormShareItem): Promise<void> {
  const url = buildFormShareUrl(item.token);
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success('链接已复制');
  } catch {
    ElMessage.info(`请手动复制：${url}`);
  }
}

async function toggle(item: FormShareItem): Promise<void> {
  if (!item.enabled && !(await agreeCounter())) return;
  try {
    const next = await setFormShareEnabled(item.id, !item.enabled);
    items.value = items.value.map((i) => (i.id === item.id ? next : i));
    ElMessage.success(next.enabled ? '已启用' : '已停用，链接立即失效');
  } catch (error) {
    ElMessage.error(formShareErrorMessage(error, '操作失败'));
  }
}

async function remove(item: FormShareItem): Promise<void> {
  try {
    await ElMessageBox.confirm('删除后这个链接立即失效，已经收到的数据不受影响。确定删除？', '删除分享链接', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    await deleteFormShare(item.id);
    items.value = items.value.filter((i) => i.id !== item.id);
    ElMessage.success('已删除');
  } catch (error) {
    ElMessage.error(formShareErrorMessage(error, '删除失败'));
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    load().catch(() => undefined);
    counterActive.value = false;
    if (scopeReady.value) {
      fetchCounterActive(Number(props.systemAppId), Number(props.columnId)).then((on) => {
        counterActive.value = on;
      });
    }
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="分享链接"
    width="760px"
    :show-fullscreen="false"
    class="jdy2-share-link-dialog"
  >
    <p v-if="props.formTitle" class="jdy2-share-link-dialog__form-title">{{ props.formTitle }}</p>
    <p class="jdy2-share-link-dialog__hint">
      拿到链接的人不用登录就能填写提交。提交的记录以生成链接的人名义保存，修改历史里来源显示「分享链接」。
      选成员、选部门、选择数据、附件、图片这类需要登录的字段，链接里不显示。
    </p>

    <ElAlert v-if="counterActive" type="warning" show-icon :closable="false" class="mb-3" title="这张表单设了「自动加减」，外面的人填了会提交不了" description="要收外部填写的，请另建一张没有自动加减的表单。" />

    <div v-if="loadError" class="jdy2-share-link-dialog__error">{{ loadError }}</div>
    <template v-else>
      <div class="jdy2-share-link-dialog__create">
        <span>有效期</span>
        <ElSelect v-model="expiresDays" style="width: 120px">
          <ElOption :value="1" label="1 天" />
          <ElOption :value="7" label="7 天" />
          <ElOption :value="30" label="30 天" />
          <ElOption :value="90" label="90 天" />
          <ElOption :value="365" label="1 年" />
          <ElOption :value="0" label="长期有效" />
        </ElSelect>
        <span>最多收</span>
        <ElInputNumber v-model="maxSubmissions" :min="0" :max="100000" :step="10" controls-position="right" style="width: 130px" />
        <span class="jdy2-share-link-dialog__muted">份（0 = 不限）</span>
        <ElButton type="primary" :loading="creating" :disabled="!scopeReady" @click="create">生成链接并复制</ElButton>
      </div>

      <ElTable v-loading="loading" :data="items" size="small" empty-text="还没有分享链接" max-height="320">
        <ElTableColumn label="链接" min-width="220">
          <template #default="{ row }">
            <span class="jdy2-share-link-dialog__url">{{ buildFormShareUrl(row.token) }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="80">
          <template #default="{ row }">{{ statusText(row.status) }}</template>
        </ElTableColumn>
        <ElTableColumn label="有效期至" width="140">
          <template #default="{ row }">{{ formatTime(row.expires_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="已收" width="90">
          <template #default="{ row }">
            {{ row.submit_count }}{{ row.max_submissions ? ` / ${row.max_submissions}` : '' }}
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="170">
          <template #default="{ row }">
            <ElButton link type="primary" @click="copy(row)">复制</ElButton>
            <ElButton link @click="toggle(row)">{{ row.enabled ? '停用' : '启用' }}</ElButton>
            <ElButton link type="danger" @click="remove(row)">删除</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>
    <template #footer>
      <ElButton @click="visible = false">关闭</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.jdy2-share-link-dialog__form-title {
  margin: 0 0 8px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.jdy2-share-link-dialog__hint {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}

.jdy2-share-link-dialog__error {
  padding: 24px 0;
  color: var(--el-color-danger);
  text-align: center;
}

.jdy2-share-link-dialog__create {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  font-size: 13px;
}

.jdy2-share-link-dialog__muted {
  color: var(--el-text-color-secondary);
}

.jdy2-share-link-dialog__url {
  font-family: var(--el-font-family);
  font-size: 12px;
  word-break: break-all;
}
</style>
