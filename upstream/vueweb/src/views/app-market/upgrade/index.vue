<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElRadio,
  ElRadioGroup,
  ElResult,
  ElSkeleton,
  ElTag,
} from 'element-plus';
import { fetchMarketLicense, fetchMarketProduct, fetchMyInstallations, operateMarketInstallation, toUpgradePreview } from '@/service/api/market';
import { isTaskOk } from '@/components/market/market-dict';
import { formatDate, formatDateTime } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';
import { TenantDiff } from '@/components/tenant-diff';
import type { DiffData } from '@/components/tenant-diff';
import TaskProgress from '../modules/task-progress.vue';

/**
 * 升级预览与回滚（M3 §5、M1 §6.10）：
 *   1. 升级预览（installer 三方合并 ThreeWayMerger）：自动合并 / 保留你的改动 / 需要你决定 三栏；
 *      预览回包带 kit DiffBuilder 形状的 diff（{tree, summary}）时，下方嵌入 MF2 的 TenantDiff 逐对象差异视图；
 *   2. 「装成新副本」：不动现有系统，另装一份新版本；
 *   3. 升级后在 rollback_until 前可一键回滚。
 * 入口：我的应用 → 安装实例「升级」/「回滚」，?iid=安装实例编号（&mode=rollback）。
 */
defineOptions({ name: 'AppMarketUpgrade' });

const route = useRoute();
const router = useRouter();
const iid = computed(() => (typeof route.query.iid === 'string' ? route.query.iid : ''));

const loading = ref(true);
const inst = ref<Api.Market.Installation | null>(null);
const lic = ref<Api.Market.LicenseDetail | null>(null);
const product = ref<Api.Market.ProductDetail | null>(null);

const previewTask = ref('');
const preview = ref<Api.Market.UpgradePreview | null>(null);
const previewing = ref(false);
const decisions = ref<Record<string, 'ours' | 'theirs'>>({});
const asNewCopy = ref(false);
const runTask = ref('');
const runKind = ref<'upgrade' | 'rollback'>('upgrade');
const runDone = ref<Api.Market.Task | null>(null);
const starting = ref(false);

