<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElProgress,
  ElSelect,
  ElSkeleton,
  ElStep,
  ElSteps,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  BUILD_STATUS,
  ScanReport,
  SellerStatusTag,
  handleSellerError,
  isFeatureOff,
  refLabel,
} from '@/components/market-seller';
import {
  buildPartnerProduct,
  createPartnerVersion,
  estimatePartnerVersion,
  fetchPartnerBuild,
  fetchPartnerBuildScope,
  submitPartnerVersion,
} from '@/service/api/market-partner';
import { fetchOrgMembers } from '@/service/api/org';

/**
 * 打包向导（M3 §9.3「伙伴端」：勾对象 → 角色归并 → 可本地化选项 → 外链声明 → 打包 → 扫描报告 → 建版本 → 提审）。
 *
 * - 对象清单来自 build-scope（MB 未交付时允许跳过，按「整系统默认」打包，由后端决定对象范围）；
 * - 打包是 installer 异步任务：每 1.5 秒查 builds/{id}，弹窗关闭或页面卸载立刻停止轮询；
 * - 报告里有阻断项（error）不能建版本：error 会挡住上架（G1），warning 进人审；
 * - 建版本时先做小 / 大版本预估（diff_score），让伙伴知道要走多长的审核。
 * MKI 集成：MB 打包即建版本（版本号、更新日志要在打包前给），所以版本表单挪到第 1 步；「建版本」一步只确认打包生成的版本并给预估。
 */
defineOptions({ name: 'MarketWorksBuildWizard' });

const props = defineProps<{ modelValue: boolean; productId: number | null; productTitle?: string; readonly?: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [v: boolean]; done: [version: Api.MarketPartner.Version | null] }>();

const visible = computed({ get: () => props.modelValue, set: (v) => emit('update:modelValue', v) });

const step = ref(0);
const scopeLoading = ref(false);
const scopeMissing = ref(false);
const objects = ref<Record<string, any>[]>([]);
// members：本企业成员（iam 成员 id）——包里审批人 / 抄送人 / 发布范围引用到的成员要归到某个角色，否则机审 G1 报 UNMAPPED_MEMBER
const roles = ref<{ key: string; name: string; members?: (number | string)[]; merge_to?: string; manual?: boolean }[]>([]);
const memberOptions = ref<{ id: number; label: string }[]>([]);
const memberLoading = ref(false);
let roleSeq = 0;

async function searchMembers(keyword = '') {
  memberLoading.value = true;
  try {
    const r: any = await fetchOrgMembers({ keyword: keyword || undefined, page: 1, page_size: 50 });
    const list: any[] = Array.isArray(r?.items) ? r.items : Array.isArray(r?.data) ? r.data : Array.isArray(r) ? r : [];
    const seen = new Map(memberOptions.value.map((o) => [o.id, o]));
    for (const m of list) {
      const id = Number(m?.id);
      if (id > 0) seen.set(id, { id, label: `${m.display_name ?? '成员'}${m.primary_department_name ? `（${m.primary_department_name}）` : ''} #${id}` });
    }
    memberOptions.value = [...seen.values()];
  } catch {
    // 读不到成员列表时仍可手填成员 id（allow-create）
  } finally {
    memberLoading.value = false;
  }
}

function addRole() {
  roleSeq += 1;
  roles.value.push({ key: `role:r${Date.now().toString(36)}${roleSeq}`, name: '', members: [], merge_to: '', manual: true });
  if (!memberOptions.value.length) searchMembers();
}

function removeRole(i: number) {
  roles.value.splice(i, 1);
}

/** 报告里的 UNMAPPED_MEMBER（成员 #id 没有归入任何角色）：列出来提示伙伴补映射 */
const unmappedMembers = computed(() => {
  const r = reportItems.value;
  const list: any[] = Array.isArray(r) ? r : r ? Object.values(r).flat() : [];
  const ids = new Set<number>();
  for (const it of list) {
    if (String(it?.code ?? '') !== 'UNMAPPED_MEMBER') continue;
    const m = /#(\d+)/.exec(String(it?.message ?? it?.msg ?? ''));
    if (m) ids.add(Number(m[1]));
  }
  return [...ids];
});

