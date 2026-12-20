<script setup lang="ts">
import { inject, ref } from 'vue';
import { ElButton, ElDialog, ElEmpty, ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { type TenantPageTemplate, applyPageTemplate, fetchTenantPageTemplates } from '@/service/api/page-admin';
import { studioKey } from './use-studio';

/**
 * 工作台「从平台模板创建」（平台后台 X5；A4 C10：平台示例页，企业一键复制）。
 * 选一个平台发布的模板 → 存成这个页面的新一版并编译（和手工保存一样计套餐的编译次数）。
 * 模板读的是平台企业的数据源，换到本企业多半对不上：服务端不存、把模板内容回来，这里放进「代码」「清单」编辑区，
 * 跳到「清单」让人把数据源换成自己企业的再保存。
 */
defineOptions({ name: 'CustomPageTemplatePicker' });

const studio = inject(studioKey)!;

const visible = ref(false);
const loading = ref(false);
const applying = ref(0);
const items = ref<TenantPageTemplate[]>([]);

async function open() {
  visible.value = true;
  loading.value = true;
  try {
    items.value = await fetchTenantPageTemplates();
  } catch (e) {
    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
    ElMessage.error(msg || '平台模板没有取到，请稍后再试');
  } finally {
    loading.value = false;
  }
}

function pretty(manifest: unknown): string {
  return `${JSON.stringify(manifest ?? { sources: [] }, null, 2)}\n`;
}

async function choose(t: TenantPageTemplate) {
  const page = studio.page.value;
  if (!page) return;
  if (studio.assistantBusy.value) {
    ElMessage.info('页面助手这一轮还没结束，等它做完或者让它停下');
    return;
  }
  try {
    await ElMessageBox.confirm(
      studio.dirty.value
        ? `用模板「${t.name}」存成新的一版？「代码」「清单」里没保存的修改会被丢掉；以前的版本都还在。`
        : `用模板「${t.name}」存成新的一版？以前的版本都还在，随时可以换回去。`,
      '从平台模板创建',
      { confirmButtonText: '使用模板', cancelButtonText: '取消', type: 'info' },
    );
  } catch {
    return;
  }
  applying.value = t.id;
  try {
    await applyPageTemplate(page.id, t.id);
    studio.discard();
    await studio.refresh({ follow: true });
    visible.value = false;
    ElMessage.success('已用模板存成新的一版');
  } catch (e) {
    const data = (e as { response?: { data?: { code?: string; message?: string; template?: TenantPageTemplate } } })?.response?.data;
    if (data?.code === 'PAGE_TEMPLATE_NEEDS_SOURCES' && data.template?.source) {
      studio.codeDraft.value = data.template.source;
      studio.manifestDraft.value = pretty(data.template.manifest);
      studio.activeTab.value = 'manifest';
      visible.value = false;
      ElMessageBox.alert(data.message || '模板里的数据源在你的企业里用不了，已经放进编辑区，换成自己企业的表单再保存。', '还差一步', {
        confirmButtonText: '知道了',
      }).catch(() => undefined);
    } else {
      ElMessage.error(data?.message || '没有用上模板，请稍后再试');
    }
  } finally {
    applying.value = 0;
  }
}
</script>

<template>
  <ElButton text :disabled="studio.assistantBusy.value" @click="open">从平台模板创建</ElButton>
  <ElDialog v-model="visible" title="从平台模板创建" width="640px" append-to-body>
    <div v-loading="loading" class="min-h-120px">
      <div v-if="items.length" class="grid gap-2">
        <div v-for="t in items" :key="t.id" class="flex items-start justify-between gap-3 rounded border border-[var(--el-border-color-lighter)] p-3">
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <span class="font-600">{{ t.name }}</span>
              <ElTag size="small" type="info">{{ t.category }}</ElTag>
            </div>
            <div v-if="t.description" class="mt-1 text-12px text-[var(--el-text-color-secondary)]">{{ t.description }}</div>
            <div class="mt-1 text-12px text-[var(--el-text-color-secondary)]">
              {{ t.sources.length ? `读 ${t.sources.length} 个数据源（用了以后换成自己企业的）` : '不读数据，直接能用' }}
            </div>
          </div>
          <ElButton type="primary" size="small" :loading="applying === t.id" :disabled="applying > 0 && applying !== t.id" @click="choose(t)">使用</ElButton>
        </div>
      </div>
      <ElEmpty v-else-if="!loading" description="平台还没有发布页面模板" />
    </div>
  </ElDialog>
</template>
