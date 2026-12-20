<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElTag,
} from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled, Delete, Plus, Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { APPLICATION_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { fetchMarketFrontCategories, fetchPartnerApplication, savePartnerApplication } from '@/service/api/market-partner';

/**
 * 合作伙伴中心 · 申请上架资格（契约 §8 partner-center_market-apply；MS2 SelfApply；开关 self_apply，二期）。
 * 市场一期是白名单邀请制（K1）：只开认证档及以上、只开软件类（系统、模板、AI 小工具、同伙伴组合）。
 * 自助申请 = 先看四道闸门（伙伴状态、能力、权益、类目 + 保证金，M2 §1.1）是否满足，再提交主营类目与案例，平台审核通过后进白名单。
 * 闸门结果以服务端为准，这里只展示与引导去完成（fix_url）。
 */
defineOptions({ name: 'PartnerCenterMarketApply' });

const router = useRouter();

/** K1：一期只开软件类 */
const TYPE_OPTIONS = [
  { value: 'APP_SYSTEM', label: '整系统' },
  { value: 'TEMPLATE', label: '模板' },
  { value: 'AI_TOOL', label: 'AI 小工具' },
  { value: 'BUNDLE', label: '同服务商组合' },
];

const loading = ref(true);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const app = ref<Api.MarketPartner.Application>({ status: 'NONE' });
const categories = ref<{ id: number; name: string; parent_id?: number | null }[]>([]);
interface CaseRow {
  title: string;
  desc: string;
}
const form = ref({ category_ids: [] as number[], product_types: [] as string[], intro: '', cases: [] as CaseRow[], contact_name: '', contact_phone: '' });
const saving = ref(false);

const editable = computed(() => ['NONE', 'DRAFT', 'REJECTED', 'WITHDRAWN'].includes(app.value.status));
const gates = computed(() => app.value.gates ?? []);
const gatesPassed = computed(() => gates.value.length > 0 && gates.value.every((g) => g.passed));

async function load() {
  loading.value = true;
  try {
    app.value = await fetchPartnerApplication();
    off.value = { off: false };
    form.value = {
      category_ids: [...(app.value.category_ids ?? [])],
      product_types: [...(app.value.product_types ?? [])],
      intro: app.value.intro ?? '',
      cases: Array.isArray(app.value.cases) ? app.value.cases.map((c: any) => ({ title: String(c.title ?? ''), desc: String(c.desc ?? c.description ?? '') })) : [],
      contact_name: String(app.value.contact_name ?? ''),
      contact_phone: String(app.value.contact_phone ?? ''),
    };
    await loadCategories();
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '申请信息加载失败');
  } finally {
    loading.value = false;
  }
}

/** 前台类目：市场企业端的类目接口（MB Discovery /market/categories），取不到时允许不选（由平台审核时补） */
async function loadCategories() {
  if (categories.value.length) return;
  try {
    const list = await fetchMarketFrontCategories();
    categories.value = list.map((c: any) => ({ id: Number(c.id), name: String(c.name ?? c.title ?? c.id), parent_id: c.parent_id ?? null }));
  } catch {
    categories.value = [];
  }
}

function addCase() {
  if (form.value.cases.length >= 5) return;
  form.value.cases.push({ title: '', desc: '' });
}

function payload() {
  return {
    category_ids: form.value.category_ids,
    product_types: form.value.product_types,
    intro: form.value.intro.trim(),
    cases: form.value.cases.filter((c) => c.title.trim()).map((c) => ({ title: c.title.trim(), desc: c.desc.trim() })),
    // MKI：MS2 申请单要联系人；主营类目没有单独字段，按名称写进介绍，平台审核时在白名单里设
    contact_name: form.value.contact_name.trim(),
    contact_phone: form.value.contact_phone.trim(),
    category_names: categories.value.filter((c) => form.value.category_ids.includes(c.id)).map((c) => c.name),
  };
}

async function save(submit: boolean) {
  const p = payload();
  if (submit) {
    if (!p.product_types.length || !p.intro || !p.contact_name || !p.contact_phone || (categories.value.length && !p.category_ids.length)) {
      ElMessage.warning('请选择主营类目、商品类型，填写介绍和联系人');
      return;
    }
    if (gates.value.length && !gatesPassed.value) {
      try {
        await ElMessageBox.confirm('还有资格条件未满足，提交后可能被驳回。仍要提交吗？', '提交申请', { type: 'warning' });
      } catch {
        return;
      }
    }
  }
  saving.value = true;
  try {
    app.value = await savePartnerApplication(p, submit);
    ElMessage.success(submit ? '已提交，平台审核后会通知你' : '已保存草稿');
  } catch (e) {
    handleSellerError(e, submit ? '提交失败' : '保存失败');
  } finally {
    saving.value = false;
  }
}

