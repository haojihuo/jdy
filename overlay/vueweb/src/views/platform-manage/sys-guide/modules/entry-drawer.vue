<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElButton, ElDrawer, ElInput, ElMessage, ElMessageBox } from 'element-plus';
import {
  type GuideEntryDetail,
  type GuideEntryPayload,
  type GuideGapRow,
  type GuideRevisionRow,
  createGuideEntry,
  fetchGuideEntry,
  fetchGuideRevision,
  guideErrorCode,
  restoreGuideRevision,
  setGuideEntryStatus,
  updateGuideEntry,
} from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import ConflictDialog from './conflict-dialog.vue';
import EntryForm from './entry-form.vue';
import EntryView from './entry-view.vue';
import {
  diffPayloads,
  emptyPayload,
  formatTime,
  normalizePayload,
  validatePayload,
} from './guide-view';

/** 一条资料的查看 / 编辑 / 新增。由页面通过 show / create 打开；有改动时发 changed */
defineProps<{ modules: { module: string; module_label: string }[] }>();
const emit = defineEmits<{ changed: [] }>();

const open = ref(false);
const mode = ref<'view' | 'edit' | 'create'>('view');
const detail = ref<GuideEntryDetail | null>(null);
const form = ref<GuideEntryPayload>(emptyPayload());
const moduleKey = ref('');
const reason = ref('');
const gap = ref<GuideGapRow | null>(null);
const errors = ref<string[]>([]);
const loadError = ref('');
const loading = ref(false);
const saving = ref(false);
const conflictOpen = ref(false);
/** 换一条资料或放弃修改时 +1，让表单重建 */
const formKey = ref(0);
let baseline = '';
let loadToken = 0;

const title = computed(() => {
  if (mode.value === 'create') return '新增资料';
  const name = detail.value?.title ?? '';
  return mode.value === 'edit' ? `编辑：${name}` : name;
});

const snapshot = () => JSON.stringify([form.value, moduleKey.value]);

function startForm(payload: GuideEntryPayload) {
  form.value = payload;
  reason.value = '';
  errors.value = [];
  formKey.value += 1;
  baseline = snapshot();
}

async function load(id: number): Promise<boolean> {
  peek.value = null;
  loadToken += 1;
  const token = loadToken;
  loading.value = true;
  loadError.value = '';
  try {
    const d = await fetchGuideEntry(id);
    if (token !== loadToken) return false;
    detail.value = d;
    return true;
  } catch (e) {
    if (token === loadToken) loadError.value = jdy2ErrorMessage(e, '资料没有打开');
    return false;
  } finally {
    if (token === loadToken) loading.value = false;
  }
}

async function show(id: number, options: { edit?: boolean; conflict?: boolean } = {}) {
  detail.value = null;
  gap.value = null;
  mode.value = 'view';
  open.value = true;
  if (!(await load(id))) return;
  if (options.edit) startEdit();
  if (options.conflict && detail.value) conflictOpen.value = true;
}

function create(fromGap: GuideGapRow | null = null) {
  loadToken += 1;
  loading.value = false;
  loadError.value = '';
  detail.value = null;
  gap.value = fromGap;
  moduleKey.value = '';
  mode.value = 'create';
  startForm({ ...emptyPayload(), questions: fromGap ? [fromGap.question] : [] });
  open.value = true;
}

function startEdit() {
  if (!detail.value) return;
  startForm(normalizePayload(detail.value.entry));
  mode.value = 'edit';
}

async function canLeave(): Promise<boolean> {
  if (mode.value === 'view' || snapshot() === baseline) return true;
  return ElMessageBox.confirm('改动还没有保存，确定放弃？', '放弃修改', {
    type: 'warning',
    confirmButtonText: '放弃',
    cancelButtonText: '继续编辑',
  }).then(
    () => true,
    () => false,
  );
}

async function beforeClose(done: () => void) {
  if (!saving.value && (await canLeave())) done();
}

async function cancelEdit() {
  if (!(await canLeave())) return;
  if (mode.value === 'create') open.value = false;
  else mode.value = 'view';
}