/** 回到第 1 步，把报告里没归并的成员放进一个新角色，伙伴改名后重新打包 */
function mapUnmapped() {
  const ids = unmappedMembers.value;
  if (!ids.length) return;
  roleSeq += 1;
  roles.value.push({ key: `role:r${Date.now().toString(36)}${roleSeq}`, name: '', members: ids, merge_to: '', manual: true });
  for (const id of ids) if (!memberOptions.value.some((o) => o.id === id)) memberOptions.value.push({ id, label: `成员 #${id}` });
  build.value = null;
  step.value = 0;
}
const localizable = ref<{ key: string; label: string; selected: boolean }[]>([]);
const network = ref<string[]>([]);
const networkInput = ref('');
const withDemo = ref(false);

const building = ref(false);
const build = ref<Api.MarketPartner.Build | null>(null);
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let alive = true;

const versionForm = reactive({ version: '', changelog: '', edition: '' });
const estimate = ref<Record<string, any> | null>(null);
const savingVersion = ref(false);
const createdVersion = ref<Api.MarketPartner.Version | null>(null);
const submitting = ref(false);

function reset() {
  step.value = 0;
  build.value = null;
  estimate.value = null;
  createdVersion.value = null;
  versionForm.version = '';
  versionForm.changelog = '';
  versionForm.edition = '';
  stopPoll();
}

async function loadScope() {
  if (!props.productId) return;
  scopeLoading.value = true;
  scopeMissing.value = false;
  try {
    const d = await fetchPartnerBuildScope(props.productId);
    objects.value = (Array.isArray(d.objects) ? d.objects : []).map((o: Record<string, any>) => ({ ...o, selected: o.selected ?? true }));
    roles.value = (Array.isArray(d.roles) ? d.roles : []).map((r: Record<string, any>) => ({
      key: String(r.key ?? r.name),
      name: String(r.name ?? r.key),
      members: r.members,
      merge_to: r.merge_to ?? '',
    }));
    localizable.value = (Array.isArray(d.localizable) ? d.localizable : []).map((x: Record<string, any>) => ({
      key: String(x.key),
      label: String(x.label ?? x.key),
      selected: Boolean(x.selected ?? true),
    }));
    network.value = Array.isArray(d.network) ? d.network.map(String) : [];
  } catch (e) {
    // 清单接口没就绪也能打包：后端按「整个来源」导出
    if (isFeatureOff(e).off) scopeMissing.value = true;
    else handleSellerError(e, '读取对象清单失败');
    objects.value = [];
  } finally {
    scopeLoading.value = false;
  }
}

watch(
  () => [props.modelValue, props.productId] as const,
  ([open]) => {
    if (open) {
      reset();
      loadScope();
    } else stopPoll();
  },
  { immediate: true },
);

function addDomain() {
  const v = networkInput.value.trim().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
  if (!v) return;
  if (!/^[a-z0-9.-]+\.[a-z]{2,}$/i.test(v)) {
    ElMessage.warning('请填写域名，例如 api.example.com');
    return;
  }
  if (!network.value.includes(v)) network.value.push(v);
  networkInput.value = '';
}

function stopPoll() {
  if (pollTimer) clearTimeout(pollTimer);
  pollTimer = null;
}

const buildDone = computed(() => ['SUCCEEDED', 'DONE', 'FAILED', 'BLOCKED'].includes(String(build.value?.status ?? '')));
const reportItems = computed(() => {
  const b = build.value;
  if (!b) return null;
  return (b.reports ?? b.report ?? null) as any;
});
const errorCount = computed(() => {
  const r = reportItems.value;
  const list: any[] = Array.isArray(r) ? r : r ? Object.values(r).flat() : [];
  return list.filter((i) => String(i?.level ?? '').toLowerCase() === 'error').length;
});

async function poll(id: number) {
  if (!alive || !props.modelValue) return;
  try {
    build.value = await fetchPartnerBuild(id);
  } catch (e) {
    handleSellerError(e, '查询打包进度失败', { silent: true });
  }
  if (buildDone.value) {
    building.value = false;
    step.value = 2;
    return;
  }
  pollTimer = setTimeout(() => poll(id), 1500);
}

