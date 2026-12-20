<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCollapse,
  ElCollapseItem,
  ElEmpty,
  ElInput,
  ElMessage,
  ElOption,
  ElResult,
  ElSelect,
  ElSkeleton,
  ElStep,
  ElSteps,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { confirmMarketInstallation, fetchInstallWizard, fetchMarketLicense, fetchMarketProduct, installMarketLicense } from '@/service/api/market';
import MarketBindingsEditor from '@/components/market/market-bindings-editor.vue';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { fieldTypeText, isTaskOk, licenseStateMeta, productKindText } from '@/components/market/market-dict';
import { toIds, toInstallerBindings } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';
import TargetPicker from '../modules/target-picker.vue';
import TaskProgress from '../modules/task-progress.vue';

/**
 * 安装向导（M3 §4、M1 §6.9；接口按 MI 交接单 §4 MF1 一节）：四步 + 进度。
 *   ① 装到哪：可选形态取 MI 向导 target_kinds；挂到已有表单时做字段映射（自动对上的直接用、可手动改，
 *      对不上的勾「自动补建」= target.add_missing）；
 *   ② 人员与角色：角色绑「安装人」或指定成员（不绑默认安装人）；选项本地化（可选，折叠）；
 *   ③ 绑定部门：向导返回的部门占位 dept:dN 逐个选本企业部门（可多选、可不绑；没绑的装好后到待办里补）；
 *   ④ 确认：预检结果 + 摘要 → 安装 → 进度（1.5 秒轮询）→ 「接下来要做的事」（MI todo）+ 确认交付。
 * 向导数据：POST /market/products/{code}/field-match（MA 透传 MI precheck，回 {ok, items, wizard}），装到哪一变就重取一次。
 * 提交：bindings = {"role:x": [{id,name}], "dept:d1": [部门 id…]}；field_map = {需求键: 目标字段 id}。
 * 「全部默认，直接装」：角色全给安装人、部门不绑、字段按自动匹配且自动补建。
 */
defineOptions({ name: 'AppMarketInstall' });

const route = useRoute();
const router = useRouter();

const STEP_PROGRESS = 4;
const licenseId = computed(() => Number(route.query.license) || 0);
const loading = ref(true);
const failed = ref('');
const lic = ref<Api.Market.LicenseDetail | null>(null);
const product = ref<Api.Market.ProductDetail | null>(null);
const step = ref(0);

const target = ref<Api.Market.InstallTarget>({ kind: 'new_system', name: null });
const bindings = ref<Api.Market.Bindings>({ roles: {}, departments: {} });
const optionOverrides = reactive<Record<string, Record<string, string>>>({});

const wizard = ref<Api.Market.InstallWizard | null>(null);
const checks = ref<Api.Market.Precheck | null>(null);
const wizardLoading = ref(false);
const fieldPick = reactive<Record<string, string>>({});

const installing = ref(false);
const taskId = ref(typeof route.query.task === 'string' ? route.query.task : '');
const finished = ref<Api.Market.Task | null>(null);
const confirmed = ref(false);

function defaultKind(p: Api.Market.ProductDetail): Api.Market.TargetKind {
  if (p.product_type === 'AI_TOOL') return 'tool';
  if (p.product_type === 'BUNDLE') return 'bundle';
  if (p.product_type === 'TEMPLATE' && ['approval', 'print', 'dataflow'].includes(p.template_subtype ?? '')) return 'onto_form';
  return 'new_system';
}

