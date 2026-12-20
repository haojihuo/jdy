<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckbox,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import { PartnerApiError } from '@/service/api/partner-core';
import type { PromoAdminTemplate, PromoVarMapItem } from '@/service/api/partner-promo';
import {
  createAdminPromoTemplate,
  fetchAdminPromoFileLink,
  fetchAdminPromoTemplate,
  fetchAdminPromoTemplates,
  fetchPromoEditorLink,
  listAdminPromoTemplate,
  previewAdminPromoTemplate,
  refreshAdminPromoPreview,
  syncAdminPromoTemplate,
  unlistAdminPromoTemplate,
  updateAdminPromoTemplate,
  uploadAdminPromoCover,
} from '@/service/api/partner-promo';

/**
 * 平台端「推广模板」（PV；routeKey platform-manage_partner-promo-templates）。
 * 流程：新建（上传底片）→ 在帧印编辑器里（新标签页）做模板并发布 → 回到这里「同步版本」读回变量 → 变量映射 →
 *       样例预览 → 上架（锁定版本与映射；可勾选夜间为全部服务商预生成）→ 下架。
 * 编辑器发布后的「返回」按钮会带 ?zy_template=&zy_version= 回到本页，这里自动同步并打开该模板。
 */
defineOptions({ name: 'PlatformPartnerPromoTemplates' });

const route = useRoute();
const router = useRouter();

const disabled = ref(false);
const loading = ref(false);
const items = ref<PromoAdminTemplate[]>([]);
const roles = ref<{ code: string; name: string }[]>([]);
const zyConfigured = ref(true);
const statusFilter = ref('');

const STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' | 'primary' }> = {
  DRAFT: { label: '草稿', type: 'info' },
  PREVIEWED: { label: '已预览', type: 'primary' },
  LISTED: { label: '已上架', type: 'success' },
  UNLISTED: { label: '已下架', type: 'warning' },
};
const PREVIEW: Record<string, string> = { queued: '排队中', running: '生成中', succeeded: '已完成', failed: '失败' };

async function load() {
  loading.value = true;
  try {
    const r = await fetchAdminPromoTemplates(statusFilter.value ? { status: statusFilter.value } : {});
    items.value = r.items;
    roles.value = r.roles;
    zyConfigured.value = r.zhenyin_configured;
  } catch (e) {
    if (e instanceof PartnerApiError && e.code === 'FEATURE_DISABLED') disabled.value = true;
    else handlePartnerError(e, '模板列表加载失败');
  } finally {
    loading.value = false;
  }
}

function openTab(url: string) {
  window.open(url, '_blank', 'noopener');
}

