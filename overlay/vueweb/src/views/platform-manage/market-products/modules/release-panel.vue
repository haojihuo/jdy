<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElForm, ElFormItem, ElInput, ElMessage, ElMessageBox, ElStep, ElSteps } from 'element-plus';
import { isFeatureOff, resolveSellerError, sellerErrorText } from '@/components/market-seller';
import { type ProductRelease, type ReleaseDiffItem, buildProductVersion, fetchProductRelease, submitProductVersion } from '@/service/api/market-admin';
import { fetchOpsMe } from '@/service/api/ops';
import { useAuthStore } from '@/store/modules/auth';
import SystemPicker from './system-picker.vue';

/**
 * 平台自营商品的上架流程：进度、还缺什么、「打新版本」、「提交审核」。独立一块，只要给商品编号就能放在别处。
 * 来源系统、角色都从上一版带出；第一次打包才让人选系统。
 * 按钮按权限点 ops:market:listing:edit 显示（和网关 config/jdy2_ops_perm.php 对这两个接口的要求一致），真正的判定在网关和 market-service。
 */
defineOptions({ name: 'MarketReleasePanel' });

/** stamp 变了就重新取（资料、规格、状态在别处改过） */
const props = defineProps<{ productId: number; stamp?: number }>();
const emit = defineEmits<{ changed: []; jump: [field: string] }>();

const router = useRouter();
const auth = useAuthStore();

const allowed = ref<boolean | null>(null);
const info = ref<ProductRelease | null>(null);
const error = ref('');
const loading = ref(false);
const busy = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let seq = 0;

/** 错误文案：把后端逐项列出的原因（缺截图、版本号不对……）也带上 */
function errText(e: unknown, fallback: string) {
  const text = sellerErrorText(e, fallback);
  const errors = resolveSellerError(e)?.data?.errors;
  const more = errors && typeof errors === 'object' ? [...new Set(Object.values(errors).flat().map(String))].filter((x) => !text.includes(x)) : [];
  return more.length ? `${text}：${more.join('；')}` : text;
}

/** 走到哪一步了；变了才通知外面，免得来回刷新 */
const phase = (r: ProductRelease | null) => (r ? [r.status, r.running?.version_id ?? 0, r.review?.id ?? 0, r.review?.stage ?? '', r.review?.status ?? ''].join() : '');

async function load() {
  const mine = ++seq;
  clearTimeout(timer);
  loading.value = true;
  try {
    if (allowed.value === null) {
      const me = await fetchOpsMe();
      if (mine !== seq) return;
      allowed.value = me.active && (me.is_super || me.perms.includes('ops:market:listing:edit'));
    }
    const was = phase(info.value);
    const r = await fetchProductRelease(props.productId);
    if (mine !== seq) return;
    info.value = r;
    error.value = '';
    // 打包和自动检查时自己刷新；等人审核时不用一直问
    if (r.running) timer = setTimeout(load, 5000);
    else if (r.review?.open && r.review.status !== 'MANUAL') timer = setTimeout(load, 10000);
    if (was && was !== phase(r)) emit('changed'); // 走到下一步了：外面的版本表格、状态也刷新
  } catch (e) {
    if (mine !== seq) return;
    error.value = isFeatureOff(e).notReady ? '后端还没更新，暂时不能打新版本' : errText(e, '加载打包信息失败');
    if (info.value?.running || info.value?.review?.open) timer = setTimeout(load, 15000);
  } finally {
    if (mine === seq) loading.value = false;
  }
}

watch(
  () => [props.productId, props.stamp],
  (now, old) => {
    if (now[0] !== old?.[0]) info.value = null;
    load();
  },
  { immediate: true },
);
onBeforeUnmount(() => {
  seq += 1;
  clearTimeout(timer);
});

// ---------------- 进度 ----------------
const STEPS = ['打包', '自动检查', '试装', '另一位超管审核', '审核通过', '在售'];
const STAGE_STEP: Record<string, number> = { MACHINE_REVIEW: 1, SMOKE_INSTALL: 2, UPGRADE_DRILL: 2, MANUAL_REVIEW: 3, SIGNING: 4 };