async function startBuild() {
  if (!props.productId) return;
  if (!/^\d+\.\d+\.\d+$/.test(versionForm.version.trim())) {
    ElMessage.warning('版本号格式为 主.次.修订，例如 1.0.0');
    return;
  }
  if (!versionForm.changelog.trim()) {
    ElMessage.warning('每个版本都要写更新日志');
    return;
  }
  if (roles.value.some((r) => r.manual && (!r.name.trim() || !(r.members ?? []).length))) {
    ElMessage.warning('自己加的角色要填角色名并选至少一个成员');
    return;
  }
  building.value = true;
  step.value = 1;
  try {
    const body = {
      objects: objects.value.filter((o) => o.selected).map((o) => o.key),
      roles: roles.value.map((r) => ({
        key: r.key,
        name: r.name.trim() || r.key,
        merge_to: r.merge_to || null,
        members: (r.members ?? []).map((m) => Number(m)).filter((m) => Number.isInteger(m) && m > 0),
      })),
      localizable: localizable.value.filter((x) => x.selected).map((x) => x.key),
      network: network.value,
      demo: withDemo.value,
      version: versionForm.version.trim(),
      changelog: versionForm.changelog.trim(),
      edition: versionForm.edition || undefined,
    };
    const r = await buildPartnerProduct(props.productId, body);
    build.value = { id: r.build_id, status: 'QUEUED' };
    poll(r.build_id);
  } catch (e) {
    building.value = false;
    step.value = 0;
    handleSellerError(e, '打包失败');
  }
}

async function doEstimate() {
  if (!props.productId || !build.value?.id) return;
  try {
    estimate.value = await estimatePartnerVersion(props.productId, { build_id: build.value.id });
  } catch {
    estimate.value = null; // 预估只是提示，取不到不拦
  }
}

watch(step, (s) => {
  if (s === 3) doEstimate();
});

async function saveVersion() {
  if (!props.productId || !build.value?.id) return;
  savingVersion.value = true;
  try {
    createdVersion.value = await createPartnerVersion(props.productId, { build_id: build.value.id });
    step.value = 4;
  } catch (e) {
    handleSellerError(e, '建版本失败');
  } finally {
    savingVersion.value = false;
  }
}

async function submit() {
  if (!props.productId || !createdVersion.value) return;
  submitting.value = true;
  try {
    const v = await submitPartnerVersion(props.productId, createdVersion.value.id);
    ElMessage.success('已提审：机审约 10 分钟，试装约 30 分钟，人审 2 个工作日内');
    emit('done', v);
    visible.value = false;
  } catch (e) {
    handleSellerError(e, '提审失败');
  } finally {
    submitting.value = false;
  }
}

function finishWithoutSubmit() {
  emit('done', createdVersion.value);
  visible.value = false;
}

onBeforeUnmount(() => {
  alive = false;
  stopPoll();
});
</script>