async function load() {
  if (!licenseId.value) {
    failed.value = '缺少授权编号，从「我的应用」里点安装进来';
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    lic.value = await fetchMarketLicense(licenseId.value);
    if (lic.value.product_code) {
      product.value = await fetchMarketProduct(lic.value.product_code);
      target.value = { kind: defaultKind(product.value), name: product.value.title };
    }
  } catch (e) {
    failed.value = '授权不存在或你没有安装权限';
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

watch(licenseId, load, { immediate: true });

const inv = computed(() => product.value?.version?.inventory ?? null);
/** 角色、部门以 MI 向导为准（包里实际的占位）；向导还没回来时用 inventory 先显示 */
const roles = computed(() => (wizard.value?.roles.length ? wizard.value.roles : (inv.value?.roles ?? [])));
const departments = computed<Api.Market.InvDepartment[]>(() => (wizard.value ? wizard.value.departments : (inv.value?.departments ?? [])));
const companyDepartments = computed(() => wizard.value?.company_departments ?? []);
const match = computed(() => wizard.value?.field_match ?? null);
const optionGroups = computed(() => {
  const g = new Map<string, { form: string; code: string; options: string[] }>();
  (inv.value?.option_refs ?? []).forEach((r) => {
    const k = `${r.form}::${r.code}`;
    if (!g.has(k)) g.set(k, { form: r.form, code: r.code, options: [] });
    const cur = g.get(k)!;
    if (!cur.options.includes(r.option)) cur.options.push(r.option);
  });
  return [...g.values()];
});
const limited = computed(() => Boolean(lic.value && !['ACTIVE', 'GRACE'].includes(lic.value.state)));
const unboundDepts = computed(() => departments.value.filter((d) => !bindings.value.departments[d.key]?.dept_ids?.length));

function formName(key: string): string {
  const k = key.replace(/^form:/, '');
  return inv.value?.forms?.find((f) => f.key === k || f.key === key)?.name ?? k;
}

function targetReady(): boolean {
  const t = target.value;
  if (t.kind === 'into_system') return Boolean(t.system_id);
  if (t.kind === 'onto_form') return Boolean(t.system_id && t.column_id);
  return true;
}

const fieldMap = computed<Api.Market.FieldMapInput>(() => {
  const out: Api.Market.FieldMapInput = {};
  Object.entries(fieldPick).forEach(([k, v]) => {
    if (v && v !== match.value?.map[k]?.id) out[k] = v;
  });
  return out;
});

let seq = 0;
async function loadWizard() {
  if (!lic.value?.product_code || !targetReady()) return;
  const my = ++seq;
  wizardLoading.value = true;
  try {
    const r = await fetchInstallWizard(lic.value.product_code, {
      sku_id: lic.value.sku_id ?? undefined,
      target: target.value,
      field_map: Object.keys(fieldMap.value).length ? fieldMap.value : undefined,
    });
    if (my !== seq) return;
    wizard.value = r.wizard;
    checks.value = { ok: r.ok, items: r.items };
    Object.keys(fieldPick).forEach((k) => delete fieldPick[k]);
    (r.wizard.field_match?.requires ?? []).forEach((q) => {
      fieldPick[q.key] = r.wizard.field_match?.map[q.key]?.id ?? '';
    });
  } catch (e) {
    if (my === seq) handleMarketError(e, '读取安装向导失败');
  } finally {
    if (my === seq) wizardLoading.value = false;
  }
}

watch(
  () => [lic.value?.id, target.value.kind, target.value.system_id, target.value.column_id, target.value.parent_column_id, target.value.add_missing],
  () => {
    loadWizard();
  },
);
watch(product, () => loadWizard());

const unmatchedRequired = computed(() => {
  if (!match.value || target.value.add_missing) return 0;
  return match.value.requires.filter((r) => r.required && !fieldPick[r.key]).length;
});
const blocking = computed(() => (checks.value?.items ?? []).filter((i) => i.level === 'error'));

function matchHow(key: string) {
  const m = match.value?.map[key];
  if (!m) return null;
  if (fieldPick[key] !== m.id) return '已手动改';
  return m.how === 'exact' || m.score >= 0.95 ? '自动对上' : `相似（${Math.round(m.score * 100)}%）`;
}

function setOpt(form: string, key: string, v: string) {
  if (!optionOverrides[form]) optionOverrides[form] = {};
  optionOverrides[form][key] = v;
}

function next() {
  if (step.value === 0 && !targetReady()) {
    ElMessage.warning('先选好装到哪');
    return;
  }
  // 包里没有部门占位时跳过「绑定部门」
  if (step.value === 1 && !departments.value.length) step.value = 3;
  else step.value = Math.min(3, step.value + 1);
}

function prev() {
  if (step.value === 3 && !departments.value.length) step.value = 1;
  else step.value = Math.max(0, step.value - 1);
}

function body(useDefaults: boolean): Api.Market.InstallBody {
  const t: Api.Market.InstallTarget = { ...target.value };
  if (useDefaults && match.value) t.add_missing = true;
  const b: Api.Market.InstallBody = { target: t, name: t.kind === 'new_system' ? t.name ?? null : null };
  if (!useDefaults) {
    b.bindings = toInstallerBindings(bindings.value);
    if (Object.keys(fieldMap.value).length) b.field_map = fieldMap.value;
    const oo = Object.fromEntries(Object.entries(optionOverrides).map(([f, m]) => [f, Object.fromEntries(Object.entries(m).filter(([, v]) => v.trim()))]));
    const cleaned = Object.fromEntries(Object.entries(oo).filter(([, m]) => Object.keys(m).length));
    if (Object.keys(cleaned).length) b.option_overrides = cleaned;
  }
  return b;
}

async function install(useDefaults = false) {
  if (!lic.value) return;
  if (!targetReady()) {
    ElMessage.warning('先选好装到哪');
    return;
  }
  installing.value = true;
  try {
    const r = await installMarketLicense(lic.value.id, body(useDefaults));
    taskId.value = r.task_id;
    step.value = STEP_PROGRESS;
    router.replace({ query: { ...route.query, task: r.task_id } }).catch(() => undefined);
  } catch (e) {
    handleMarketError(e, '安装失败');
  } finally {
    installing.value = false;
  }
}

if (taskId.value) step.value = STEP_PROGRESS;

const installationId = computed(() => {
  const r = finished.value?.result ?? {};
  return (r.installation_id as string | undefined) ?? lic.value?.installations[0]?.installation_id ?? '';
});
const systemIds = computed(() => toIds(finished.value?.result?.system_ids));
/** MI 安装结果 todo[{kind: department|retry|go_live, key, title}] */
const todos = computed<{ msg: string; kind?: string; url?: string | null }[]>(() => {
  const r = finished.value?.result ?? {};
  const list = (r.todo ?? r.todos ?? r.next_steps ?? []) as (string | { msg?: string; title?: string; kind?: string; url?: string | null })[];
  return list
    .map((x) => (typeof x === 'string' ? { msg: x } : { msg: x.title ?? x.msg ?? '', kind: x.kind, url: x.url ?? null }))
    .filter((x) => x.msg);
});

async function onDone(t: Api.Market.Task) {
  finished.value = t;
  if (isTaskOk(t.status) && lic.value) {
    lic.value = await fetchMarketLicense(lic.value.id).catch(() => lic.value);
  }
}

async function openSystem() {
  if (installationId.value && !confirmed.value) {
    await confirmMarketInstallation(installationId.value).catch(() => undefined);
    confirmed.value = true;
  }
  const sid = systemIds.value[0];
  if (sid) router.push({ name: 'cube_system-manage' as never, query: { systemId: String(sid) } }).catch(() => router.push({ name: 'app-market_my-apps' as never }));
  else router.push({ name: 'app-market_my-apps' as never });
}

function openTodo(t: { url?: string | null }) {
  if (t.url) router.push(t.url).catch(() => undefined);
}

function retry() {
  taskId.value = '';
  finished.value = null;
  step.value = 3;
  const q = { ...route.query };
  delete q.task;
  router.replace({ query: q }).catch(() => undefined);
}

const KIND_TEXT: Record<string, string> = {
  new_system: '新建系统',
  into_system: '已有系统',
  onto_form: '已有表单',
  tool: 'AI 小工具',
  bundle: '组合（按各项默认位置）',
};
</script>

<template>
  <div class="mk-page mki">
    <div class="mk-head">
      <div>
        <h2>安装向导</h2>
        <p v-if="product">
          {{ product.title }} · {{ productKindText(product) }}
          <template v-if="lic"> · 授权 {{ lic.license_no }} <MarketStatusTag :meta="licenseStateMeta(lic.state)" /></template>
        </p>
      </div>
      <ElButton @click="router.push({ name: 'app-market_my-apps' as never })">回我的应用</ElButton>
    </div>

    <ElSkeleton v-if="loading" :rows="8" animated />
    <ElEmpty v-else-if="!lic" :description="failed" />

    <template v-else>
      <ElAlert v-if="limited && step < STEP_PROGRESS" type="warning" show-icon :closable="false" title="这份授权当前受限（到期 / 冻结），续费后才能安装" />

      <section class="mk-card">
        <ElSteps :active="step" finish-status="success" simple class="mki__steps">
          <ElStep title="装到哪" />
          <ElStep title="人员与角色" />
          <ElStep title="绑定部门" />
          <ElStep title="确认安装" />
          <ElStep title="安装进度" />
        </ElSteps>
      </section>

      <!-- ① 装到哪 + 字段映射 -->
      <section v-show="step === 0" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">装到哪</h3>
        </div>
        <TargetPicker
          v-model="target"
          :product-type="product?.product_type"
          :subtype="product?.template_subtype ?? null"
          :default-name="product?.title"
          :allowed-kinds="wizard?.target_kinds ?? null"
          :exclude-systems="wizard?.managed_targets ?? null"
        />

        <div v-if="target.kind === 'onto_form'" class="mki__map">
          <div class="mk-card__head mt-16px">
            <h3 class="mk-card__title">字段映射</h3>
            <span class="mk-card__sub">应用要用到的字段，和你选的表单里已有的字段一一对应</span>
          </div>
          <ElSkeleton v-if="wizardLoading && !match" :rows="3" animated />
          <p v-else-if="!targetReady()" class="mk-muted">选好系统和表单后自动匹配。</p>
          <ElEmpty v-else-if="!match || !match.requires.length" description="不需要对应字段，直接装" :image-size="56" />
          <template v-else>
            <ElTable :data="match.requires" size="small" row-key="key">
              <ElTableColumn label="应用需要的字段" min-width="160">
                <template #default="{ row }">
                  <b>{{ row.label ?? row.key }}</b>
                  <ElTag v-if="row.required" size="small" type="danger" effect="plain" class="ml-6px">必需</ElTag>
                  <div class="mk-muted">{{ (row.type ?? []).map((t: string) => fieldTypeText(t)).join(' / ') }}</div>
                </template>
              </ElTableColumn>
              <ElTableColumn label="对应到你的字段" min-width="220">
                <template #default="{ row }">
                  <ElSelect v-model="fieldPick[row.key]" filterable clearable size="small" class="w-full" :placeholder="target.add_missing ? '不选就自动补建' : '选一个字段'">
                    <ElOption v-for="f in match.target_fields" :key="f.id" :value="f.id" :label="`${f.label}（${fieldTypeText(f.type)}）`" />
                  </ElSelect>
                </template>
              </ElTableColumn>
              <ElTableColumn label="" width="110">
                <template #default="{ row }">
                  <ElTag v-if="!fieldPick[row.key]" size="small" :type="target.add_missing ? 'warning' : 'danger'" effect="plain">
                    {{ target.add_missing ? '自动补建' : '没对上' }}
                  </ElTag>
                  <ElTag v-else-if="matchHow(row.key)" size="small" type="success" effect="plain">{{ matchHow(row.key) }}</ElTag>
                </template>
              </ElTableColumn>
            </ElTable>
            <ElCheckbox v-model="target.add_missing" class="mt-8px">对不上的字段自动补建到这张表单</ElCheckbox>
            <p v-if="match.rejected?.length" class="mki__rejected">
              {{ match.rejected.length }} 个手动对应被拒绝：{{ match.rejected.map((r) => `${r.key}（${r.reason}）`).join('；') }}
            </p>
            <div class="mt-8px">
              <ElButton size="small" :loading="wizardLoading" @click="loadWizard">按我的选择重新匹配</ElButton>
            </div>
          </template>
        </div>

        <div class="mki__nav">
          <ElButton :disabled="limited || blocking.length > 0" :loading="installing" @click="install(true)">全部默认，直接装</ElButton>
          <ElButton type="primary" :disabled="!targetReady() || unmatchedRequired > 0" @click="next">下一步</ElButton>
        </div>
      </section>

      <!-- ② 人员与角色 + 选项本地化 -->
      <section v-show="step === 1" class="mk-card">
        <MarketBindingsEditor v-model="bindings" section="roles" :roles="roles" :departments="departments" :object-name="formName" />

        <ElCollapse v-if="optionGroups.length" class="mt-16px">
          <ElCollapseItem :title="`选项本地化（选填，${optionGroups.length} 组）：把下拉选项换成你们的叫法`" name="opt">
            <div v-for="g in optionGroups" :key="`${g.form}${g.code}`" class="mki__opt">
              <b>{{ formName(g.form) }} · {{ g.code }}</b>
              <div class="mki__opt-list">
                <label v-for="o in g.options" :key="o">
                  <span>{{ o }}</span>
                  <ElInput
                    :model-value="optionOverrides[g.form]?.[`${g.code}.${o}`] ?? ''"
                    size="small"
                    placeholder="不改就留空"
                    @update:model-value="(v: string) => setOpt(g.form, `${g.code}.${o}`, v)"
                  />
                </label>
              </div>
            </div>
          </ElCollapseItem>
        </ElCollapse>

        <div class="mki__nav">
          <ElButton @click="prev">上一步</ElButton>
          <ElButton type="primary" @click="next">下一步</ElButton>
        </div>
      </section>

      <!-- ③ 绑定部门 -->
      <section v-show="step === 2" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">绑定部门</h3>
          <span class="mk-card__sub">应用里按部门设置的默认值、数据范围、消息接收和审批条件，换成你企业的部门</span>
        </div>
        <ElSkeleton v-if="wizardLoading && !wizard" :rows="3" animated />
        <MarketBindingsEditor
          v-else
          v-model="bindings"
          section="departments"
          :roles="roles"
          :departments="departments"
          :company-departments="companyDepartments"
          :object-name="formName"
        />
        <ElAlert
          v-if="unboundDepts.length"
          type="info"
          :closable="false"
          show-icon
          class="mt-12px"
          :title="`还有 ${unboundDepts.length} 个部门没绑定：不影响安装，对应设置先留空，装好后到待办里补。`"
        />
        <div class="mki__nav">
          <ElButton @click="prev">上一步</ElButton>
          <ElButton type="primary" @click="next">下一步</ElButton>
        </div>
      </section>

      <!-- ④ 确认 -->
      <section v-if="step === 3" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">确认安装</h3>
          <ElButton size="small" :loading="wizardLoading" @click="loadWizard">重新检查</ElButton>
        </div>
        <dl class="mk-kv mb-16px">
          <dt>装到</dt>
          <dd>
            {{ KIND_TEXT[target.kind] ?? target.kind }}
            <template v-if="target.name">「{{ target.name }}」</template>
          </dd>
          <template v-if="match">
            <dt>字段</dt>
            <dd>
              {{ match.requires.length }} 个，{{ Object.keys(fieldMap).length }} 个手动对应{{ target.add_missing ? '，对不上的自动补建' : '' }}
            </dd>
          </template>
          <dt>角色</dt>
          <dd>
            {{ roles.length ? `${Object.values(bindings.roles).filter((r) => r.mode === 'members').length} 个指定成员，其余由安装人负责` : '无' }}
          </dd>
          <dt>部门</dt>
          <dd>
            <template v-if="departments.length">
              {{ departments.length - unboundDepts.length }} / {{ departments.length }} 个已绑定
              <span v-if="unboundDepts.length" class="mk-muted">（{{ unboundDepts.map((d) => d.name).join('、') }} 装好后到待办里补）</span>
            </template>
            <template v-else>无</template>
          </dd>
        </dl>
        <ul v-if="checks?.items.length" class="mki__checks">
          <li v-for="(i, n) in checks.items" :key="n" :class="`is-${i.level}`">{{ i.msg }}</li>
        </ul>
        <div class="mki__nav">
          <ElButton @click="prev">上一步</ElButton>
          <ElButton type="primary" :loading="installing" :disabled="limited || blocking.length > 0" @click="install(false)">开始安装</ElButton>
        </div>
      </section>

      <!-- ⑤ 进度 -->
      <section v-if="step === STEP_PROGRESS && taskId" class="mk-card">
        <TaskProgress :task-id="taskId" :title="`安装「${product?.title ?? ''}」`" @done="onDone" />

        <template v-if="finished">
          <ElResult v-if="isTaskOk(finished.status)" icon="success" title="安装完成">
            <template #sub-title>
              <p class="mk-muted">打开一次就算确认交付；售后期从确认交付起算。</p>
            </template>
            <template #extra>
              <div v-if="todos.length" class="mki__todo">
                <h4>接下来要做的事</h4>
                <ul>
                  <li v-for="(t, i) in todos" :key="i">
                    <ElTag v-if="t.kind === 'department'" size="small" type="warning" effect="plain" class="mr-4px">部门</ElTag>
                    {{ t.msg }}
                    <ElButton v-if="t.url" link type="primary" size="small" @click="openTodo(t)">去处理</ElButton>
                  </li>
                </ul>
              </div>
              <ElButton type="primary" @click="openSystem">打开并确认交付</ElButton>
              <ElButton @click="router.push({ name: 'app-market_my-apps' as never })">回我的应用</ElButton>
            </template>
          </ElResult>
          <ElResult v-else icon="error" title="安装没有完成">
            <template #sub-title>
              <p class="mk-muted">
                已自动清理装了一半的内容。可以调整后重试；如果是应用本身的问题，可以在订单里申请「安装失败退款」（需平台审核，显示「待平台审核」）。
              </p>
            </template>
            <template #extra>
              <ElButton type="primary" @click="retry">调整后重试</ElButton>
              <ElButton v-if="lic.source_order_no" @click="router.push({ name: 'app-market_orders' as never, query: { no: lic.source_order_no } })">去订单申请售后</ElButton>
            </template>
          </ElResult>
        </template>
      </section>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mki {
  &__steps {
    background: transparent;
  }

  &__nav {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 20px;

    .el-button + .el-button {
      margin-left: 0;
    }
  }

  &__rejected {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-color-warning);
  }

  &__opt {
    margin-bottom: 12px;

    b {
      font-size: 13px;
    }
  }

  &__opt-list {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 8px;
    margin-top: 6px;

    label {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 13px;

      span {
        flex: 0 0 90px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
      }
    }
  }

  &__checks {
    margin: 0;
    padding-left: 18px;
    font-size: 13px;
    line-height: 1.9;

    .is-error {
      color: var(--el-color-danger);
    }

    .is-warn {
      color: var(--el-color-warning);
    }

    .is-info {
      color: var(--el-text-color-secondary);
    }
  }

  &__todo {
    max-width: 520px;
    margin: 0 auto 16px;
    padding: 12px 16px;
    border-radius: 10px;
    text-align: left;
    background: var(--el-fill-color-lighter);

    h4 {
      margin: 0 0 6px;
      font-size: 14px;
    }

    ul {
      margin: 0;
      padding-left: 18px;
      font-size: 13px;
      line-height: 1.9;
    }
  }
}
</style>
