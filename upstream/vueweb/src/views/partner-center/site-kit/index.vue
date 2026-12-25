<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElRadioButton,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import type { KitKind, KitMe, KitPackageSummary } from '@/service/api/site-kit';
import { kitErrorText, siteKitApi, toKitError } from '@/service/api/site-kit';
import KitEditor from './components/kit-editor.vue';
import { type ListingGate, listingGateOf } from './components/listing-gate';
import { fetchPartnerMarketOverview } from '@/service/api/market-partner';
import { fmtTime } from './components/kit-view';

/**
 * Q2 · 伙伴中心「素材工具」（契约 product/29 Q2 / J2 / J3）：服务商在线做官网主题和区块，检查、预览后提交到应用市场上架。
 * 列表 + 编辑器同页（编辑器是子组件）。菜单 / 路由 meta 由 Q5 注入（见 product/site-handoff/Q2.md §5）。
 */
defineOptions({ name: 'PartnerCenterSiteKit' });

const me = ref<KitMe | null>(null);
const denied = ref('');
const items = ref<KitPackageSummary[]>([]);
const loading = ref(false);
const editingId = ref(0);
/** F3：应用市场上架开关 / 资格（取不到为 null，不拦） */
const gate = ref<ListingGate | null>(null);

async function loadGate(): Promise<void> {
  try {
    gate.value = listingGateOf(await fetchPartnerMarketOverview());
  } catch {
    gate.value = null;
  }
}

async function load(): Promise<void> {
  loading.value = true;
  try {
    me.value = await siteKitApi.me();
    loadGate();
    items.value = (await siteKitApi.list()).items;
    denied.value = '';
  } catch (e) {
    const err = toKitError(e);
    if (err.status === 403 || err.status === 503) denied.value = kitErrorText(err);
    else ElMessage.error(kitErrorText(err));
  } finally {
    loading.value = false;
  }
}

// ---------------------------------------------------------------- 新建
const createOpen = ref(false);
const form = reactive<{ kind: KitKind; key: string; name: string; from: 'blank' | 'example' }>({ kind: 'section', key: '', name: '', from: 'example' });
const creating = ref(false);

function keyHint(): string {
  return form.kind === 'theme' ? '小写字母开头，可用小写字母、数字、-，2–20 位' : '小写字母开头，可用小写字母、数字、_，2–20 位';
}

async function create(): Promise<void> {
  const re = form.kind === 'theme' ? /^[a-z][a-z0-9-]{1,19}$/ : /^[a-z][a-z0-9_]{1,19}$/;
  if (!re.test(form.key)) return void ElMessage.warning(keyHint());
  if (!form.name.trim()) return void ElMessage.warning('请填写名称');
  creating.value = true;
  try {
    const p = await siteKitApi.create({ ...form, name: form.name.trim() });
    createOpen.value = false;
    editingId.value = p.id;
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  } finally {
    creating.value = false;
  }
}

// ---------------------------------------------------------------- 导入 / 删除
const fileInput = ref<HTMLInputElement | null>(null);

async function onImport(ev: Event): Promise<void> {
  const input = ev.target as HTMLInputElement;
  const f = input.files?.[0];
  input.value = '';
  if (!f) return;
  if (f.size > 5 * 1024 * 1024) return void ElMessage.warning('zip 不能超过 5MB');
  try {
    const p = await siteKitApi.importZip(f);
    ElMessage.success(`已导入「${p.name}」`);
    editingId.value = p.id;
  } catch (e) {
    const err = toKitError(e);
    const first = (err.data as { errors?: { message: string }[] } | null)?.errors?.[0]?.message;
    ElMessage.error(first || kitErrorText(err));
  }
}

