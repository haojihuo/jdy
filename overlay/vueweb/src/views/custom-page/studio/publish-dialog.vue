<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElIcon, ElMessage } from 'element-plus';
import { CircleCheckFilled } from '@element-plus/icons-vue';
import { type CustomPageDataScope, CustomPageError, type CustomPageVersionDto, fetchCustomPageVersion } from '@/service/api/custom-page';
import SourceWordsCard from './source-words.vue';
import { type SourceWords, describeManifest, scopeOfManifest } from './manifest-words';
import { studioKey } from './use-studio';

/**
 * 发布前的授权清单。一条一条的记录，每个人只看得到自己在表单里有权限看的；
 * 选了「按全部数据」的，总条数和汇总过的数据流对所有能打开页面的人公开——发布这一下就是管理员替大家点头。
 * 清单照这一版的数据清单逐项说成人话；按全部数据公开、里面又有成员信息的标红。勾了确认才能发布。
 * 发布完接着问一句「谁能打开」，那个在栏目的发布范围里设。
 */
defineOptions({ name: 'CustomPagePublishDialog' });

const props = defineProps<{
  /** 要发布的版本；null = 没在发布 */
  versionId: number | null;
}>();
const visible = defineModel<boolean>('visible', { required: true });
const emit = defineEmits<{
  /** 去设「谁能打开」 */
  scope: [];
}>();

const studio = inject(studioKey)!;
const step = ref<'review' | 'done'>('review');
const loading = ref(false);
const loadError = ref('');
const agreed = ref(false);
const publishing = ref(false);
const items = ref<SourceWords[]>([]);
const target = ref<CustomPageVersionDto | null>(null);
let seq = 0;

/** 标红的排前面 */
const ordered = computed(() => [...items.value].sort((a, b) => Number(b.risky) - Number(a.risky)));
const scope = ref<CustomPageDataScope>('viewer');
const riskyCount = computed(() => items.value.filter((item) => item.risky).length);
const live = computed(() => studio.publishedVersion.value);
const title = computed(() => {
  if (step.value === 'done') return '已经发布';
  return target.value ? `发布第 ${target.value.version_no} 版` : '发布';
});

async function load(versionId: number) {
  seq += 1;
  const mine = seq;
  step.value = 'review';
  agreed.value = false;
  loadError.value = '';
  items.value = [];
  target.value = studio.versions.value.find((item) => item.id === versionId) ?? null;
  const pageId = studio.page.value?.id;
  if (!pageId) return;
  const head = studio.head.value;
  if (head && head.id === versionId) {
    target.value = head;
    scope.value = scopeOfManifest(head.manifest);
    items.value = describeManifest(head.manifest, head.sources, studio.catalog.value);
    return;
  }
  loading.value = true;
  try {
    const detail = await fetchCustomPageVersion(pageId, versionId);
    if (mine !== seq) return;
    target.value = detail;
    scope.value = scopeOfManifest(detail.manifest);
    await studio.loadCatalog(detail.manifest).catch(() => undefined);
    if (mine !== seq) return;
    items.value = describeManifest(detail.manifest, detail.sources, studio.catalog.value);
  } catch (error) {
    if (mine !== seq) return;
    loadError.value = error instanceof CustomPageError ? error.message : '这一版的数据清单没有取到，请稍后再试';
  } finally {
    if (mine === seq) loading.value = false;
  }
}

async function publish() {
  if (!props.versionId || !agreed.value || publishing.value) return;
  publishing.value = true;
  try {
    await studio.publish(props.versionId);
    step.value = 'done';
  } catch (error) {
    ElMessage.error(error instanceof CustomPageError ? error.message : '没有发布成，请稍后再试');
  } finally {
    publishing.value = false;
  }
}

function openScope() {
  visible.value = false;
  emit('scope');
}

watch(
  () => [visible.value, props.versionId] as const,
  ([show, versionId]) => {
    if (show && versionId) load(versionId).catch(() => undefined);
  },
  { immediate: true },
);

// 字段叫什么是后取的：取到以后重新说一遍
watch(
  () => studio.catalog.value,
  () => {
    const head = studio.head.value;
    if (visible.value && step.value === 'review' && head && head.id === props.versionId) {
      items.value = describeManifest(head.manifest, head.sources, studio.catalog.value);
    }
  },
);
</script>

