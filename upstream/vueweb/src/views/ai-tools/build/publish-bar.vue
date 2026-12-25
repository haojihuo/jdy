<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import type { ExtSession } from '@/service/api/ext-build';
import { pointsLine, publishWhy } from './view-model';

/** 发布条：不能发布时按钮是灰的，并把原因写在旁边（后台同样会拦） */
defineOptions({ name: 'ExtPublishBar' });

const props = defineProps<{
  session: ExtSession | null;
  publishing: boolean;
  /** 别的一步正在做，先不能点 */
  busy: boolean;
  /** 发布没成的原因 */
  error: string;
  /** 已经挂到的表单名；空 = 还没挂 */
  attachedTo: string;
  studio: boolean;
  /** 刚点了「有不对的」：不等后台回话，先不让发布 */
  doubt: boolean;
}>();
defineEmits<{ (e: 'publish', attach: boolean): void; (e: 'attach'): void; (e: 'back'): void }>();

const published = computed(() => props.session?.status === 'published');
const can = computed(() => props.session?.can.publish === true && !publishWhy(props.session, props.doubt));
const why = computed(() => props.error || publishWhy(props.session, props.doubt));
const points = computed(() => pointsLine(props.session?.points ?? null));
const formName = computed(() => (props.studio ? '' : (props.session?.target?.form_name ?? '')));
const title = computed(() => {
  if (published.value && props.attachedTo) return '发布好了，也挂上了';
  if (published.value) return props.studio ? '已经发布' : '已经发布，还没挂到表单上';
  return can.value ? '可以发布了' : '还不能发布';
});
const doneText = computed(() => {
  if (props.studio) return '';
  return props.attachedTo ? `填「${props.attachedTo}」的时候就能用了。` : '挂到表单上，填表的人才看得到。';
});
</script>

<template>
  <section class="bp-card pb" :class="{ 'is-ready': can || published }" aria-label="发布">
    <div class="pb-text">
      <h2 class="pb-title">{{ title }}</h2>
      <p v-if="published && doneText" class="pb-sub">{{ doneText }}</p>
      <p v-else-if="!published && why" id="ext-publish-why" class="pb-sub is-why" :role="error ? 'alert' : undefined">{{ why }}</p>
      <p v-if="points" class="pb-sub">{{ points }}</p>
    </div>
    <div class="pb-btns">
      <template v-if="published">
        <ElButton @click="$emit('back')">{{ studio ? '关闭' : '回到列表' }}</ElButton>
        <ElButton v-if="!studio && !attachedTo" type="primary" @click="$emit('attach')">{{ formName ? `挂到${formName}` : '挂到表单上' }}</ElButton>
      </template>
      <template v-else>
        <ElButton :type="formName ? undefined : 'primary'" :disabled="!can || busy" :loading="publishing && !formName" aria-describedby="ext-publish-why" @click="$emit('publish', false)">
          {{ studio ? '发布，并加上' : formName ? '只发布' : '发布' }}
        </ElButton>
        <ElButton v-if="formName" type="primary" :disabled="!can || busy" :loading="publishing" aria-describedby="ext-publish-why" @click="$emit('publish', true)">发布，并挂到{{ formName }}</ElButton>
      </template>
    </div>
  </section>
</template>

<style scoped lang="scss">
.pb {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
  align-items: center;
  justify-content: space-between;

  &.is-ready {
    border-color: var(--at-blue-line);
  }
}

.pb-text {
  flex: 1 1 240px;
  min-width: 0;
}

.pb-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--at-ink);
}

.pb-sub {
  margin: 2px 0 0;
  font-size: 13px;
  color: var(--at-muted);

  &.is-why {
    color: var(--at-amber);
  }
}

.pb-btns {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  .el-button {
    max-width: 100%;
    margin-left: 0;
  }
}
</style>