/** 别人先保存了：刷新会丢掉这里的改动，让用户自己选时机 */
async function onStale(id: number) {
  try {
    await ElMessageBox.confirm(
      '这条资料刚被别人改过，你的改动没有保存。刷新后会显示最新内容，这里填的会清掉；可以先复制下来再刷新。',
      '资料已有更新',
      { type: 'warning', confirmButtonText: '刷新', cancelButtonText: '先不刷新' },
    );
  } catch {
    return;
  }
  if (await load(id)) startEdit();
}

async function save() {
  errors.value = validatePayload(form.value);
  if (mode.value === 'create' && !moduleKey.value) errors.value.unshift('请选择所属模块');
  if (errors.value.length) return;
  const body = {
    entry: form.value,
    reason: reason.value.trim() || undefined,
    gap_id: gap.value?.id,
  };
  const current = detail.value;
  saving.value = true;
  try {
    detail.value =
      mode.value === 'create'
        ? await createGuideEntry({ ...body, module: moduleKey.value })
        : await updateGuideEntry(current!.id, { ...body, version: current!.version });
    ElMessage.success(gap.value ? '已保存，这个问题标成已处理' : '已保存，下一次提问就会用上');
    gap.value = null;
    mode.value = 'view';
    emit('changed');
  } catch (e) {
    if (guideErrorCode(e) === 'GUIDE_STALE' && current) await onStale(current.id);
    else errors.value = [jdy2ErrorMessage(e, '保存失败，请稍后重试')];
  } finally {
    saving.value = false;
  }
}