/** 现在在第几步（at）、是不是出错、下一步谁做什么。看的是最新那个版本 */
const progress = computed<{ at: number; bad?: boolean; text: string; review?: boolean }>(() => {
  const r = info.value;
  const v = r?.versions[0];
  if (!r || !v) return { at: 0, text: '还没打过包。先在下面补好资料和规格，再点「打新版本」选系统打包。' };
  const old = r.current && r.current.version !== v.version ? `客户现在装的还是 ${r.current.version}。` : '';
  if (r.running) return { at: 0, text: `${v.version} 正在打包，一般几分钟内完成，这里会自动刷新。${old}` };
  if (['FAILED', 'BLOCKED'].includes(v.build_status ?? '')) {
    return { at: 0, bad: true, text: `${v.version} 打包没有成功：${v.build_error || '没有返回原因'}。处理后请用新的版本号重新打包。${old}` };
  }
  const rv = r.review?.version_id === v.id ? r.review : null;
  if (rv?.open) {
    const at = STAGE_STEP[rv.stage] ?? 1;
    if (rv.stuck) return { at, bad: true, review: true, text: '检查服务刚才没有答复，停在这一步。请到「上架审核」打开这张单，点「重跑当前阶段」。' };
    if (rv.status === 'SIGN_FAILED') return { at, bad: true, review: true, text: '审核已通过，但签名没成功。请到「上架审核」打开这张单，点「重试签名」。' };
    if (at === 1) return { at, text: `系统正在自动检查 ${v.version}，不用操作。${old}` };
    if (at === 2) return { at, text: `系统正在把 ${v.version} 装到测试企业里试一遍，不用操作。${old}` };
    if (at === 4) return { at, text: '审核已通过，系统正在签名，不用操作。' };
    return rv.mine
      ? { at, text: `等另一位平台超管审核。这是你提交的，你自己不能通过；请对方打开「平台管理 → 应用市场 → 上架审核」。${old}` }
      : { at, review: true, text: `等你审核（不是你提交的）。去「上架审核」看过后点「审核通过」或「驳回」。${old}` };
  }
  if (v.review_status === 'REJECTED') {
    const at = STAGE_STEP[rv?.failed_stage ?? ''] ?? 3;
    return { at, bad: true, review: true, text: `${v.version} ${at === 3 ? '被驳回' : '没通过'}：${rv?.reason || '看审核单里的说明'}。改好后点「打新版本」重新打包再提交。${old}` };
  }
  if (v.review_status === 'WITHDRAWN') return { at: 1, text: `${v.version} 已撤回。要继续请点「打新版本」。${old}` };
  if (v.review_status === 'DRAFT') {
    const todo = r.checks.length ? '先把下面缺的补齐，再点「提交审核」。' : '资料齐了，点「提交审核」。';
    return { at: 1, text: `${v.version} 已打好包。${todo}${old}` };
  }
  if (v.review_status === 'YANKED') return { at: 5, bad: true, text: `${v.version} 已召回，新客户不会再装它。` };
  if (r.status === 'ON_SALE') return { at: 6, text: `在售中，新客户装的是 ${r.current?.version ?? v.version}。` };
  if (r.status === 'APPROVED') return { at: 5, text: '审核已通过，但客户还看不到。点上面的「上架」就行。' };
  if (['OFF_SHELF', 'PAUSED'].includes(r.status)) return { at: 5, text: `${v.version} 已发布，但商品现在${r.status === 'PAUSED' ? '暂停销售' : '是下架的'}。要卖就点上面的「上架」。` };
  return { at: 4, text: '商品当前状态不能上架，请看「状态日志」。' };
});
const stepStatus = (i: number) => (i < progress.value.at ? 'success' : i > progress.value.at ? 'wait' : progress.value.bad ? 'error' : 'process');

// ---------------- 还缺什么 ----------------
const checks = computed(() => info.value?.checks ?? []);
/** 正要提审（或还没打包）时才列；在售且没有新版本时不打扰 */
const showChecks = computed(() => checks.value.length > 0 && !info.value?.review?.open && info.value?.versions[0]?.review_status !== 'RELEASED');
const priceErrors = () => checks.value.filter((c) => c.field === 'price').map((c) => c.message);