// ---------------- 新建 ----------------
const createOpen = ref(false);
const creating = ref(false);
const createForm = reactive({
  title: '',
  aspect: '9:16',
  category: 'general',
  roles: [] as string[],
  mode: 'file' as 'file' | 'url',
  video_url: '',
});
const videoFile = ref<File | null>(null);
function onPickVideo(ev: Event) {
  videoFile.value = (ev.target as HTMLInputElement).files?.[0] ?? null;
}
async function submitCreate() {
  if (!createForm.title.trim()) return ElMessage.warning('请填写模板名称');
  if (createForm.mode === 'file' && !videoFile.value) return ElMessage.warning('请选择底片视频');
  if (createForm.mode === 'url' && !/^https:\/\//.test(createForm.video_url)) return ElMessage.warning('底片地址要以 https:// 开头');
  creating.value = true;
  try {
    const r = await createAdminPromoTemplate({
      title: createForm.title.trim(),
      aspect: createForm.aspect,
      category: createForm.category.trim() || 'general',
      roles: createForm.roles,
      video: createForm.mode === 'file' ? videoFile.value : null,
      video_url: createForm.mode === 'url' ? createForm.video_url : undefined,
    });
    createOpen.value = false;
    ElMessage.success('模板已创建，正在新标签页打开帧印编辑器；发布后点编辑器里的「返回」回到这里');
    if (r.editor_url) openTab(r.editor_url);
    await load();
    await openDetail(r.template.id);
  } catch (e) {
    handlePartnerError(e, '创建失败');
  } finally {
    creating.value = false;
  }
}

// ---------------- 详情 ----------------
const detailOpen = ref(false);
const detail = ref<PromoAdminTemplate | null>(null);
const map = ref<Record<string, PromoVarMapItem>>({});
const meta = reactive({ title: '', category: '', roles: [] as string[] });
const busy = ref('');
const previewSubject = ref<number | undefined>(undefined);
const precompute = ref(false);

function setDetail(t: PromoAdminTemplate) {
  detail.value = t;
  map.value = JSON.parse(JSON.stringify(t.var_map ?? {}));
  Object.assign(meta, { title: t.title, category: t.category, roles: [...t.roles] });
  precompute.value = t.precompute;
  const i = items.value.findIndex((x) => x.id === t.id);
  if (i >= 0) items.value[i] = { ...items.value[i], ...t };
}

async function openDetail(id: number) {
  try {
    setDetail(await fetchAdminPromoTemplate(id));
    detailOpen.value = true;
  } catch (e) {
    handlePartnerError(e, '模板加载失败');
  }
}

async function act(name: string, fn: () => Promise<PromoAdminTemplate>, ok?: string) {
  busy.value = name;
  try {
    setDetail(await fn());
    if (ok) ElMessage.success(ok);
  } catch (e) {
    if (e instanceof PartnerApiError && e.code === 'PROMO_MAP_INCOMPLETE') {
      const issues = ((e.data as { issues?: { message: string }[] })?.issues ?? []).map((x) => x.message).join('；');
      ElMessage.warning({ message: issues || e.message, duration: 6000 });
    } else {
      handlePartnerError(e, '操作失败');
    }
  } finally {
    busy.value = '';
  }
}

const mapDirty = computed(() => JSON.stringify(map.value) !== JSON.stringify(detail.value?.var_map ?? {}));
const metaDirty = computed(
  () =>
    !!detail.value &&
    (meta.title !== detail.value.title ||
      meta.category !== detail.value.category ||
      meta.roles.join(',') !== detail.value.roles.join(',')),
);

function sourcesFor(type: string) {
  return detail.value?.sources?.[type as 'text' | 'image' | 'audio'] ?? ['fixed', 'none'];
}
function sourceLabel(src: string) {
  return detail.value?.source_labels?.[src] ?? src;
}
function onSourceChange(key: string) {
  const m = map.value[key];
  if (m && m.source !== 'fixed') delete m.value;
  if (m) delete m.auto;
}

const editor = (mode: 'edit' | 'view') => async () => {
  if (!detail.value) return;
  busy.value = `editor-${mode}`;
  try {
    openTab((await fetchPromoEditorLink(detail.value.id, mode)).url);
  } catch (e) {
    handlePartnerError(e, '编辑器链接获取失败');
  } finally {
    busy.value = '';
  }
};

async function openFile(kind: 'preview' | 'cover') {
  if (!detail.value) return;
  try {
    openTab((await fetchAdminPromoFileLink(detail.value.id, kind)).url);
  } catch (e) {
    handlePartnerError(e, '链接获取失败');
  }
}

function onPickCover(ev: Event) {
  const f = (ev.target as HTMLInputElement).files?.[0];
  (ev.target as HTMLInputElement).value = '';
  if (f && detail.value) {
    const id = detail.value.id;
    act('cover', () => uploadAdminPromoCover(id, f), '封面已更新');
  }
}

async function doUnlist() {
  if (!detail.value) return;
  const id = detail.value.id;
  try {
    await ElMessageBox.confirm('下架后服务商不能再用这个模板生成；已生成的视频不受影响。', '下架模板', { type: 'warning' });
  } catch {
    return;
  }
  act('unlist', () => unlistAdminPromoTemplate(id), '已下架');
}

// ---------------- 编辑器发布后返回：?zy_template=&zy_version= ----------------
async function handleReturn() {
  const zy = String(route.query.zy_template ?? '');
  if (!/^[A-Za-z0-9_-]{1,64}$/.test(zy)) return;
  const query = { ...route.query };
  delete query.zy_template;
  delete query.zy_version;
  router.replace({ query });
  const t = items.value.find((x) => x.zy_template_id === zy);
  if (!t) return;
  await openDetail(t.id);
  await act('sync', () => syncAdminPromoTemplate(t.id), '已同步编辑器里发布的版本');
}

onMounted(async () => {
  await load();
  if (!disabled.value) await handleReturn();
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>推广模板</h2>
        <p>
          在帧印编辑器里做模板，变量按约定命名（partner_name、partner_logo、promo_url…）会自动识别；上架后服务商在「合作伙伴中心 · 推广」一键生成。
        </p>
      </div>
      <div class="pp-actions">
        <ElSelect v-model="statusFilter" clearable placeholder="全部状态" style="width: 130px" @change="load">
          <ElOption v-for="(v, k) in STATUS" :key="k" :label="v.label" :value="k" />
        </ElSelect>
        <ElButton type="primary" :disabled="disabled || !zyConfigured" @click="createOpen = true">新建模板</ElButton>
      </div>
    </div>

    <ElCard v-if="disabled" shadow="never"><ElEmpty description="推广视频功能暂未开放" /></ElCard>
    <template v-else>
      <ElAlert
        v-if="!zyConfigured"
        type="warning"
        :closable="false"
        show-icon
        title="帧印还没有配置（PROMO_ZHENYIN_BASE_URL / API Key），暂时不能新建模板"
      />
      <ElCard shadow="never" class="pp-card">
        <ElTable v-loading="loading" :data="items" size="small" empty-text="还没有模板" @row-click="(r: PromoAdminTemplate) => openDetail(r.id)">
          <ElTableColumn label="名称" prop="title" min-width="160" />
          <ElTableColumn label="分类" prop="category" width="110" />
          <ElTableColumn label="比例" prop="aspect" width="70" />
          <ElTableColumn label="状态" width="150">
            <template #default="{ row }">
              <ElTag :type="STATUS[row.status]?.type ?? 'info'" size="small">{{ STATUS[row.status]?.label ?? row.status }}</ElTag>
              <ElTag v-if="row.has_new_version" size="small" type="warning" class="ml">有新版本</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="版本（同步 / 上架）" width="140">
            <template #default="{ row }">v{{ row.synced_version ?? '-' }} / v{{ row.listed_version ?? '-' }}</template>
          </ElTableColumn>
          <ElTableColumn label="预览" width="90">
            <template #default="{ row }">{{ row.preview_status ? PREVIEW[row.preview_status] ?? row.preview_status : '-' }}</template>
          </ElTableColumn>
          <ElTableColumn label="夜间预生成" width="100">
            <template #default="{ row }">{{ row.precompute ? '是' : '-' }}</template>
          </ElTableColumn>
          <ElTableColumn label="更新时间" width="150">
            <template #default="{ row }">{{ String(row.updated_at ?? '').replace('T', ' ').slice(0, 16) }}</template>
          </ElTableColumn>
        </ElTable>
      </ElCard>
    </template>

    <!-- 新建 -->
    <ElDialog v-model="createOpen" title="新建推广模板" width="520px" :close-on-click-modal="false">
      <ElForm label-width="90px">
        <ElFormItem label="名称" required><ElInput v-model="createForm.title" maxlength="60" /></ElFormItem>
        <ElFormItem label="画面比例">
          <ElRadioGroup v-model="createForm.aspect">
            <ElRadioButton value="9:16">9:16 竖屏</ElRadioButton>
            <ElRadioButton value="16:9">16:9 横屏</ElRadioButton>
            <ElRadioButton value="1:1">1:1</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem label="分类"><ElInput v-model="createForm.category" maxlength="32" placeholder="如：开业、节日、产品介绍" /></ElFormItem>
        <ElFormItem label="适用角色">
          <ElSelect v-model="createForm.roles" multiple clearable placeholder="不选 = 所有合作伙伴" style="width: 100%">
            <ElOption v-for="r in roles" :key="r.code" :label="r.name" :value="r.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="底片">
          <ElRadioGroup v-model="createForm.mode" class="mb">
            <ElRadioButton value="file">上传视频</ElRadioButton>
            <ElRadioButton value="url">https 地址</ElRadioButton>
          </ElRadioGroup>
          <input v-if="createForm.mode === 'file'" type="file" accept="video/mp4,video/quicktime,video/webm" @change="onPickVideo" />
          <ElInput v-else v-model="createForm.video_url" placeholder="https://..." />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="submitCreate">创建并打开编辑器</ElButton>
      </template>
    </ElDialog>

    <!-- 详情 -->
    <ElDrawer v-model="detailOpen" size="760px" :title="detail ? `模板：${detail.title}` : ''">
      <template v-if="detail">
        <ElDescriptions :column="2" size="small" border>
          <ElDescriptionsItem label="状态">
            <ElTag :type="STATUS[detail.status]?.type ?? 'info'" size="small">{{ STATUS[detail.status]?.label }}</ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="帧印模板">{{ detail.zy_template_id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="同步版本">v{{ detail.synced_version ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="上架版本">v{{ detail.listed_version ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="已生成">{{ detail.renders ?? 0 }} 条</ElDescriptionsItem>
          <ElDescriptionsItem label="时长">{{ detail.duration ? `${detail.duration} 秒` : '-' }}</ElDescriptionsItem>
        </ElDescriptions>

        <div class="pp-actions sec">
          <ElButton :loading="busy === 'editor-edit'" @click="editor('edit')()">打开编辑器（新标签页）</ElButton>
          <ElButton :loading="busy === 'sync'" @click="act('sync', () => syncAdminPromoTemplate(detail!.id), '已同步')">同步版本</ElButton>
        </div>
        <ElAlert
          v-if="detail.has_new_version"
          type="warning"
          :closable="false"
          title="编辑器里有新发布的版本：服务商仍用上架版本出片；改好映射、预览后重新上架即可切换"
          class="sec"
        />

        <h4>基本信息</h4>
        <ElForm label-width="80px" size="small">
          <ElFormItem label="名称"><ElInput v-model="meta.title" maxlength="60" /></ElFormItem>
          <ElFormItem label="分类"><ElInput v-model="meta.category" maxlength="32" /></ElFormItem>
          <ElFormItem label="适用角色">
            <ElSelect v-model="meta.roles" multiple clearable placeholder="所有合作伙伴" style="width: 100%">
              <ElOption v-for="r in roles" :key="r.code" :label="r.name" :value="r.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem>
            <ElButton
              :disabled="!metaDirty"
              :loading="busy === 'meta'"
              @click="act('meta', () => updateAdminPromoTemplate(detail!.id, { ...meta }), '已保存')"
            >
              保存基本信息
            </ElButton>
          </ElFormItem>
        </ElForm>

        <h4>变量映射</h4>
        <ElEmpty v-if="!detail.variables?.length" :image-size="60" description="同步版本后显示模板里的变量" />
        <ElTable v-else :data="detail.variables" size="small">
          <ElTableColumn label="变量" min-width="150">
            <template #default="{ row }">
              <div>{{ row.label }} <ElTag v-if="row.required" size="small" type="danger">必填</ElTag></div>
              <div class="pp-muted">{{ row.key }} · {{ row.type }}<template v-if="row.max_len"> · ≤{{ row.max_len }} 字</template></div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="数据来源" min-width="300">
            <template #default="{ row }">
              <template v-if="map[row.key]">
                <ElSelect v-model="map[row.key].source" size="small" style="width: 100%" @change="onSourceChange(row.key)">
                  <ElOption v-for="s in sourcesFor(row.type)" :key="s" :label="sourceLabel(s)" :value="s" />
                </ElSelect>
                <ElInput
                  v-if="map[row.key].source === 'fixed'"
                  v-model="map[row.key].value"
                  size="small"
                  class="fixed"
                  :placeholder="row.type === 'text' ? '固定文字' : 'asset:<素材ID> 或 https 地址'"
                />
                <div v-if="map[row.key].auto" class="pp-muted">按约定自动识别</div>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
        <ul v-if="detail.issues?.length" class="issues">
          <li v-for="(i, n) in detail.issues" :key="n">{{ i.message }}</li>
        </ul>
        <div class="pp-actions sec">
          <ElButton
            type="primary"
            :disabled="!mapDirty"
            :loading="busy === 'map'"
            @click="act('map', () => updateAdminPromoTemplate(detail!.id, { var_map: map }), '映射已保存，需要重新预览')"
          >
            保存映射
          </ElButton>
        </div>

        <h4>样例预览</h4>
        <div class="pp-actions">
          <ElInputNumber v-model="previewSubject" :min="1" :controls="false" placeholder="服务商主体 ID（可空）" style="width: 190px" />
          <ElButton
            :disabled="mapDirty"
            :loading="busy === 'preview'"
            @click="act('preview', () => previewAdminPromoTemplate(detail!.id, previewSubject ?? null), '已提交预览，1–3 分钟后刷新')"
          >
            生成预览
          </ElButton>
          <ElButton :loading="busy === 'refresh'" @click="act('refresh', () => refreshAdminPromoPreview(detail!.id))">刷新状态</ElButton>
          <ElButton v-if="detail.preview_status === 'succeeded'" type="primary" link @click="openFile('preview')">看预览成片</ElButton>
        </div>
        <div class="pp-muted sec">
          状态：{{ detail.preview_status ? PREVIEW[detail.preview_status] ?? detail.preview_status : '未预览' }}
          <template v-if="detail.preview_status === 'succeeded' && !detail.preview_current">（映射或版本已变，需重新预览）</template>
          <span v-if="detail.preview_error" class="err">：{{ detail.preview_error }}</span>
          ；不填主体 ID 用样例服务商数据
        </div>

        <h4>封面</h4>
        <div class="pp-actions">
          <label class="el-button el-button--small">
            上传封面
            <input type="file" accept="image/png,image/jpeg,image/webp" hidden @change="onPickCover" />
          </label>
          <ElButton v-if="detail.has_cover || detail.preview_status === 'succeeded'" link type="primary" @click="openFile('cover')">查看</ElButton>
          <span class="pp-muted">不传则用预览成片</span>
        </div>

        <h4>上架</h4>
        <div class="pp-actions">
          <ElCheckbox v-model="precompute">上架后夜间为全部服务商预生成</ElCheckbox>
          <ElButton
            type="success"
            :disabled="mapDirty"
            :loading="busy === 'list'"
            @click="act('list', () => listAdminPromoTemplate(detail!.id, precompute), '已上架')"
          >
            {{ detail.status === 'LISTED' ? '重新上架（切到当前版本）' : '上架' }}
          </ElButton>
          <ElButton v-if="detail.status === 'LISTED'" type="warning" :loading="busy === 'unlist'" @click="doUnlist">下架</ElButton>
        </div>
        <div class="pp-muted sec">上架会锁定当前同步版本和映射，要求预览已完成且与当前映射一致。</div>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;

h4 {
  margin: 18px 0 8px;
  font-size: 14px;
}

.sec {
  margin-top: 10px;
}

.ml {
  margin-left: 4px;
}

.mb {
  margin-bottom: 8px;
}

.fixed {
  margin-top: 4px;
}

.issues {
  padding-left: 18px;
  margin: 8px 0 0;
  font-size: 12px;
  color: var(--el-color-danger);
}

.err {
  color: var(--el-color-danger);
}
</style>
