<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { ElButton, ElForm, ElFormItem, ElImage, ElInput, ElInputNumber, ElMessage, ElOption, ElSelect, ElSwitch, ElUpload } from 'element-plus';
import type { UploadRawFile } from 'element-plus';
import { ArrowLeft, ArrowRight, Delete, Plus } from '@element-plus/icons-vue';
import { handleSellerError } from '@/components/market-seller';
import { fetchCategories, updateAdminProduct } from '@/service/api/market-admin';
import { fetchOssFileAccessUrl, uploadOssFile } from '@/service/api/oss';

/** 自营商品的资料：标题、说明、类目、图标、截图。图片走平台统一上传（大文件自动分片），限制和合作伙伴的商品编辑页一致 */
defineOptions({ name: 'MarketProductInfoForm' });

const props = defineProps<{ product: Api.MarketPartner.Product }>();
const emit = defineEmits<{ saved: [] }>();

interface Shot {
  type: 'image';
  url: string;
  file_id?: number;
}
const MAX_SHOTS = 10;

const form = reactive({
  title: '',
  subtitle: '',
  description: '',
  back_category_id: null as number | null,
  category_ids: [] as number[],
  icon: '',
  shots: [] as Shot[],
  after_sale_days: 7 as number | undefined,
  allow_curated: false,
});
let snapshot = '';
const dirty = computed(() => JSON.stringify(form) !== snapshot);

/** 后端认的格式是一维列表 [{type:'image', url}]；不是图片的（视频等）原样留着 */
const rawMedia = () => (Array.isArray(props.product.media) ? (props.product.media as any[]) : []);
const isShot = (m: any) => typeof m === 'string' || (m && typeof m === 'object' && (m.type ?? 'image') === 'image');

function fill() {
  const p = props.product;
  Object.assign(form, {
    title: p.title ?? '',
    subtitle: p.subtitle ?? '',
    description: p.description ?? '',
    back_category_id: p.back_category_id ?? null,
    category_ids: Array.isArray(p.category_ids) ? p.category_ids.map(Number) : [],
    icon: p.icon ?? '',
    shots: rawMedia()
      .filter(isShot)
      .map((m) => (typeof m === 'string' ? { type: 'image', url: m } : { ...m, type: 'image' })),
    after_sale_days: p.after_sale_days ?? 7,
    allow_curated: Boolean(p.allow_curated),
  });
  snapshot = JSON.stringify(form);
}
// 换了商品一定重填；同一个商品刷新时，没保存的修改不冲掉
watch(
  () => props.product,
  (now, old) => {
    if (now.id !== old?.id || !dirty.value) fill();
  },
  { immediate: true },
);

// ---------------- 类目 ----------------
const categories = ref<Api.MarketAdmin.Category[]>([]);
const TYPE_HINT: Record<string, string> = { APP_SYSTEM: 'back.system', TEMPLATE: 'back.template', AI_TOOL: 'back.ai_tool' };
const active = computed(() => categories.value.filter((c) => c.status !== 'DISABLED'));
const backCategories = computed(() => active.value.filter((c) => c.kind === 'BACK'));
const frontCategories = computed(() => {
  const all = active.value.filter((c) => c.kind === 'FRONT');
  const nameOf = new Map(all.map((c) => [c.id, c.name]));
  return all.map((c) => ({ id: c.id, label: c.parent_id && nameOf.has(c.parent_id) ? `${nameOf.get(c.parent_id)} / ${c.name}` : c.name }));
});
const suggested = computed(() => backCategories.value.find((c) => c.code === TYPE_HINT[props.product.product_type]));

async function loadCategories() {
  try {
    categories.value = await fetchCategories();
  } catch (e) {
    handleSellerError(e, '类目没有读到');
  }
}
onMounted(loadCategories);

// ---------------- 图片 ----------------
const uploading = ref<'' | 'icon' | 'shot'>('');

async function upload(file: UploadRawFile, kind: 'icon' | 'shot') {
  const max = kind === 'icon' ? 2 : 5;
  if (!/^image\/(png|jpe?g|webp)$/.test(file.type)) return ElMessage.warning('图片只支持 PNG / JPG / WebP');
  if (file.size > max * 1024 * 1024) return ElMessage.warning(`${kind === 'icon' ? '图标' : '单张截图'}不超过 ${max}MB`);
  if (kind === 'shot' && form.shots.length >= MAX_SHOTS) return ElMessage.warning(`最多 ${MAX_SHOTS} 张截图`);
  uploading.value = kind;
  const id = props.product.id;
  try {
    const rec = await uploadOssFile(file, 'market-product', { visibility: 'public' });
    const url = await fetchOssFileAccessUrl(rec.id);
    if (props.product.id !== id) return undefined; // 上传途中换了商品
    if (kind === 'shot') {
      if (form.shots.length < MAX_SHOTS) form.shots.push({ type: 'image', url, file_id: rec.id });
    } else if (url.length > 255) ElMessage.error('图标地址太长，存不下，请联系技术处理');
    else form.icon = url;
  } catch (e) {
    handleSellerError(e, '上传失败');
  } finally {
    uploading.value = '';
  }
  return undefined;
}
/** 自己上传，拦住 ElUpload 的默认请求；一次选多张时排队传 */
let queue: Promise<unknown> = Promise.resolve();
function before(file: UploadRawFile, kind: 'icon' | 'shot') {
  queue = queue.then(() => upload(file, kind));
  return false;
}

function move(i: number, by: number) {
  const [x] = form.shots.splice(i, 1);
  form.shots.splice(i + by, 0, x);
}