/** 停用启用、还原：先确认，再用返回的最新内容刷新 */
async function act(
  confirm: { title: string; text: string; button: string },
  run: () => Promise<GuideEntryDetail>,
  done: string,
) {
  try {
    await ElMessageBox.confirm(confirm.text, confirm.title, {
      type: 'warning',
      confirmButtonText: confirm.button,
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  saving.value = true;
  try {
    detail.value = await run();
    peek.value = null;
    ElMessage.success(done);
    emit('changed');
  } catch (e) {
    if (guideErrorCode(e) === 'GUIDE_STALE' && detail.value) load(detail.value.id);
    ElMessage.error(jdy2ErrorMessage(e, '操作没有成功'));
  } finally {
    saving.value = false;
  }
}

/** 展开看某个历史版本和现在差在哪 */
const peek = ref<{ id: number; diffs: ReturnType<typeof diffPayloads> } | null>(null);
async function togglePeek(r: GuideRevisionRow) {
  const d = detail.value;
  if (!d) return;
  if (peek.value?.id === r.id) {
    peek.value = null;
    return;
  }
  try {
    const old = await fetchGuideRevision(d.id, r.id);
    peek.value = {
      id: r.id,
      diffs: diffPayloads(normalizePayload(d.entry), normalizePayload(old.entry)),
    };
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '历史版本没有打开'));
  }
}

function toggleStatus() {
  const d = detail.value;
  if (!d) return;
  const off = d.status === 'active';
  act(
    off
      ? { title: '停用资料', text: '停用后回答问题时不再用它，随时可以启用。', button: '停用' }
      : { title: '启用资料', text: '启用后回答问题时会用到它。', button: '启用' },
    () => setGuideEntryStatus(d.id, off ? 'disabled' : 'active', d.version),
    off ? '已停用' : '已启用',
  );
}

function restore(r: GuideRevisionRow) {
  const d = detail.value;
  if (!d) return;
  act(
    {
      title: '还原历史版本',
      text: `把内容换回 ${formatTime(r.created_at)} 修改之前的样子？现在的内容会存进历史版本。`,
      button: '还原',
    },
    () => restoreGuideRevision(d.id, r.id, d.version, `还原到 ${formatTime(r.created_at)} 修改前`),
    '已还原',
  );
}

function onResolved(d: GuideEntryDetail) {
  detail.value = d;
  emit('changed');
}

defineExpose({ show, create });
</script>

<template>
  <ElDrawer
    v-model="open"
    :title="title"
    size="680px"
    append-to-body
    :close-on-click-modal="mode === 'view'"
    :before-close="beforeClose"
  >
    <div v-loading="loading" class="min-h-160px">
      <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" />

      <template v-else-if="mode === 'view' && detail">
        <ElAlert v-if="detail.has_pending" type="warning" :closable="false" class="mb-3">
          <template #title>
            系统更新带来了新版内容，需要你选用哪一版。
            <ElButton link type="primary" @click="conflictOpen = true">对比并选择</ElButton>
          </template>
        </ElAlert>
        <EntryView :detail="detail" />
        <section v-if="detail.revisions.length" class="revisions">
          <h4>历史版本</h4>
          <template v-for="r in detail.revisions" :key="r.id">
            <div class="revisions__row">
              <span>{{ formatTime(r.created_at) }}</span>
              <span>{{ r.actor_name || '—' }}</span>
              <span class="revisions__reason">{{ r.reason || '没有写说明' }}</span>
              <ElButton link type="primary" size="small" @click="togglePeek(r)">
                {{ peek?.id === r.id ? '收起' : '看差别' }}
              </ElButton>
              <ElButton
                v-if="detail.status !== 'removed'"
                link
                type="primary"
                size="small"
                :disabled="saving"
                @click="restore(r)"
              >
                还原到这次修改前
              </ElButton>
            </div>
            <div v-if="peek?.id === r.id" class="revisions__diff">
              <p v-if="!peek.diffs.length">和现在的内容一样</p>
              <dl v-for="x in peek.diffs" :key="x.key">
                <dt>{{ x.label }}</dt>
                <dd>当时：{{ x.code.map((l) => l.text).join('\n') || '（空）' }}</dd>
                <dd>现在：{{ x.mine.map((l) => l.text).join('\n') || '（空）' }}</dd>
              </dl>
            </div>
          </template>
        </section>
      </template>

      <template v-else-if="mode !== 'view'">
        <ElAlert v-if="gap" type="info" :closable="false" class="mb-3">
          <template #title>正在补这个问题的资料：{{ gap.question }}</template>
          <div v-if="gap.note">用户说：{{ gap.note }}</div>
        </ElAlert>
        <EntryForm
          :key="formKey"
          v-model="form"
          v-model:module="moduleKey"
          :modules="modules"
          :creating="mode === 'create'"
        />
      </template>
    </div>

    <template #footer>
      <template v-if="mode === 'view'">
        <template v-if="detail && detail.status !== 'removed'">
          <ElButton :loading="saving" @click="toggleStatus">
            {{ detail.status === 'active' ? '停用' : '启用' }}
          </ElButton>
          <ElButton type="primary" :disabled="saving" @click="startEdit">编辑</ElButton>
        </template>
      </template>
      <div v-else class="drawer-save">
        <ElAlert v-if="errors.length" type="error" :closable="false">
          <div v-for="e in errors" :key="e">{{ e }}</div>
        </ElAlert>
        <div class="drawer-save__row">
          <ElInput
            v-if="mode === 'edit'"
            v-model="reason"
            maxlength="300"
            placeholder="改了什么（选填，记进历史版本）"
          />
          <span v-else class="flex-1" />
          <ElButton :disabled="saving" @click="cancelEdit">取消</ElButton>
          <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
        </div>
      </div>
    </template>
  </ElDrawer>

  <ConflictDialog
    v-if="detail?.pending"
    v-model="conflictOpen"
    :detail="detail"
    @resolved="onResolved"
  />
</template>

<style scoped lang="scss">
.revisions {
  margin-top: 20px;
  padding-top: 14px;
  border-top: 1px solid var(--el-border-color-lighter);
  font-size: 13px;

  h4 {
    margin: 0 0 6px;
    font-weight: 600;
  }
}

.revisions__row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 5px 0;
}

.revisions__diff {
  margin: 4px 0 10px;
  padding: 10px 12px;
  border-radius: 6px;
  background: var(--el-fill-color-light);

  dl,
  p {
    margin: 0 0 8px;
  }

  dt {
    font-weight: 600;
  }

  dd {
    margin: 2px 0 0;
    white-space: pre-wrap;
  }
}

.revisions__reason {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.drawer-save {
  display: flex;
  flex-direction: column;
  gap: 10px;
  text-align: left;
}

.drawer-save__row {
  display: flex;
  gap: 10px;

  .el-button {
    margin-left: 0;
  }
}
</style>