// ---------------- 打新版本 ----------------
const visible = ref(false);
const version = ref('');
const agreed = ref(false);
const systemId = ref<number | undefined>();
const buildError = ref('');

const cols = computed(() => info.value?.source?.columns ?? null);
const needAgree = computed(() => Boolean(info.value?.source) && (!cols.value || cols.value.added.length + cols.value.removed.length + cols.value.renamed.length > 0));
const NODE_TYPES: Record<string, string> = { group: '分组', form: '表单', workflow_form: '流程表单', dashboard: '仪表盘', aggregate: '聚合页' };

/** a 是否比 b 新 */
function newer(a: string, b: string) {
  const x = a.split('.').map(Number);
  const y = b.split('.').map(Number);
  const i = x.findIndex((n, k) => n !== y[k]);
  return i >= 0 && x[i] > y[i];
}

const versionError = computed(() => {
  const v = version.value.trim();
  if (!/^(0|[1-9]\d{0,5})(\.(0|[1-9]\d{0,5})){2}$/.test(v)) return '版本号要写成 1.0.4 这样的三段数字';
  if (info.value?.min_version && !newer(v, info.value.min_version)) return `要大于已发布的 ${info.value.min_version}`;
  if (info.value?.used_versions.includes(v)) return `${v} 已经用过了（打包失败的也算），请换一个`;
  return '';
});

async function openBuild() {
  if (busy.value) return;
  busy.value = true;
  await load(); // 源系统可能刚改过，打开时重新取
  busy.value = false;
  if (error.value || !info.value || info.value.build_block) return;
  version.value = info.value.next_version;
  agreed.value = false;
  systemId.value = undefined;
  buildError.value = '';
  visible.value = true;
}

async function build() {
  const source = info.value?.source ?? (systemId.value ? { system_id: systemId.value, roles: [] } : null);
  if (busy.value || !source || versionError.value || (needAgree.value && !agreed.value)) return;
  busy.value = true;
  buildError.value = '';
  try {
    await buildProductVersion(props.productId, version.value.trim(), source);
    visible.value = false;
    ElMessage.success('已开始打包，进度会显示在这里');
    await load();
    emit('changed');
  } catch (e) {
    buildError.value = errText(e, '打包没有提交成功');
  } finally {
    busy.value = false;
  }
}

// ---------------- 和上一版的差异 ----------------
const TYPES: Record<string, string> = {
  system: '系统',
  column: '菜单栏目',
  form: '表单',
  approval: '流程',
  print: '打印模板',
  page: '页面',
  publish_scope: '发布范围',
  dataflow: '数据流',
  docgen: '单据规则',
  dataset: '数据集',
  ai_tool: 'AI 工具',
  message: '消息推送',
};
const line = (x: ReleaseDiffItem) => `${TYPES[x.type] ?? x.type}「${x.name}」${x.type !== 'column' && x.under && x.under !== x.name ? `（在「${x.under}」下）` : ''}`;
const groups = computed(() => {
  const d = info.value?.diff;
  if (!d) return [];
  return [
    { label: '新增', items: d.added },
    { label: '删除', items: d.removed },
    { label: '内容有改动', items: d.changed },
  ].filter((g) => g.items.length);
});
const sorted = computed(() => {
  const m = info.value?.diff?.menu;
  return Boolean(m && m.sorted === m.columns);
});

// ---------------- 提交审核 ----------------
const canSubmit = (id: number) => Boolean(allowed.value && info.value?.versions.find((v) => v.id === id)?.can_submit);

function afterApprove() {
  const st = info.value?.status ?? '';
  if (info.value?.first_listing) return '审核通过后还要点「上架」，客户才看得到。';
  if (['OFF_SHELF', 'PAUSED'].includes(st)) return '审核通过并签名后就换成这一版；商品现在没有在售，要卖还得点「上架」。';
  return '审核通过并签名后，新客户马上就装这一版，不用再点上架；已经装过的客户不受影响。';
}