<template>
  <ElDialog v-model="visible" :title="`打包与提审 · ${productTitle || ''}`" width="960px" destroy-on-close :close-on-click-modal="false">
    <ElSteps :active="step" finish-status="success" align-center class="bw-steps">
      <ElStep title="选对象" />
      <ElStep title="打包" />
      <ElStep title="扫描报告" />
      <ElStep title="建版本" />
      <ElStep title="提审" />
    </ElSteps>

    <!-- 1 选对象 / 角色 / 本地化 / 外链 -->
    <div v-if="step === 0" class="bw-body">
      <ElSkeleton v-if="scopeLoading" :rows="6" animated />
      <template v-else>
        <ElAlert
          v-if="scopeMissing"
          type="info"
          :closable="false"
          show-icon
          title="对象清单暂不可用：将按整个来源打包，打包后在扫描报告里检查结果。"
        />
        <div class="ms-section-title">版本</div>
        <ElForm label-width="96px" class="bw-form">
          <ElFormItem label="版本号" required>
            <ElInput v-model="versionForm.version" placeholder="1.0.0" style="width: 200px" :disabled="readonly" />
          </ElFormItem>
          <ElFormItem label="版本档">
            <ElInput v-model="versionForm.edition" placeholder="可选，如 标准版 / 专业版" style="width: 240px" :disabled="readonly" />
          </ElFormItem>
          <ElFormItem label="更新日志" required>
            <ElInput
              v-model="versionForm.changelog"
              type="textarea"
              :rows="3"
              maxlength="2000"
              show-word-limit
              placeholder="这个版本新增 / 修改了什么；有删字段、改类型的要写明"
              :disabled="readonly"
            />
          </ElFormItem>
        </ElForm>
        <div v-if="objects.length" class="ms-section-title">打包哪些对象</div>
        <ElTable v-if="objects.length" :data="objects" size="small" max-height="260" border>
          <ElTableColumn width="50">
            <template #default="{ row }">
              <ElCheckbox v-model="row.selected" :disabled="row.required || readonly" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="对象" min-width="220">
            <template #default="{ row }">
              {{ row.name || refLabel(row.key) }}
              <ElTag v-if="row.required" size="small" type="info">必选</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="120">
            <template #default="{ row }">{{ refLabel(row.key).split(' ')[0] || row.kind }}</template>
          </ElTableColumn>
          <ElTableColumn label="说明" min-width="180">
            <template #default="{ row }"><span class="ms-sub">{{ row.note || '' }}</span></template>
          </ElTableColumn>
        </ElTable>

        <div class="ms-section-title">角色归并</div>
        <p class="ms-sub">审批人、抄送人、发布范围里的具体成员不能随包走，要归到「角色」上，买家安装时再绑定到自己的人。</p>
        <ElEmpty v-if="!roles.length" :image-size="48" description="还没有角色：系统里的审批人、抄送人、发布范围用到具体成员时，请加角色并选上这些成员" />
        <ElTable v-else :data="roles" size="small" border>
          <ElTableColumn label="角色" min-width="160">
            <template #default="{ row }"><ElInput v-model="row.name" size="small" placeholder="如：安全员" :disabled="readonly" /></template>
          </ElTableColumn>
          <ElTableColumn label="归入这个角色的成员" min-width="260">
            <template #default="{ row }">
              <ElSelect
                v-model="row.members"
                multiple
                filterable
                remote
                allow-create
                default-first-option
                size="small"
                style="width: 100%"
                placeholder="搜本企业成员"
                :remote-method="searchMembers"
                :loading="memberLoading"
                :disabled="readonly"
                @focus="memberOptions.length || searchMembers()"
              >
                <ElOption v-for="o in memberOptions" :key="o.id" :label="o.label" :value="o.id" />
              </ElSelect>
            </template>
          </ElTableColumn>
          <ElTableColumn label="并入角色（可选）" min-width="140">
            <template #default="{ row }">
              <ElInput v-model="row.merge_to" size="small" placeholder="同名即合并" :disabled="readonly" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="64">
            <template #default="{ $index }">
              <ElButton link type="danger" size="small" :disabled="readonly" @click="removeRole($index)">删除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElButton size="small" style="margin-top: 8px" :disabled="readonly" @click="addRole">加角色</ElButton>

        <template v-if="localizable.length">
          <div class="ms-section-title">可本地化选项</div>
          <p class="ms-sub">勾选的下拉选项、默认值，买家安装时可以改成自己的叫法。</p>
          <div class="bw-checks">
            <ElCheckbox v-for="x in localizable" :key="x.key" v-model="x.selected" :disabled="readonly">{{ x.label }}</ElCheckbox>
          </div>
        </template>

        <div class="ms-section-title">外链声明</div>
        <p class="ms-sub">包里用到的外部域名都要声明，未声明的外链在机审 G4 一律驳回。</p>
        <div class="bw-domains">
          <ElTag v-for="d in network" :key="d" :closable="!readonly" @close="network = network.filter((x) => x !== d)">{{ d }}</ElTag>
          <ElInput v-model="networkInput" size="small" placeholder="api.example.com" class="bw-domain-input" :disabled="readonly" @keyup.enter="addDomain" />
          <ElButton size="small" :disabled="readonly" @click="addDomain">添加</ElButton>
        </div>

        <div class="ms-section-title">示例数据</div>
        <label class="bw-demo">
          <ElSwitch v-model="withDemo" :disabled="readonly" />
          <span>附带示例数据（二批对象，平台开放「示例数据随包」后才会生效）</span>
        </label>
      </template>
    </div>

    <!-- 2 打包中 -->
    <div v-else-if="step === 1" class="bw-body bw-center">
      <SellerStatusTag :map="BUILD_STATUS" :value="build?.status ?? 'QUEUED'" />
      <ElProgress :percentage="Math.min(99, Number(build?.progress ?? 10))" :stroke-width="10" class="bw-progress" />
      <p class="ms-sub">正在导出并扫描（市场规范、数据残留、个人信息、内容安全）。可以关掉弹窗，稍后在作品库里看结果。</p>
    </div>

    <!-- 3 报告 -->
    <div v-else-if="step === 2" class="bw-body">
      <ElAlert v-if="build?.status === 'FAILED'" type="error" :closable="false" show-icon :title="`打包失败：${build?.error || '请查看下方报告'}`" />
      <ElAlert
        v-else-if="errorCount"
        type="error"
        :closable="false"
        show-icon
        :title="`有 ${errorCount} 个阻断项，修改原系统后重新打包`"
        description="阻断项会挡住上架（G1）；提示项会进人审。"
      />
      <ElAlert v-else type="success" :closable="false" show-icon title="没有阻断项，可以建版本" />
      <ElAlert v-if="unmappedMembers.length" type="warning" :closable="false" show-icon style="margin-bottom: 8px">
        <template #title>
          有 {{ unmappedMembers.length }} 个成员没有归入角色（{{ unmappedMembers.map((x) => '#' + x).join('、') }}）。
          <ElButton link type="primary" :disabled="readonly" @click="mapUnmapped">归到新角色并重新打包</ElButton>
        </template>
      </ElAlert>
      <ScanReport :report="reportItems" class="bw-report" />
    </div>

    <!-- 4 建版本 -->
    <div v-else-if="step === 3" class="bw-body">
      <ElAlert
        v-if="estimate"
        :type="estimate.is_major ? 'warning' : 'info'"
        :closable="false"
        show-icon
        :title="estimate.is_major ? '预计为大版本：走全流程审核（约 2 个工作日）' : '预计为小版本：机审 + 试装，人审只看差异（约 4 个工作小时）'"
        :description="estimate.diff_score !== undefined ? `结构差异 ${Math.round(Number(estimate.diff_score) * 100)}%${estimate.reason ? `；${estimate.reason}` : ''}` : undefined"
      />
      <ElForm label-width="96px" class="bw-form">
        <ElFormItem label="版本号">{{ versionForm.version }}<span v-if="versionForm.edition" class="ms-sub">（{{ versionForm.edition }}）</span></ElFormItem>
        <ElFormItem label="更新日志"><span class="ms-sub">{{ versionForm.changelog }}</span></ElFormItem>
      </ElForm>
    </div>

    <!-- 5 提审 -->
    <div v-else class="bw-body bw-center">
      <p>
        版本 <b>{{ createdVersion?.version }}</b> 已建好。提审后依次进行：机审 → 试装 → （升级演练）→ 查重 → 人审 → 签名发布。
      </p>
      <p class="ms-sub">审核期间旧版本照常销售；被驳回会附上原因与定位，改完可一键重提。</p>
    </div>

    <template #footer>
      <template v-if="step === 0">
        <ElButton @click="visible = false">取消</ElButton>
        <ElButton type="primary" :loading="building" :disabled="readonly || !productId" @click="startBuild">开始打包</ElButton>
      </template>
      <template v-else-if="step === 1">
        <ElButton @click="visible = false">关闭</ElButton>
      </template>
      <template v-else-if="step === 2">
        <ElButton @click="step = 0">重新打包</ElButton>
        <ElButton type="primary" :disabled="readonly || errorCount > 0 || build?.status === 'FAILED'" @click="step = 3">下一步：建版本</ElButton>
      </template>
      <template v-else-if="step === 3">
        <ElButton @click="step = 2">上一步</ElButton>
        <ElButton type="primary" :loading="savingVersion" :disabled="readonly" @click="saveVersion">确认版本</ElButton>
      </template>
      <template v-else>
        <ElButton @click="finishWithoutSubmit">稍后提审</ElButton>
        <ElButton type="primary" :loading="submitting" :disabled="readonly" @click="submit">提交审核</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.bw-steps {
  margin-bottom: 18px;
}

.bw-body {
  min-height: 260px;
}

.bw-center {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 14px;
  text-align: center;
}

.bw-progress {
  width: 70%;
}

.bw-checks {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
}

.bw-domains {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.bw-domain-input {
  width: 220px;
}

.bw-demo {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}

.bw-report {
  margin-top: 10px;
}

.bw-form {
  margin-top: 14px;
}
</style>
