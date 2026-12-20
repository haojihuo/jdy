<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { handleSellerError } from '@/components/market-seller';
import { fetchCategories, fetchTags, fetchTaxCodes, saveCategory, saveTag, saveTaxCode } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 类目、标签、税目（契约 §8 platform-manage_market-categories；MA Catalog）。
 *
 * - 前台类目（FRONT，买家浏览用）与后台类目（BACK，挂税目、准入规则、定价规则 L1 作用域）分开维护；
 * - 后台类目映射税目（发票品目，06）：没配时商品按类型默认 SOFTWARE / IT_SERVICE；
 * - 准入 admission：伙伴主营类目白名单与保证金要求等（JSON，按 MB 约定解析）；
 * - 类目不删除只停用（已有商品挂着）。
 */
defineOptions({ name: 'PlatformManageMarketCategories' });

type Cat = Api.MarketAdmin.Category & { children?: Cat[] };

const tab = ref('categories');
const kind = ref<'FRONT' | 'BACK'>('BACK');
const loading = ref(false);
const cats = ref<Api.MarketAdmin.Category[]>([]);
const tags = ref<Api.MarketAdmin.Tag[]>([]);
const taxCodes = ref<Api.MarketAdmin.TaxCode[]>([]);

const tree = computed<Cat[]>(() => {
  const list = cats.value.filter((c) => c.kind === kind.value).map((c) => ({ ...c, children: [] as Cat[] }));
  const byId = new Map(list.map((c) => [c.id, c]));
  const roots: Cat[] = [];
  for (const c of list) {
    const parent = c.parent_id ? byId.get(c.parent_id) : undefined;
    if (parent) parent.children!.push(c);
    else roots.push(c);
  }
  // 空 children 去掉，避免表格出现展开箭头
  const strip = (arr: Cat[]) => arr.forEach((c) => (c.children!.length ? strip(c.children!) : delete c.children));
  strip(roots);
  return roots;
});