/** 最新那个能提审的版本 */
const submitId = computed(() => (info.value?.versions[0]?.can_submit && allowed.value ? info.value.versions[0].id : 0));

async function submit(id: number) {
  const v = info.value?.versions.find((x) => x.id === id);
  if (busy.value || !v?.can_submit) return;
  if (checks.value.length) {
    ElMessage.warning(`还缺 ${checks.value.length} 项，先补齐：${checks.value.map((c) => c.message).join('；')}`);
    emit('jump', checks.value[0].field);
    return;
  }
  busy.value = true;
  try {
    const noSort = info.value?.diff?.version_id === id && !sorted.value ? '注意：这个包的菜单没带顺序，客户装出来菜单可能会乱。' : '';
    await ElMessageBox.confirm(
      `${noSort}提交后必须由另一位平台超管审核，自己提交的自己不能通过。${afterApprove()}`,
      `把 ${v.version} 提交审核？`,
      { confirmButtonText: '提交审核', cancelButtonText: '再看看', type: 'warning' },
    );
    await submitProductVersion(props.productId, id);
    ElMessage.success('已提交审核，请通知另一位平台超管');
    await load();
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') {
      ElMessageBox.alert(errText(e, '提交审核失败'), '没有提交成功', { type: 'error' }).catch(() => {});
      load();
    }
  } finally {
    busy.value = false;
  }
}

defineExpose({ canSubmit, submit, priceErrors });
</script>