async function remove(row: KitPackageSummary): Promise<void> {
  try {
    await ElMessageBox.confirm(`删除素材包「${row.name}」？已提交过的版本记录会保留。`, '删除', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await siteKitApi.remove(row.id);
    await load();
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  }
}

function closeEditor(): void {
  editingId.value = 0;
  load();
}

onMounted(load);
</script>

<template>
  <div class="site-kit-page">
    <KitEditor v-if="editingId" :id="editingId" :me="me" :gate="gate" @close="closeEditor" />

    <template v-else>
      <ElAlert v-if="denied" type="warning" :closable="false" :title="denied" show-icon />

      <ElCard v-else shadow="never">
        <template #header>
          <div class="hd">
            <div>
              <b>官网素材制作</b>
              <span class="sub">在线制作官网主题和区块，检查、预览后提交到应用市场上架</span>
            </div>
            <div>
              <ElButton @click="fileInput?.click()">导入 zip</ElButton>
              <ElButton type="primary" @click="createOpen = true">新建素材</ElButton>
              <input ref="fileInput" type="file" accept=".zip,application/zip" hidden @change="onImport" />
            </div>
          </div>
        </template>

        <ElAlert
          v-if="gate"
          :type="gate.blocked ? 'warning' : 'info'"
          :closable="false"
          show-icon
          :title="gate.title"
          :description="gate.detail"
          style="margin-bottom: 10px"
        />
        <ElAlert
          v-if="!gate?.listingClosed"
          type="info"
          :closable="false"
          show-icon
          title="官网主题 / 区块请只在这里制作和提交；不要在应用市场「商品管理」里直接上传素材包（版本标识会冲突，也不会装进官网渲染器）。首次提交后，到「商品管理」补齐截图和价格再提审。"
          style="margin-bottom: 10px"
        />
        <ElTable v-loading="loading" :data="items" size="small">
          <ElTableColumn label="名称" min-width="160">
            <template #default="{ row }">
              <a class="link" @click="editingId = row.id">{{ row.name }}</a>
            </template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="80">
            <template #default="{ row }">{{ row.kind === 'theme' ? '主题' : '区块' }}</template>
          </ElTableColumn>
          <ElTableColumn prop="key" label="标识" width="160" />
          <ElTableColumn label="最近检查" width="160">
            <template #default="{ row }">
              <ElTag v-if="!row.last_check" type="info" size="small">未检查</ElTag>
              <ElTag v-else-if="row.last_check.ok" type="success" size="small">通过 · {{ row.last_check.warnings }} 条提醒</ElTag>
              <ElTag v-else type="danger" size="small">{{ row.last_check.errors }} 个错误</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="更新时间" width="160">
            <template #default="{ row }">{{ fmtTime(row.updated_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="140">
            <template #default="{ row }">
              <ElButton link type="primary" @click="editingId = row.id">编辑</ElButton>
              <ElButton link type="danger" @click="remove(row)">删除</ElButton>
            </template>
          </ElTableColumn>
          <template #empty>
            <ElEmpty description="还没有素材，点「新建素材」从示例开始" />
          </template>
        </ElTable>
      </ElCard>
    </template>

    <ElDialog v-model="createOpen" title="新建素材" width="460px">
      <ElForm label-width="80px">
        <ElFormItem label="类型">
          <ElRadioGroup v-model="form.kind">
            <ElRadioButton value="section">区块</ElRadioButton>
            <ElRadioButton value="theme">主题</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem label="标识">
          <ElInput v-model="form.key" maxlength="20" :placeholder="keyHint()" />
        </ElFormItem>
        <ElFormItem label="名称">
          <ElInput v-model="form.name" maxlength="20" placeholder="客户在市场里看到的名字" />
        </ElFormItem>
        <ElFormItem label="起点">
          <ElRadioGroup v-model="form.from">
            <ElRadioButton value="example">从示例开始</ElRadioButton>
            <ElRadioButton value="blank">空白</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="create">创建</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.site-kit-page { padding: 12px; }
.hd { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
.sub { margin-left: 12px; color: var(--el-text-color-secondary); font-size: 13px; }
.link { color: var(--el-color-primary); cursor: pointer; }
</style>