async function load() {
  loading.value = true;
  try {
    [cats.value, tags.value, taxCodes.value] = await Promise.all([fetchCategories(), fetchTags(), fetchTaxCodes()]);
  } catch (e) {
    handleSellerError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function taxName(code?: string | null) {
  if (!code) return '';
  const t = taxCodes.value.find((x) => x.code === code);
  return t ? `${t.name}（${(t.tax_rate_bp / 100).toFixed(0)}%）` : code;
}

// ---------------- 类目编辑 ----------------
const catVisible = ref(false);
const catSaving = ref(false);
const catId = ref<number | undefined>();
const catForm = reactive({
  parent_id: null as number | null,
  code: '',
  name: '',
  sort: 0,
  icon: '',
  tax_code: '' as string,
  admission: '',
  status: 'ACTIVE',
});

function openCat(c?: Api.MarketAdmin.Category, parentId?: number) {
  catId.value = c?.id;
  Object.assign(catForm, {
    parent_id: c?.parent_id ?? parentId ?? null,
    code: c?.code ?? '',
    name: c?.name ?? '',
    sort: c?.sort ?? 0,
    icon: c?.icon ?? '',
    tax_code: c?.tax_code ?? '',
    admission: c?.admission ? (typeof c.admission === 'string' ? c.admission : JSON.stringify(c.admission, null, 2)) : '',
    status: c?.status ?? 'ACTIVE',
  });
  catVisible.value = true;
}

async function submitCat() {
  if (!catForm.name.trim() || (!catId.value && !catForm.code.trim())) {
    ElMessage.warning('请填写编码和名称');
    return;
  }
  let admission: unknown;
  if (catForm.admission.trim()) {
    try {
      admission = JSON.parse(catForm.admission);
    } catch {
      ElMessage.warning('准入规则不是合法的 JSON');
      return;
    }
  }
  catSaving.value = true;
  try {
    const body: Record<string, any> = {
      parent_id: catForm.parent_id,
      name: catForm.name,
      sort: catForm.sort,
      icon: catForm.icon || null,
      tax_code: catForm.tax_code || null,
      status: catForm.status,
    };
    if (admission !== undefined) body.admission = admission;
    if (!catId.value) {
      body.kind = kind.value;
      body.code = catForm.code;
    }
    await saveCategory(body, catId.value);
    ElMessage.success('已保存');
    catVisible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    catSaving.value = false;
  }
}

async function toggleCat(c: Api.MarketAdmin.Category) {
  try {
    await saveCategory({ status: c.status === 'DISABLED' ? 'ACTIVE' : 'DISABLED' }, c.id);
    load();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}

const parentOptions = computed(() => cats.value.filter((c) => c.kind === kind.value && c.id !== catId.value));

// ---------------- 标签 ----------------
const TAG_KINDS: Record<string, string> = { INDUSTRY: '行业', SCENE: '场景', PROMISE: '支持承诺' };
const tagForm = reactive({ kind: 'INDUSTRY', name: '', sort: 0 });

async function addTag() {
  if (!tagForm.name.trim()) return;
  try {
    await saveTag({ ...tagForm });
    tagForm.name = '';
    ElMessage.success('已添加');
    load();
  } catch (e) {
    handleSellerError(e, '添加失败');
  }
}

// ---------------- 税目 ----------------
const taxVisible = ref(false);
const taxForm = reactive({ code: '', name: '', tax_rate_bp: 600, goods_code: '' });

function openTax(t?: Api.MarketAdmin.TaxCode) {
  Object.assign(taxForm, { code: t?.code ?? '', name: t?.name ?? '', tax_rate_bp: t?.tax_rate_bp ?? 600, goods_code: t?.goods_code ?? '' });
  taxVisible.value = true;
}

async function submitTax() {
  if (!taxForm.code.trim() || !taxForm.name.trim()) {
    ElMessage.warning('请填写税目编码和名称');
    return;
  }
  try {
    await saveTaxCode({ ...taxForm, goods_code: taxForm.goods_code || null });
    ElMessage.success('已保存');
    taxVisible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '保存失败');
  }
}

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>类目、标签、税目</h2>
        <p>后台类目决定税目与定价规则作用域；前台类目只影响买家浏览。类目只停用不删除。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane label="类目" name="categories">
          <div class="ms-toolbar">
            <ElRadioGroup v-model="kind" size="small">
              <ElRadioButton value="BACK">后台类目</ElRadioButton>
              <ElRadioButton value="FRONT">前台类目</ElRadioButton>
            </ElRadioGroup>
            <span class="ms-toolbar__grow" />
            <ElButton :icon="Plus" type="primary" size="small" @click="openCat()">新增一级类目</ElButton>
          </div>
          <ElTable v-loading="loading" :data="tree" row-key="id" size="small" default-expand-all>
            <ElTableColumn label="名称" min-width="200">
              <template #default="{ row }">
                <b>{{ row.name }}</b>
                <span class="ms-sub ms-mono">{{ row.code }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn prop="sort" label="排序" width="70" />
            <ElTableColumn v-if="kind === 'BACK'" label="税目" min-width="160">
              <template #default="{ row }">{{ taxName(row.tax_code) || '默认（按商品类型）' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="80">
              <template #default="{ row }">
                <ElTag :type="row.status === 'DISABLED' ? 'info' : 'success'" size="small">{{ row.status === 'DISABLED' ? '停用' : '启用' }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="" width="200" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openCat(undefined, row.id)">加子类</ElButton>
                <ElButton link type="primary" @click="openCat(row)">编辑</ElButton>
                <ElButton link :type="row.status === 'DISABLED' ? 'success' : 'warning'" @click="toggleCat(row)">
                  {{ row.status === 'DISABLED' ? '启用' : '停用' }}
                </ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="标签" name="tags">
          <div class="ms-toolbar">
            <ElSelect v-model="tagForm.kind" size="small">
              <ElOption v-for="(v, k) in TAG_KINDS" :key="k" :value="k" :label="v" />
            </ElSelect>
            <ElInput v-model="tagForm.name" size="small" placeholder="标签名" maxlength="64" @keyup.enter="addTag" />
            <ElInputNumber v-model="tagForm.sort" size="small" :min="0" controls-position="right" />
            <ElButton size="small" type="primary" @click="addTag">添加</ElButton>
          </div>
          <div class="mc-tags">
            <div v-for="(label, k) in TAG_KINDS" :key="k" class="mc-tags__group">
              <div class="ms-section-title">{{ label }}</div>
              <ElTag v-for="t in tags.filter((x) => x.kind === k)" :key="t.id" effect="plain" class="mc-tags__tag">{{ t.name }}</ElTag>
              <span v-if="!tags.some((x) => x.kind === k)" class="ms-sub">暂无</span>
            </div>
          </div>
        </ElTabPane>

        <ElTabPane label="税目" name="tax">
          <div class="ms-toolbar">
            <span class="ms-sub">商品向买家开票用的品目；服务类与软件类税目不同（06 发票与合同）。</span>
            <span class="ms-toolbar__grow" />
            <ElButton :icon="Plus" type="primary" size="small" @click="openTax()">新增税目</ElButton>
          </div>
          <ElTable :data="taxCodes" size="small">
            <ElTableColumn prop="code" label="编码" width="140" />
            <ElTableColumn prop="name" label="名称" min-width="160" />
            <ElTableColumn label="税率" width="90">
              <template #default="{ row }">{{ (row.tax_rate_bp / 100).toFixed(2) }}%</template>
            </ElTableColumn>
            <ElTableColumn prop="goods_code" label="税收分类编码" min-width="160" />
            <ElTableColumn label="" width="80">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openTax(row)">编辑</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </div>

    <ElDialog v-model="catVisible" :title="catId ? '编辑类目' : '新增类目'" width="560px">
      <ElForm label-width="96px">
        <ElFormItem label="上级类目">
          <ElSelect v-model="catForm.parent_id" clearable placeholder="无（一级）">
            <ElOption v-for="c in parentOptions" :key="c.id" :value="c.id" :label="c.name" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="编码" required>
          <ElInput v-model="catForm.code" :disabled="!!catId" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="catForm.name" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="排序">
          <ElInputNumber v-model="catForm.sort" :min="0" />
        </ElFormItem>
        <ElFormItem label="图标">
          <ElInput v-model="catForm.icon" placeholder="图标地址或图标名" />
        </ElFormItem>
        <ElFormItem v-if="kind === 'BACK'" label="税目">
          <ElSelect v-model="catForm.tax_code" clearable placeholder="默认按商品类型">
            <ElOption v-for="t in taxCodes" :key="t.code" :value="t.code" :label="`${t.name}（${t.code}）`" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="kind === 'BACK'" label="准入规则">
          <ElInput
            v-model="catForm.admission"
            type="textarea"
            :rows="4"
            placeholder='JSON，如 {"product_types":["APP_SYSTEM"],"deposit_min_cents":500000}'
          />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="catVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="catSaving" @click="submitCat">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="taxVisible" title="税目" width="460px">
      <ElForm label-width="110px">
        <ElFormItem label="编码" required>
          <ElInput v-model="taxForm.code" maxlength="32" />
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="taxForm.name" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="税率（万分比）">
          <ElInputNumber v-model="taxForm.tax_rate_bp" :min="0" :max="10000" />
          <span class="ms-sub">　= {{ (taxForm.tax_rate_bp / 100).toFixed(2) }}%</span>
        </ElFormItem>
        <ElFormItem label="税收分类编码">
          <ElInput v-model="taxForm.goods_code" maxlength="32" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="taxVisible = false">取消</ElButton>
        <ElButton type="primary" @click="submitTax">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mc-tags__tag {
  margin: 0 6px 6px 0;
}

.ms-mono {
  margin-left: 6px;
}
</style>