<template>
  <div class="rp">
    <template v-if="info">
      <ElSteps :active="progress.at" align-center class="rp__steps">
        <ElStep v-for="(t, i) in STEPS" :key="t" :title="t" :status="stepStatus(i)" />
      </ElSteps>
      <p class="rp__next" :class="{ 'is-bad': progress.bad }">
        {{ progress.text }}
        <ElButton v-if="progress.review && info.review" link type="primary" @click="router.push(`/platform-manage/market-reviews?id=${info.review.id}`)">去上架审核</ElButton>
      </p>
    </template>
    <p v-if="allowed === false" class="ms-sub">打新版本、提交审核需要「上架申请与白名单：修改」权限，请超管在「员工与角色」里开通。</p>
    <ElAlert v-if="error" type="error" :closable="false" show-icon :title="error">
      <ElButton link type="primary" @click="load">重试</ElButton>
    </ElAlert>
    <template v-if="allowed !== false">
      <div class="rp__bar">
        <ElButton size="small" type="primary" :plain="!!submitId" :loading="busy && !visible" :disabled="!info || !!info.build_block" @click="openBuild">打新版本</ElButton>
        <ElButton v-if="submitId" size="small" type="primary" :disabled="busy" @click="submit(submitId)">提交审核</ElButton>
        <span v-if="info?.build_block && !info.running" class="ms-sub">{{ info.build_block }}</span>
        <span v-else-if="!info && loading" class="ms-sub">正在读取上架进度…</span>
      </div>
      <ElAlert v-if="showChecks" type="warning" :closable="false" show-icon :title="`提交审核前还缺 ${checks.length} 项，点一下去补`">
        <div v-for="c in checks" :key="c.field + c.message"><ElButton link type="primary" @click="emit('jump', c.field)">{{ c.message }}</ElButton></div>
      </ElAlert>
      <div v-if="info?.diff" class="rp__diff">
        <b>{{ info.diff.base_version ? `${info.diff.version} 和 ${info.diff.base_version} 比` : `${info.diff.version} 的包（第一版，没有可比的）` }}</b>
        <p :class="sorted ? 'is-good' : 'is-bad'">
          {{ sorted ? `菜单带顺序（${info.diff.menu.columns} 个栏目），新装的客户会和源系统顺序一致` : `菜单没有带全顺序（${info.diff.menu.sorted} / ${info.diff.menu.columns}），先不要提交审核` }}{{
            !info.diff.base_version || info.diff.base_menu.sorted ? '' : `；${info.diff.base_version} 没带顺序`
          }}
        </p>
        <p v-if="!info.diff.base_version">共 {{ info.diff.total }} 项内容</p>
        <p v-else-if="!groups.length">内容没有变化（共 {{ info.diff.total }} 项）</p>
        <p v-for="g in groups" :key="g.label">{{ g.label }} {{ g.items.length }} 项：{{ g.items.slice(0, 30).map(line).join('、') }}{{ g.items.length > 30 ? ' 等' : '' }}</p>
      </div>
      <p v-else-if="info?.diff_error" class="ms-sub">和上一版的差异：{{ info.diff_error }}</p>
    </template>

    <ElDialog v-model="visible" title="打新版本" width="560px" append-to-body :close-on-click-modal="false">
      <template v-if="info">
        <ElAlert v-if="info.current" type="info" :closable="false" show-icon title="新版本只对以后新安装的客户生效。已经装过的客户，菜单不会跟着重排。" />
        <ElForm label-width="90px" class="rp__form" @submit.prevent>
          <ElFormItem label="版本号" required :error="versionError">
            <ElInput v-model="version" maxlength="20" :disabled="busy" />
          </ElFormItem>
          <template v-if="info.source">
            <ElFormItem label="来源企业">{{ auth.userInfo.companyName || '平台企业' }}（编号 {{ info.source.company_id }}）</ElFormItem>
            <ElFormItem label="来源系统">{{ info.source.system_name }}（编号 {{ info.source.system_id }}）</ElFormItem>
            <ElFormItem label="角色">
              <div>
                <div v-for="r in info.source.roles" :key="r.key">
                  {{ r.name }}：源企业成员编号 {{ r.members.join('、') || '无' }}{{ r.members.includes(info.user_id) ? '（含你本人）' : '' }}
                </div>
                <span v-if="!info.source.roles.length">无</span>
                <div class="ms-sub">来源和角色都照上一版带出，不用填。</div>
              </div>
            </ElFormItem>
          </template>
          <ElFormItem v-else label="来源系统" required>
            <SystemPicker v-if="visible" v-model="systemId" :disabled="busy" />
          </ElFormItem>
        </ElForm>
        <ElAlert v-if="needAgree" type="warning" :closable="false" show-icon :title="cols ? '源系统的菜单和上一版不一样，请先看清楚' : '上一版的包读不到，没法先比对菜单'">
          <template v-if="cols">
            <p v-for="c in cols.added" :key="`a${c.path}`">多了：{{ c.path }}（{{ NODE_TYPES[c.node_type] ?? c.node_type }}）</p>
            <p v-for="c in cols.removed" :key="`r${c.name}`">少了：{{ c.name }}</p>
            <p v-for="c in cols.renamed" :key="`n${c.to}`">改名：{{ c.from }} → {{ c.to }}</p>
          </template>
          <p>不想带给客户的，请先到源系统里处理好再来打包。</p>
          <ElCheckbox v-model="agreed" :disabled="busy">我看过了，就按现在的样子打包</ElCheckbox>
        </ElAlert>
        <ElAlert v-if="buildError" type="error" :closable="false" show-icon :title="buildError" class="rp__err" />
      </template>
      <template #footer>
        <ElButton :disabled="busy" @click="visible = false">取消</ElButton>
        <ElButton type="primary" :loading="busy" :disabled="!!versionError || (needAgree && !agreed) || !(info?.source || systemId)" @click="build">开始打包</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.rp {
  display: grid;
  gap: 8px;
  margin-bottom: 12px;

  p {
    margin: 0;
  }

  &__steps :deep(.el-step__title) {
    font-size: 12px;
    line-height: 1.6;
  }

  &__next {
    padding: 8px 12px;
    font-size: 13px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;

    &.is-bad {
      color: var(--el-color-danger);
      background: var(--el-color-danger-light-9);
    }
  }

  &__bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__diff {
    display: grid;
    gap: 4px;
    padding: 10px 12px;
    font-size: 13px;
    background: var(--el-fill-color-lighter);
    border-radius: 8px;

    .is-good {
      color: var(--el-color-success);
    }

    .is-bad {
      color: var(--el-color-danger);
    }
  }
}

.rp__form {
  margin-top: 12px;
}

.rp__err {
  margin-top: 8px;
}
</style>