function go(url?: string | null) {
  if (!url) return;
  if (/^https?:/.test(url)) window.open(url, '_blank', 'noopener');
  else router.push(url);
}

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>申请上架资格</h2>
        <p>应用市场目前为邀请制：认证档及以上的伙伴可以申请上架软件类商品（系统、模板、AI 小工具、同服务商组合），通过后进入上架白名单。</p>
      </div>
      <div class="pp-head__actions"><ElButton :icon="Refresh" @click="load">刷新</ElButton></div>
    </div>

    <SellerFeatureOff v-if="off.off" class="pp-card" :feature="featureName(off.feature || 'self_apply')" :not-ready="off.notReady" @retry="load" />
    <ElSkeleton v-else-if="loading" :rows="6" animated class="pp-card" />
    <template v-else>
      <div class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">申请状态 <SellerStatusTag :map="APPLICATION_STATUS" :value="app.status" /></h3>
          <span v-if="app.submitted_at" class="ms-sub">提交于 {{ formatDateTime(app.submitted_at) }}</span>
        </div>
        <ElAlert v-if="app.status === 'REJECTED'" type="error" :closable="false" show-icon :title="`未通过：${app.reject_reason || '请按平台意见补充后重新提交'}`" />
        <ElAlert v-else-if="app.status === 'SUBMITTED'" type="info" :closable="false" show-icon title="平台审核中，一般 3 个工作日内给出结果。" />
        <ElAlert
          v-else-if="app.status === 'APPROVED' || app.status === 'WHITELISTED'"
          type="success"
          :closable="false"
          show-icon
          title="已进入上架白名单，可以到「作品与上架」新建作品。"
        >
          <ElButton link type="primary" @click="router.push('/partner-center/market-works')">去作品与上架</ElButton>
        </ElAlert>
      </div>

      <div class="pp-card">
        <h3 class="pp-card__title">资格条件 <small>以平台实时判定为准</small></h3>
        <div v-if="gates.length" class="ap-gates">
          <div v-for="g in gates" :key="g.key" class="ap-gate" :class="{ 'is-bad': !g.passed }">
            <component :is="g.passed ? CircleCheckFilled : CircleCloseFilled" class="ap-gate__icon" />
            <div class="ap-gate__body">
              <div class="ap-gate__label">{{ g.label || g.key }}</div>
              <div v-if="g.detail" class="ms-sub">{{ g.detail }}</div>
            </div>
            <ElButton v-if="!g.passed && g.fix_url" size="small" type="primary" link @click="go(g.fix_url)">去完成</ElButton>
          </div>
        </div>
        <ElEmpty v-else description="资格条件暂未返回" :image-size="56" />
      </div>

      <div class="pp-card">
        <h3 class="pp-card__title">申请信息</h3>
        <ElForm label-width="96px" :disabled="!editable">
          <ElFormItem label="主营类目" :required="categories.length > 0">
            <ElCheckboxGroup v-if="categories.length" v-model="form.category_ids">
              <ElCheckbox v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</ElCheckbox>
            </ElCheckboxGroup>
            <span v-else class="ms-sub">类目暂未加载，提交后由平台审核时确认</span>
          </ElFormItem>
          <ElFormItem label="商品类型" required>
            <ElCheckboxGroup v-model="form.product_types">
              <ElCheckbox v-for="t in TYPE_OPTIONS" :key="t.value" :value="t.value">{{ t.label }}</ElCheckbox>
            </ElCheckboxGroup>
            <div class="ms-sub ap-full">服务商品、联合组合等将在后续期次开放。</div>
          </ElFormItem>
          <ElFormItem label="联系人" required>
            <ElInput v-model="form.contact_name" maxlength="64" style="width: 200px" />
            <ElInput v-model="form.contact_phone" maxlength="32" placeholder="联系电话" style="width: 200px; margin-left: 8px" />
          </ElFormItem>
          <ElFormItem label="团队与产品介绍" required>
            <ElInput v-model="form.intro" type="textarea" :rows="5" maxlength="2000" show-word-limit placeholder="擅长的行业、已交付的系统、计划上架的商品" />
          </ElFormItem>
          <ElFormItem label="案例">
            <div class="ap-cases">
              <div v-for="(c, i) in form.cases" :key="i" class="ap-case">
                <ElInput v-model="c.title" placeholder="案例名称（不要写客户企业名）" maxlength="64" />
                <ElInput v-model="c.desc" type="textarea" :rows="2" placeholder="做了什么、效果如何" maxlength="500" />
                <ElButton :icon="Delete" link type="danger" @click="form.cases.splice(i, 1)">删除</ElButton>
              </div>
              <ElButton v-if="editable && form.cases.length < 5" :icon="Plus" size="small" @click="addCase">添加案例</ElButton>
              <ElTag v-if="!form.cases.length" type="info" size="small">选填，最多 5 个</ElTag>
            </div>
          </ElFormItem>
        </ElForm>
        <div v-if="editable" class="pp-actions">
          <ElButton type="primary" :loading="saving" @click="save(true)">提交申请</ElButton>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ap-gates {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 10px;
}

.ap-gate {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-color-success-light-9);

  &__icon {
    width: 20px;
    height: 20px;
    flex-shrink: 0;
    color: var(--el-color-success);
  }

  &__body {
    flex: 1;
  }

  &__label {
    font-weight: 500;
  }

  &.is-bad {
    background: var(--el-color-danger-light-9);

    .ap-gate__icon {
      color: var(--el-color-danger);
    }
  }
}

.ap-full {
  width: 100%;
}

.ap-cases {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
}

.ap-case {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 10px;
  border-radius: 8px;
  border: 1px dashed var(--el-border-color);
}
</style>
