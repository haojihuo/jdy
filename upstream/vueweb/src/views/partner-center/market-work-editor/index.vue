<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElImage,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElSelect,
  ElSkeleton,
  ElSwitch,
  ElTag,
  ElUpload,
} from 'element-plus';
import type { UploadRawFile } from 'element-plus';
import { ArrowLeft, Delete, Plus } from '@element-plus/icons-vue';
import { useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';
import {
  MoneyInput,
  PRODUCT_STATUS,
  PRODUCT_TYPES,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
} from '@/components/market-seller';
import {
  derivePartnerProduct,
  fetchPartnerMarketOverview,
  fetchMarketFrontCategories,
  fetchPartnerProduct,
  fetchPartnerProductOptions,
  previewPartnerProduct,
  toMkList,
  updatePartnerProduct,
} from '@/service/api/market-partner';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';

/**
 * 合作伙伴中心 · 作品 / 商品资料编辑器（隐藏页 partner-center_market-work-editor，?id=商品 id；M2 §2.3 提审必填项）。
 *
 * 字段：标题、副标题、类目（白名单内）、行业 / 场景标签 ≤ 5、截图 3~10 张、详细说明（禁外链与脚本，机审 G4 再扫）、
 * 支持承诺（结构化标签）、售后天数、知识产权声明（勾选留痕）、上架角色、是否参与平台策展（含底价）、是否接受联合组合邀请、
 * 限时上下架、AI 生成标识。保存只存草稿，价格与规格在「商品管理」，打包提审在「作品与上架」。
 *
 * 原价 / 划线价不让填（K10：系统按近 30 天最低成交价算）。离开时有未保存修改会提示（共用 use-unsaved-guard）。
 */
defineOptions({ name: 'PartnerCenterMarketWorkEditor' });

const route = useRoute();
const router = useRouter();
const productId = computed(() => Number(route.query.id) || 0);

const loading = ref(true);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const product = ref<Api.MarketPartner.Product | null>(null);
const saving = ref(false);
const readonly = ref(false);
const listingRoles = ref<{ id: number; name: string }[]>([]);
const categories = ref<{ id: number; name: string; parent_id?: number | null }[]>([]);
const tags = ref<{ id: number; name: string; kind?: string }[]>([]);

const PROMISES = ['含 1 年免费更新', '工作日 4 小时响应', '含远程实施', '提供使用培训', '支持定制', '提供数据迁移'];
const IP_TEXT = '我承诺本商品由我方原创或已获得完整授权，不含他人受保护的内容；如有侵权由我方承担全部责任。';

const form = reactive({
  title: '',
  subtitle: '',
  back_category_id: null as number | null,
  category_ids: [] as number[],
  tag_ids: [] as number[],
  screenshots: [] as { file_id?: number; url: string }[],
  description: '',
  promises: [] as string[],
  after_sale_days: 7 as number | null,
  ip_declared: false,
  listing_role_id: null as number | null,
  allow_curated: false,
  curated_floor_cents: null as number | null,
  allow_joint: false,
  on_sale_range: null as [string, string] | null,
  ai_generated: false,
});

let snapshot = '';
const dirty = computed(() => Boolean(product.value) && JSON.stringify(form) !== snapshot);
useJdy2UnsavedGuard(() => dirty.value && !readonly.value);

function fill(p: Api.MarketPartner.Product) {
  const media = (p.media ?? {}) as Record<string, any>;
  const meta = (p.meta ?? {}) as Record<string, any>;
  form.title = p.title ?? '';
  form.subtitle = p.subtitle ?? '';
  form.back_category_id = p.back_category_id ?? null;
  form.category_ids = Array.isArray(p.category_ids) ? p.category_ids.map(Number) : [];
  form.tag_ids = Array.isArray(p.tag_ids) ? p.tag_ids.map(Number) : [];
  form.screenshots = Array.isArray(media.screenshots)
    ? media.screenshots.map((s: any) => (typeof s === 'string' ? { url: s } : { file_id: s.file_id, url: String(s.url ?? '') }))
    : [];
  form.description = p.description ?? '';
  form.promises = Array.isArray(meta.promises) ? meta.promises : [];
  form.after_sale_days = p.after_sale_days ?? 7;
  form.ip_declared = Boolean(meta.ip_declared_at || meta.ip_declared);
  form.listing_role_id = p.listing_role_id ?? null;
  form.allow_curated = Boolean(p.allow_curated);
  form.curated_floor_cents = p.curated_floor_cents ?? null;
  form.allow_joint = Boolean(p.allow_joint);
  form.on_sale_range = p.on_sale_from || p.on_sale_to ? [String(p.on_sale_from ?? ''), String(p.on_sale_to ?? '')] : null;
  form.ai_generated = Boolean(p.ai_generated);
  snapshot = JSON.stringify(form);
}

/** 类目与标签：伙伴只能选主营类目白名单内的；接口未就绪时退回企业端公开类目 */
async function loadDicts() {
  try {
    const d = await fetchPartnerProductOptions();
    categories.value = toMkList(d?.categories);
    tags.value = toMkList(d?.tags);
  } catch {
    try {
      categories.value = toMkList(await fetchMarketFrontCategories());
    } catch {
      categories.value = [];
    }
  }
}

async function load() {
  if (!productId.value) {
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    const [p, ov] = await Promise.all([fetchPartnerProduct(productId.value), fetchPartnerMarketOverview().catch(() => null)]);
    product.value = p;
    listingRoles.value = ov?.listing_roles ?? [];
    const roles = ov?.team_roles;
    readonly.value = Array.isArray(roles) && roles.length > 0 && !roles.some((r) => ['SUPER_ADMIN', 'OWNER', 'PARTNER_ADMIN', 'PRODUCT_OPS'].includes(String(r).toUpperCase()));
    fill(p);
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '读取商品资料失败');
  } finally {
    loading.value = false;
  }
}

