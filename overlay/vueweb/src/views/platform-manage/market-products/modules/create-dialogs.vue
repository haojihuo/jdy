<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElOption, ElSelect } from 'element-plus';
import { PRODUCT_TYPES, TEMPLATE_SUBTYPES, handleSellerError, optionsOf } from '@/components/market-seller';
import { createAdminProduct, createProductFromSystem } from '@/service/api/market-admin';
import SystemPicker from './system-picker.vue';

/** 新建自营商品、从系统一键打包（从原来的市场商品页原样搬来） */
defineOptions({ name: 'ProductCreateDialogs' });
const emit = defineEmits<{ changed: []; open: [id: number] }>();

// ---------------- 新建自营 ----------------
const createVisible = ref(false);
const creating = ref(false);
const createForm = reactive({
  product_type: 'APP_SYSTEM',
  title: '',
  subtitle: '',
  template_subtype: '',
  bundle_kind: '',
  install_mode: 'COPY',
  after_sale_days: 7,
});

async function submitCreate() {
  if (creating.value) return;
  if (!createForm.title.trim()) {
    ElMessage.warning('请填写商品标题');
    return;
  }
  creating.value = true;
  try {
    const body: Record<string, any> = { ...createForm };
    if (body.product_type !== 'TEMPLATE') delete body.template_subtype;
    if (body.product_type !== 'BUNDLE') delete body.bundle_kind;
    const r = await createAdminProduct(body);
    ElMessage.success('已建档，接着在详情里补资料和规格，再点「打新版本」');
    createVisible.value = false;
    emit('changed');
    emit('open', r.id);
  } catch (e) {
    handleSellerError(e, '新建失败');
  } finally {
    creating.value = false;
  }
}

// ---------------- 从系统一键打包（MB） ----------------
const packVisible = ref(false);
const packing = ref(false);
const packForm = reactive({ system_id: undefined as number | undefined, product_type: 'APP_SYSTEM', title: '', version: '1.0.0' });

async function submitPack() {
  if (packing.value) return;
  if (!packForm.system_id || !packForm.title.trim()) {
    ElMessage.warning('请选择系统并填写商品标题');
    return;
  }
  packing.value = true;
  try {
    const r = await createProductFromSystem({ ...packForm });
    ElMessage.success(`已提交打包${r.build_id ? `（打包任务 ${r.build_id}）` : ''}，进度在商品详情里看`);
    packVisible.value = false;
    emit('changed');
    emit('open', r.product_id);
  } catch (e) {
    const id = Number((e as { product_id?: number })?.product_id) || 0;
    handleSellerError(e, '打包失败');
    if (id) {
      ElMessage.warning('商品已建好（草稿），但没有开始打包。改好后在它的详情里点「打新版本」，不用再新建');
      packVisible.value = false;
      emit('changed');
      emit('open', id);
    }
  } finally {
    packing.value = false;
  }
}

/** 这个系统已经打过包：去已有的商品，不再新建 */
function openPacked(id: number) {
  packVisible.value = false;
  emit('open', id);
}

defineExpose({
  create: () => {
    createVisible.value = true;
  },
  pack: () => {
    packVisible.value = true;
  },
});
</script>

<template>
  <div>
    <ElDialog v-model="createVisible" title="新建自营商品" width="min(520px, calc(100vw - 24px))">
      <ElForm label-width="96px">
        <ElFormItem label="商品类型" required>
          <ElSelect v-model="createForm.product_type">
            <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="createForm.product_type === 'TEMPLATE'" label="模板子类">
          <ElSelect v-model="createForm.template_subtype">
            <ElOption v-for="o in optionsOf(TEMPLATE_SUBTYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="createForm.product_type === 'BUNDLE'" label="组合类型">
          <ElSelect v-model="createForm.bundle_kind">
            <ElOption value="CURATED" label="平台组合" />
            <ElOption value="SAME_OWNER" label="自营组合" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="标题" required>
          <ElInput v-model="createForm.title" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="副标题">
          <ElInput v-model="createForm.subtitle" maxlength="255" />
        </ElFormItem>
        <ElFormItem label="安装方式">
          <ElSelect v-model="createForm.install_mode">
            <ElOption value="COPY" label="一次性安装（免费、买断、全部模板）" />
            <ElOption value="MANAGED" label="平台持续更新（订阅、试用）" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="售后期（天）">
          <ElInputNumber v-model="createForm.after_sale_days" :min="0" :max="90" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="submitCreate">建档</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="packVisible" title="从平台企业的系统一键打包" width="min(480px, calc(100vw - 24px))">
      <ElAlert type="warning" :closable="false" show-icon title="这会新建一个商品。已有商品要出新版本，请打开它的详情，点「打新版本」。" class="mp-pack-tip" />
      <p class="ms-sub">只能打包平台企业自己的系统。提交后由另一位审核人通过才能上架。</p>
      <ElForm label-width="96px">
        <ElFormItem label="来源系统" required>
          <SystemPicker v-if="packVisible" v-model="packForm.system_id" warn-packed @open-product="openPacked" />
        </ElFormItem>
        <ElFormItem label="商品类型">
          <ElSelect v-model="packForm.product_type">
            <ElOption value="APP_SYSTEM" label="整系统" />
            <ElOption value="TEMPLATE" label="模板" />
            <ElOption value="AI_TOOL" label="AI 小工具" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="商品标题" required>
          <ElInput v-model="packForm.title" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="版本号">
          <ElInput v-model="packForm.version" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="packVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="packing" @click="submitPack">开始打包</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.mp-pack-tip {
  margin-bottom: 8px;
}
</style>