// ---------------- 保存 ----------------
const saving = ref(false);
async function save() {
  if (!form.title.trim()) {
    ElMessage.warning('标题不能为空');
    return;
  }
  saving.value = true;
  try {
    const { shots, icon, ...rest } = form;
    await updateAdminProduct(props.product.id, {
      ...rest,
      title: form.title.trim(),
      icon: icon || null,
      media: [...shots, ...rawMedia().filter((m) => !isShot(m))],
    });
    snapshot = JSON.stringify(form);
    ElMessage.success('已保存');
    emit('saved');
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

// ---------------- 从「还缺什么」跳过来 ----------------
const root = ref<HTMLElement | null>(null);
function focus(field: string) {
  const el = root.value?.querySelector<HTMLElement>(`[data-field="${field}"]`) ?? root.value;
  el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  el?.querySelector<HTMLElement>('input:not([type=file]), textarea')?.focus({ preventScroll: true });
}
defineExpose({ focus });
</script>

<template>
  <div ref="root" class="pf">
    <ElForm label-width="96px">
      <ElFormItem label="标题" required data-field="title">
        <ElInput v-model="form.title" maxlength="128" />
      </ElFormItem>
      <ElFormItem label="副标题" data-field="subtitle">
        <ElInput v-model="form.subtitle" maxlength="255" />
      </ElFormItem>
      <ElFormItem label="类目" required data-field="back_category_id">
        <ElSelect v-model="form.back_category_id" filterable placeholder="选择类目">
          <ElOption v-for="c in backCategories" :key="c.id" :value="c.id" :label="c.name" />
        </ElSelect>
        <div v-if="suggested && form.back_category_id !== suggested.id" class="ms-sub">
          这种商品一般选「{{ suggested.name }}」 <ElButton link type="primary" @click="form.back_category_id = suggested.id">就选它</ElButton>
        </div>
      </ElFormItem>
      <ElFormItem label="市场分类">
        <ElSelect v-model="form.category_ids" multiple filterable placeholder="客户在应用市场按这个找，可多选">
          <ElOption v-for="c in frontCategories" :key="c.id" :value="c.id" :label="c.label" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="图标">
        <div class="pf__shots">
          <div v-if="form.icon" class="pf__icon"><ElImage :src="form.icon" fit="cover" :preview-src-list="[form.icon]" preview-teleported /></div>
          <ElUpload :show-file-list="false" accept="image/png,image/jpeg,image/webp" :disabled="!!uploading" :before-upload="(f) => before(f, 'icon')">
            <ElButton size="small" :loading="uploading === 'icon'">{{ form.icon ? '换图标' : '上传图标' }}</ElButton>
          </ElUpload>
          <ElButton v-if="form.icon" size="small" link type="danger" @click="form.icon = ''">去掉</ElButton>
        </div>
        <div class="ms-sub">PNG / JPG / WebP，2MB 以内，建议正方形。</div>
      </ElFormItem>
      <ElFormItem label="截图" required data-field="media">
        <div class="pf__shots">
          <div v-for="(s, i) in form.shots" :key="`${i}-${s.url.slice(-40)}`" class="pf__shot">
            <ElImage :src="s.url" fit="cover" :preview-src-list="form.shots.map((x) => x.url)" :initial-index="i" preview-teleported />
            <div class="pf__ops">
              <ElButton size="small" circle :icon="ArrowLeft" title="往前移" :disabled="i === 0" @click="move(i, -1)" />
              <ElButton size="small" circle :icon="ArrowRight" title="往后移" :disabled="i === form.shots.length - 1" @click="move(i, 1)" />
              <ElButton size="small" circle :icon="Delete" title="删除" @click="form.shots.splice(i, 1)" />
            </div>
          </div>
          <ElUpload v-if="form.shots.length < MAX_SHOTS" multiple :show-file-list="false" accept="image/png,image/jpeg,image/webp" :before-upload="(f) => before(f, 'shot')">
            <div v-loading="uploading === 'shot'" class="pf__shot pf__shot--add"><Plus /></div>
          </ElUpload>
        </div>
        <div class="ms-sub">已有 {{ form.shots.length }} 张，要 3~10 张；PNG / JPG / WebP，每张 5MB 以内，宽度最好在 1280 以上。第一张当封面。</div>
      </ElFormItem>
      <ElFormItem label="详细说明" required data-field="description">
        <ElInput v-model="form.description" type="textarea" :rows="6" placeholder="功能介绍、适合谁用、怎么用。不能放外链和脚本" />
      </ElFormItem>
      <ElFormItem label="售后期（天）">
        <ElInputNumber v-model="form.after_sale_days" :min="0" :max="90" />
      </ElFormItem>
      <ElFormItem label="允许放进平台组合">
        <ElSwitch v-model="form.allow_curated" />
      </ElFormItem>
      <ElFormItem>
        <ElButton type="primary" :loading="saving" :disabled="!!uploading" @click="save">保存资料</ElButton>
        <span v-if="dirty" class="ms-sub pf__dirty">有修改还没保存</span>
      </ElFormItem>
    </ElForm>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.pf {
  margin-top: 16px;

  &__shots {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    width: 100%;
  }

  &__icon {
    width: 56px;
    height: 56px;
    overflow: hidden;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 12px;

    .el-image {
      width: 100%;
      height: 100%;
    }
  }

  &__shot {
    position: relative;
    width: 148px;
    height: 92px;
    overflow: hidden;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;

    .el-image {
      width: 100%;
      height: 100%;
    }

    &--add {
      display: grid;
      place-items: center;
      color: var(--el-text-color-secondary);
      cursor: pointer;
      border-style: dashed;

      svg {
        width: 22px;
      }
    }
  }

  &__ops {
    position: absolute;
    right: 4px;
    bottom: 4px;
    display: flex;

    .el-button + .el-button {
      margin-left: 4px;
    }
  }

  &__dirty {
    margin-left: 10px;
  }
}
</style>