async function load() {
  loading.value = true;
  try {
    const list = await fetchMyInstallations({ per_page: 200 });
    inst.value = list.items.find((x) => x.installation_id === iid.value) ?? null;
    if (inst.value) {
      lic.value = await fetchMarketLicense(inst.value.license_id);
      if (lic.value.product_code) product.value = await fetchMarketProduct(lic.value.product_code);
    }
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
  if (route.query.mode !== 'rollback' && inst.value && canUpgrade.value) startPreview();
}

watch(iid, load, { immediate: true });

const currentVersion = computed(() => product.value?.versions.find((v) => v.id === inst.value?.version_id) ?? null);
const latest = computed(() => product.value?.version ?? null);
const canUpgrade = computed(() => Boolean(latest.value && inst.value && latest.value.id !== inst.value.version_id));
const updateExpired = computed(() => Boolean(lic.value?.update_until && new Date(lic.value.update_until.replace(' ', 'T')).getTime() < Date.now()));
const canRollback = computed(() => {
  const until = inst.value?.rollback_until;
  return Boolean(until && new Date(until.replace(' ', 'T')).getTime() > Date.now());
});
const newerVersions = computed(() => {
  const cur = inst.value?.version_id ?? 0;
  return (product.value?.versions ?? []).filter((v) => v.id > cur);
});

async function startPreview() {
  if (!inst.value) return;
  previewing.value = true;
  preview.value = null;
  try {
    const r = await operateMarketInstallation(inst.value.installation_id, 'upgrade-preview', { to_version_id: latest.value?.id });
    const direct = toUpgradePreview(r);
    if (direct) applyPreview(direct);
    else if (r.task_id) previewTask.value = r.task_id;
  } catch (e) {
    handleMarketError(e, '升级预览失败');
  } finally {
    previewing.value = false;
  }
}

function applyPreview(p: Api.Market.UpgradePreview) {
  preview.value = p;
  const d: Record<string, 'ours' | 'theirs'> = {};
  p.items.filter((i) => i.bucket === 'decide').forEach((i) => {
    d[i.id] = i.decision ?? i.default ?? 'theirs';
  });
  decisions.value = d;
}

function onPreviewDone(t: Api.Market.Task) {
  previewTask.value = '';
  const p = toUpgradePreview(t.result ?? t);
  if (p) applyPreview(p);
  else if (!isTaskOk(t.status)) ElMessage.error(t.error || '升级预览失败');
  else applyPreview({ items: [] });
}

const buckets = computed(() => {
  const items = preview.value?.items ?? [];
  return {
    auto: items.filter((i) => i.bucket === 'auto'),
    kept: items.filter((i) => i.bucket === 'kept'),
    decide: items.filter((i) => i.bucket === 'decide'),
  };
});

async function doUpgrade() {
  if (!inst.value) return;
  const ok = await ElMessageBox.confirm(
    asNewCopy.value
      ? '会另装一份新版本，现有系统和数据不动。确定？'
      : `升级到 v${latest.value?.version ?? ''}：按上面的选择合并；升级后在回滚期内可以一键回滚。确定？`,
    '确认升级',
    { type: 'warning', confirmButtonText: '开始升级' },
  )
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  starting.value = true;
  try {
    const r = await operateMarketInstallation(inst.value.installation_id, 'upgrade', {
      to_version_id: latest.value?.id,
      decisions: decisions.value,
      as_new_copy: asNewCopy.value,
    });
    runKind.value = 'upgrade';
    runTask.value = r.task_id;
  } catch (e) {
    handleMarketError(e, '升级失败');
  } finally {
    starting.value = false;
  }
}

async function doRollback() {
  if (!inst.value) return;
  const ok = await ElMessageBox.confirm(
    '回到升级前的版本：升级后新增的表单和字段会移除（数据按版本快照还原），升级后新录入的数据会保留在原表单里。确定回滚？',
    '确认回滚',
    { type: 'warning', confirmButtonText: '回滚' },
  )
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  starting.value = true;
  try {
    const r = await operateMarketInstallation(inst.value.installation_id, 'rollback');
    runKind.value = 'rollback';
    runTask.value = r.task_id;
  } catch (e) {
    handleMarketError(e, '回滚失败');
  } finally {
    starting.value = false;
  }
}

function onRunDone(t: Api.Market.Task) {
  runDone.value = t;
}

const BUCKET_META = {
  auto: { title: '自动合并', desc: '你没改过、新版本改了的，直接用新版', tone: 'success' },
  kept: { title: '保留你的改动', desc: '你改过、新版本没动的，原样保留', tone: 'primary' },
  decide: { title: '需要你决定', desc: '你和新版本都改了同一处，选一边', tone: 'warning' },
} as const;
const diffData = computed<DiffData | null>(() => {
  const d = preview.value?.diff as Api.Market.AnyRec | null | undefined;
  return d && Array.isArray(d.tree) ? (d as unknown as DiffData) : null;
});
const BUCKET_KEYS = ['auto', 'kept', 'decide'] as const;
</script>

<template>
  <div class="mk-page mku">
    <div class="mk-head">
      <div>
        <h2>升级与回滚</h2>
        <p v-if="product">
          {{ product.title }} · 当前 v{{ currentVersion?.version ?? '?' }}
          <template v-if="canUpgrade"> → 最新 v{{ latest?.version }}</template>
        </p>
      </div>
      <ElButton @click="router.push({ name: 'app-market_my-apps' as never })">回我的应用</ElButton>
    </div>

    <ElSkeleton v-if="loading" :rows="8" animated />
    <ElEmpty v-else-if="!inst" description="没找到这个安装实例" />

    <template v-else>
      <!-- 正在执行 -->
      <section v-if="runTask" class="mk-card">
        <TaskProgress :task-id="runTask" :title="runKind === 'upgrade' ? '正在升级' : '正在回滚'" @done="onRunDone" />
        <ElResult
          v-if="runDone"
          :icon="isTaskOk(runDone.status) ? 'success' : 'error'"
          :title="isTaskOk(runDone.status) ? (runKind === 'upgrade' ? '升级完成' : '已回滚') : '没有完成，已自动还原'"
        >
          <template #extra>
            <ElButton type="primary" @click="router.push({ name: 'app-market_my-apps' as never })">回我的应用</ElButton>
          </template>
        </ElResult>
      </section>

      <template v-else>
        <ElAlert v-if="canRollback" type="info" show-icon :closable="false">
          <template #title>
            {{ inst.upgraded_at ? `${formatDateTime(inst.upgraded_at)} 升级过` : '最近升级过' }}，{{ formatDate(inst.rollback_until ?? '') }} 前可以一键回滚
            <ElButton type="primary" link :loading="starting" class="ml-8px" @click="doRollback">回滚到升级前</ElButton>
          </template>
        </ElAlert>

        <ElEmpty v-if="!canUpgrade" description="已经是最新版本" :image-size="70" />

        <template v-else>
          <ElAlert v-if="updateExpired" type="warning" show-icon :closable="false" title="更新服务已到期：已装的照常用，升级到新版本需要先续更新服务">
            <ElButton size="small" class="mt-6px" @click="router.push({ name: 'app-market_my-apps' as never, query: { license: String(inst.license_id) } })">去续更新服务</ElButton>
          </ElAlert>

          <section class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">新版本说明</h3>
            </div>
            <div v-for="v in newerVersions" :key="v.id" class="mku__ver">
              <b>v{{ v.version }}</b>
              <ElTag v-if="v.is_major" size="small" type="warning" effect="plain">大版本</ElTag>
              <span class="mk-muted">{{ formatDate(v.released_at ?? '') }}</span>
              <p>{{ v.changelog || '无更新说明' }}</p>
            </div>
          </section>

          <section class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">升级预览</h3>
              <ElButton size="small" :loading="previewing" @click="startPreview">重新预览</ElButton>
            </div>
            <TaskProgress v-if="previewTask" :task-id="previewTask" title="正在对比你的改动和新版本" @done="onPreviewDone" />
            <ElSkeleton v-else-if="previewing" :rows="4" animated />
            <template v-else-if="preview">
              <ElAlert v-if="preview.breaking" type="warning" show-icon :closable="false" title="这个版本有不兼容变更（删字段 / 改类型），建议「装成新副本」先试" class="mb-12px" />
              <div class="mku__cols">
                <div v-for="key in BUCKET_KEYS" :key="key" class="mku__col" :class="`is-${BUCKET_META[key].tone}`">
                  <header>
                    <b>{{ BUCKET_META[key].title }}</b>
                    <ElTag size="small" :type="BUCKET_META[key].tone" effect="light">{{ buckets[key].length }}</ElTag>
                  </header>
                  <p class="mk-muted">{{ BUCKET_META[key].desc }}</p>
                  <ul>
                    <li v-for="i in buckets[key]" :key="i.id">
                      <span>{{ i.msg }}</span>
                      <small v-if="i.path" class="mk-muted">{{ i.path }}</small>
                      <ElRadioGroup v-if="key === 'decide'" v-model="decisions[i.id]" size="small" class="mt-4px">
                        <ElRadio value="ours">保留我的</ElRadio>
                        <ElRadio value="theirs">用新版本</ElRadio>
                      </ElRadioGroup>
                    </li>
                    <li v-if="!buckets[key].length" class="mk-muted">无</li>
                  </ul>
                </div>
              </div>
              <div v-if="diffData" class="mt-16px">
                <h4 class="mku__h">逐对象差异（你现在的版本 → 新版本）</h4>
                <TenantDiff :diff="diffData" :height="480" />
              </div>
            </template>

            <div class="mku__foot">
              <ElCheckbox v-model="asNewCopy">装成新副本（不动现有系统，另装一份新版本）</ElCheckbox>
              <ElButton type="primary" :disabled="!preview || updateExpired" :loading="starting" @click="doUpgrade">升级到 v{{ latest?.version }}</ElButton>
            </div>
          </section>
        </template>
      </template>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mku {
  &__ver {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 8px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);

    p {
      flex-basis: 100%;
      margin: 0;
      font-size: 13px;
      white-space: pre-wrap;
      color: var(--el-text-color-regular);
    }
  }

  &__cols {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;

    @media (max-width: 1000px) {
      grid-template-columns: 1fr;
    }
  }

  &__col {
    padding: 12px;
    border-radius: 10px;
    border-top: 3px solid var(--el-color-success);
    background: var(--el-fill-color-lighter);

    &.is-primary {
      border-top-color: var(--el-color-primary);
    }

    &.is-warning {
      border-top-color: var(--el-color-warning);
    }

    header {
      display: flex;
      align-items: center;
      justify-content: space-between;
    }

    p {
      margin: 4px 0 8px;
    }

    ul {
      max-height: 360px;
      overflow: auto;
      margin: 0;
      padding: 0;
      list-style: none;
    }

    li {
      display: flex;
      flex-direction: column;
      padding: 6px 0;
      border-bottom: 1px dashed var(--el-border-color-lighter);
      font-size: 13px;
    }
  }

  &__h {
    margin: 0 0 8px;
    font-size: 14px;
  }

  &__foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 16px;
  }
}
</style>