<template>
  <ElDialog
    v-model="visible"
    class="ai-tools pgs-dialog pgs-publish"
    :title="title"
    width="720px"
    align-center
    append-to-body
    :close-on-click-modal="!publishing"
    :close-on-press-escape="!publishing"
  >
    <template v-if="step === 'review'">
      <div v-loading="loading" class="pgs-publish__body">
        <p class="pgs-publish__lead">
          发布以后，能打开这个页面的人可以看到下面这些数据。一条一条的记录，<strong>每个人只看得到自己在表单里有权限看的</strong>。
        </p>
        <p v-if="!loading && !loadError" class="pgs-publish__lead">
          <template v-if="scope === 'all'">
            总条数和汇总过的数据流<strong>按全部数据算</strong>，所有能打开页面的人都看得到这些数。要改的话，回「清单」页选「按查看人」。
          </template>
          <template v-else>总条数也按每个人自己的权限算，不同的人看到的数可能不一样。</template>
        </p>
        <p v-if="live && target && live.id !== target.id" class="pgs-publish__swap">
          线上现在是第 {{ live.version_no }} 版，发布后换成第 {{ target.version_no }} 版；已经打开页面的人刷新以后看到新的。
        </p>

        <div v-if="loadError" class="pgs-publish__error" role="alert">{{ loadError }}</div>

        <template v-else-if="!loading">
          <div v-if="riskyCount" class="pgs-publish__warn" role="alert">
            有 {{ riskyCount }} 项标红：按全部数据公开的数据流里带着成员信息（谁上报的、谁负责的）。确认这些可以公开给所有能打开页面的人再发布；不合适的话，回「清单」页去掉成员字段，或者改成「按查看人」。
          </div>
          <div v-if="ordered.length" class="pgs-publish__list">
            <SourceWordsCard v-for="item in ordered" :key="item.key" :item="item" compact />
          </div>
          <div v-else class="pgs-publish__none">这一版不读任何数据，页面上只有写在代码里的内容。</div>
        </template>
      </div>

      <div class="pgs-publish__confirm">
        <ElCheckbox v-model="agreed" :disabled="loading || !!loadError || publishing">
          我看过了，同意能打开这个页面的人按上面说的范围看到这些数据<template v-if="riskyCount">（包括标红的成员信息）</template>
        </ElCheckbox>
      </div>
    </template>

    <div v-else class="pgs-publish__done">
      <ElIcon class="pgs-publish__done-icon"><CircleCheckFilled /></ElIcon>
      <h3 class="pgs-publish__done-title">第 {{ target?.version_no }} 版已经发布</h3>
      <p class="pgs-publish__done-text">
        接下来定一下<strong>谁能打开这个页面</strong>：由这个栏目的发布范围决定。还没设过的话，除了管理员，别人在系统里看不到它。
      </p>
    </div>

    <template #footer>
      <template v-if="step === 'review'">
        <ElButton :disabled="publishing" @click="visible = false">取消</ElButton>
        <ElButton type="primary" :loading="publishing" :disabled="!agreed || loading || !!loadError" @click="publish">
          发布
        </ElButton>
      </template>
      <template v-else>
        <ElButton @click="visible = false">先这样</ElButton>
        <ElButton type="primary" @click="openScope">设置谁能打开</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style lang="scss">
.pgs-publish {
  .el-dialog__body {
    padding-bottom: 8px;
  }
}

.pgs-publish__body {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 160px;
  max-height: min(56vh, 520px);
  padding-right: 4px;
  overflow: auto;
}

.pgs-publish__lead {
  max-width: 640px;
  margin: 0;
  font-size: 14px;
  line-height: 1.7;
  color: #364152;

  strong {
    font-weight: 600;
    color: #1a2233;
  }
}

.pgs-publish__swap {
  margin: 0;
  font-size: 13px;
  color: #566072;
}

.pgs-publish__warn,
.pgs-publish__error {
  padding: 10px 12px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--el-color-danger-dark-2);
  background: var(--el-color-danger-light-9);
  border-radius: 8px;
}

.pgs-publish__list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pgs-publish__none {
  padding: 16px;
  font-size: 13px;
  color: #566072;
  background: #f4f6fa;
  border-radius: 8px;
}

.pgs-publish__confirm {
  margin-top: 12px;
  padding-top: 12px;
  border-top: 1px solid #edf0f4;

  .el-checkbox {
    height: auto;
    white-space: normal;
  }

  .el-checkbox__label {
    line-height: 1.6;
    color: #1a2233;
  }
}

.pgs-publish__done {
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: center;
  padding: 16px 24px 8px;
  text-align: center;
}

.pgs-publish__done-icon {
  font-size: 40px;
  color: #22a559;
}

.pgs-publish__done-title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: #1a2233;
}

.pgs-publish__done-text {
  max-width: 440px;
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: #566072;

  strong {
    font-weight: 600;
    color: #1a2233;
  }
}
</style>