// ---------------- 截图 ----------------
const uploading = ref(false);
async function beforeUpload(file: UploadRawFile) {
  if (!/^image\/(png|jpe?g|webp)$/.test(file.type)) {
    ElMessage.warning('截图只支持 PNG / JPG / WebP');
    return false;
  }
  if (file.size > 5 * 1024 * 1024) {
    ElMessage.warning('单张截图不超过 5MB');
    return false;
  }
  if (form.screenshots.length >= 10) {
    ElMessage.warning('最多 10 张截图');
    return false;
  }
  uploading.value = true;
  try {
    const rec = await uploadOssFile(file, 'market-product', { visibility: 'public' });
    const url = await fetchOssFileAccessUrl(rec.id);
    form.screenshots.push({ file_id: rec.id, url });
  } catch (e) {
    handleSellerError(e, '上传失败');
  } finally {
    uploading.value = false;
  }
  return false; // 我们自己上传，阻止 ElUpload 默认请求
}

// ---------------- 校验与保存 ----------------
/** 敏感 / 极限词（M2 §2.3）：前端先提醒，机审再拦 */
const EXTREME_WORDS = ['第一', '最好', '最强', '唯一', '顶级', '国家级', '100%'];
const extremeHits = computed(() => EXTREME_WORDS.filter((w) => `${form.title}${form.subtitle}`.includes(w)));
const externalLink = computed(() => /<script|javascript:|https?:\/\//i.test(form.description));

/** 提审必填项缺什么（存草稿不拦，只提示） */
const missing = computed(() => {
  const m: string[] = [];
  if (!form.title.trim()) m.push('标题');
  if (!form.back_category_id && !form.category_ids.length) m.push('类目');
  const needShots = product.value?.product_type !== 'SERVICE' && product.value?.product_type !== 'BUNDLE';
  if (needShots && form.screenshots.length < 3) m.push('截图（至少 3 张）');
  if (!form.description.trim()) m.push('详细说明');
  if (product.value?.product_type !== 'BUNDLE' && !form.ip_declared) m.push('知识产权声明');
  if (listingRoles.value.length > 1 && !form.listing_role_id) m.push('上架角色');
  return m;
});

function body() {
  const meta: Record<string, any> = { ...((product.value?.meta ?? {}) as Record<string, any>), promises: form.promises, ip_declared: form.ip_declared };
  if (form.ip_declared && !meta.ip_declared_at) meta.ip_declared_text = IP_TEXT;
  return {
    title: form.title.trim(),
    subtitle: form.subtitle.trim() || null,
    back_category_id: form.back_category_id,
    category_ids: form.category_ids,
    tag_ids: form.tag_ids,
    media: { ...((product.value?.media ?? {}) as Record<string, any>), screenshots: form.screenshots },
    description: form.description,
    after_sale_days: form.after_sale_days,
    listing_role_id: form.listing_role_id,
    allow_curated: form.allow_curated,
    curated_floor_cents: form.allow_curated ? form.curated_floor_cents : null,
    allow_joint: form.allow_joint,
    on_sale_from: form.on_sale_range?.[0] || null,
    on_sale_to: form.on_sale_range?.[1] || null,
    ai_generated: form.ai_generated,
    meta,
  };
}

async function save() {
  if (!product.value) return;
  if (!form.title.trim()) {
    ElMessage.warning('标题不能为空');
    return;
  }
  if (form.tag_ids.length > 5) {
    ElMessage.warning('标签最多 5 个');
    return;
  }
  saving.value = true;
  try {
    const p = await updatePartnerProduct(product.value.id, body());
    product.value = { ...product.value, ...p };
    fill(product.value);
    ElMessage.success(missing.value.length ? `已保存草稿；提审前还需补：${missing.value.join('、')}` : '已保存');
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

// ---------------- 预览与派生 ----------------
const previewing = ref(false);
async function preview() {
  if (!product.value) return;
  previewing.value = true;
  try {
    const r = await previewPartnerProduct(product.value.id);
    await navigator.clipboard?.writeText(r.url).catch(() => {});
    ElMessage.success('预览链接已复制（7 天有效，仅登录用户可看，不进搜索）');
    window.open(r.url, '_blank', 'noopener');
  } catch (e) {
    handleSellerError(e, '生成预览失败');
  } finally {
    previewing.value = false;
  }
}

const deriveOpen = ref(false);
const deriveForm = reactive({ title: '', note: '' });
const deriving = ref(false);
async function derive() {
  if (!product.value || !deriveForm.title.trim()) return;
  deriving.value = true;
  try {
    const p = await derivePartnerProduct(product.value.id, { title: deriveForm.title.trim(), note: deriveForm.note || undefined });
    deriveOpen.value = false;
    ElMessage.success('已派生新商品草稿');
    router.push(`/partner-center/market-work-editor?id=${p.id}`);
  } catch (e) {
    handleSellerError(e, '派生失败');
  } finally {
    deriving.value = false;
  }
}

function back() {
  router.push('/partner-center/market-works');
}

onMounted(() => {
  loadDicts();
  load();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>
          <ElButton link :icon="ArrowLeft" @click="back" />
          {{ product?.title || '商品资料' }}
          <SellerStatusTag v-if="product" :map="PRODUCT_STATUS" :value="product.status" size="default" />
        </h2>
        <p v-if="product">
          {{ labelOf(PRODUCT_TYPES, product.product_type) }} · <span class="ms-mono">{{ product.code }}</span>
          · 价格与规格在「商品管理」，打包提审在「作品与上架」
        </p>
      </div>
      <div v-if="product" class="pp-head__actions">
        <ElButton :loading="previewing" @click="preview">预览</ElButton>
        <ElButton :disabled="readonly" @click="(deriveForm.title = `${product.title}（派生）`), (deriveOpen = true)">派生新商品</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="readonly || !dirty" @click="save">保存草稿</ElButton>
      </div>
    </header>

    <ElSkeleton v-if="loading" :rows="10" animated class="pp-card" />
    <SellerFeatureOff
      v-else-if="off.off"
      :feature="off.notReady ? '商品编辑' : featureName(off.feature)"
      :not-ready="off.notReady"
      class="pp-card"
      @retry="load"
    />
    <ElAlert v-else-if="!product" type="warning" :closable="false" show-icon title="缺少商品 id，请从「作品与上架」进入" />

    <template v-else>
      <ElAlert v-if="readonly" type="info" :closable="false" show-icon title="你是只读角色，只能查看资料。" />
      <ElAlert
        v-else-if="missing.length"
        type="warning"
        :closable="false"
        show-icon
        :title="`提审前还需补全：${missing.join('、')}`"
        description="草稿可随时保存；提审时会再校验一遍。"
      />

      <ElForm label-width="130px" :disabled="readonly" class="we-form">
        <section class="pp-card">
          <h3 class="pp-card__title">基本信息</h3>
          <ElFormItem label="标题" required>
            <ElInput v-model="form.title" maxlength="40" show-word-limit />
          </ElFormItem>
          <ElFormItem label="副标题">
            <ElInput v-model="form.subtitle" maxlength="80" show-word-limit placeholder="一句话说清楚解决什么问题" />
          </ElFormItem>
          <ElAlert
            v-if="extremeHits.length"
            type="warning"
            :closable="false"
            show-icon
            :title="`含极限词：${extremeHits.join('、')}——机审会驳回，请改掉`"
            class="we-inline"
          />
          <ElFormItem label="类目" required>
            <ElSelect v-model="form.back_category_id" filterable clearable placeholder="只能选你的主营类目" style="width: 320px">
              <ElOption v-for="c in categories" :key="c.id" :value="c.id" :label="c.name" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="行业 / 场景标签">
            <ElSelect v-model="form.tag_ids" multiple :multiple-limit="5" filterable placeholder="最多 5 个" style="width: 420px">
              <ElOption v-for="t in tags" :key="t.id" :value="t.id" :label="t.name" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem v-if="listingRoles.length > 1" label="以哪个角色上架" required>
            <ElSelect v-model="form.listing_role_id" style="width: 320px" placeholder="决定定价规则、佣金档与保证金要求">
              <ElOption v-for="r in listingRoles" :key="r.id" :value="r.id" :label="r.name" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="AI 生成">
            <ElSwitch v-model="form.ai_generated" />
            <span class="ms-sub we-after">系统由 AI 生成时必须打开，详情页会显示「AI 生成」灰标</span>
          </ElFormItem>
        </section>

        <section class="pp-card">
          <h3 class="pp-card__title">截图与说明</h3>
          <ElFormItem label="截图">
            <div class="we-shots">
              <div v-for="(s, i) in form.screenshots" :key="s.url" class="we-shot">
                <ElImage :src="s.url" fit="cover" :preview-src-list="form.screenshots.map((x) => x.url)" :initial-index="i" />
                <ElButton v-if="!readonly" circle size="small" :icon="Delete" class="we-shot__del" @click="form.screenshots.splice(i, 1)" />
              </div>
              <ElUpload v-if="!readonly && form.screenshots.length < 10" :show-file-list="false" accept="image/png,image/jpeg,image/webp" :before-upload="beforeUpload">
                <div class="we-shot we-shot--add" :class="{ 'is-loading': uploading }"><Plus /></div>
              </ElUpload>
            </div>
            <div class="ms-sub">3~10 张，宽度 ≥ 1280px。机审会与审核沙箱试装截图比对，相似度过低会标黄给人审。</div>
          </ElFormItem>
          <ElFormItem label="详细说明" required>
            <ElInput v-model="form.description" type="textarea" :rows="10" maxlength="20000" show-word-limit placeholder="功能介绍、适用场景、使用流程……" />
            <div v-if="externalLink" class="we-warn">说明里不能有外链与脚本（机审 G4 会驳回），请删除 http(s) 链接、&lt;script&gt;、javascript:。</div>
          </ElFormItem>
        </section>

        <section class="pp-card">
          <h3 class="pp-card__title">承诺与售后</h3>
          <ElFormItem label="支持承诺">
            <ElCheckboxGroup v-model="form.promises">
              <ElCheckbox v-for="p in PROMISES" :key="p" :value="p">{{ p }}</ElCheckbox>
            </ElCheckboxGroup>
            <div class="ms-sub">平台会按实际数据自动校验承诺，做不到会被自动摘标并影响评分。</div>
          </ElFormItem>
          <ElFormItem label="售后天数">
            <ElInputNumber v-model="form.after_sale_days" :min="0" :max="90" />
            <span class="ms-sub we-after">决定货款何时可结算（不得少于规则要求，软件默认 7 天）</span>
          </ElFormItem>
          <ElFormItem label="知识产权声明" required>
            <ElCheckbox v-model="form.ip_declared">{{ IP_TEXT }}</ElCheckbox>
          </ElFormItem>
        </section>

        <section class="pp-card">
          <h3 class="pp-card__title">组合与上下架</h3>
          <ElFormItem label="参与平台策展">
            <ElSwitch v-model="form.allow_curated" />
            <span class="ms-sub we-after">允许平台把本商品放进策展组合（按组合分摊，不低于你设的底价）</span>
          </ElFormItem>
          <ElFormItem v-if="form.allow_curated" label="策展底价">
            <MoneyInput v-model="form.curated_floor_cents" />
            <span class="ms-sub we-after">组合分摊到本商品的金额不低于此价</span>
          </ElFormItem>
          <ElFormItem label="接受联合组合邀请">
            <ElSwitch v-model="form.allow_joint" />
            <span class="ms-sub we-after">其他服务商可以邀请本商品加入联合组合（每次都要你方管理员同意）</span>
          </ElFormItem>
          <ElFormItem label="限时上下架">
            <ElDatePicker
              v-model="form.on_sale_range"
              type="datetimerange"
              value-format="YYYY-MM-DD HH:mm:ss"
              start-placeholder="自动上架时间"
              end-placeholder="自动下架时间"
            />
            <div class="ms-sub">到点由系统切换，切换前 24 小时通知；上架时价格已越界则不上架并通知你。</div>
          </ElFormItem>
          <ElFormItem label="划线价">
            <ElTag type="info">系统按近 30 天最低成交价自动计算，不能自填</ElTag>
          </ElFormItem>
        </section>
      </ElForm>
    </template>

    <ElDialog v-model="deriveOpen" title="派生新商品" width="520px">
      <p class="ms-sub">复制本商品为新的草稿（精简版、行业版、加强版）。与源商品结构差异小于 10% 时，建议改为新增规格（SKU），不要另开商品。</p>
      <ElForm label-width="80px">
        <ElFormItem label="新标题" required><ElInput v-model="deriveForm.title" maxlength="40" /></ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="deriveForm.note" type="textarea" :rows="3" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="deriveOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="deriving" :disabled="!deriveForm.title.trim()" @click="derive">派生</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.we-form {
  display: flex;
  flex-direction: column;
  gap: 16px;

  .pp-card__title {
    margin-bottom: 14px;
  }
}

.we-inline {
  margin: 0 0 14px 130px;
  width: auto;
}

.we-after {
  margin-left: 10px;
}

.we-warn {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-color-danger);
}

.we-shots {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.we-shot {
  position: relative;
  width: 160px;
  height: 100px;
  border-radius: 8px;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);

  .el-image {
    width: 100%;
    height: 100%;
  }

  &__del {
    position: absolute;
    top: 4px;
    right: 4px;
  }

  &--add {
    display: grid;
    place-items: center;
    border-style: dashed;
    color: var(--el-text-color-secondary);
    cursor: pointer;

    svg {
      width: 24px;
    }

    &.is-loading {
      opacity: 0.5;
    }
  }
}
</style>
