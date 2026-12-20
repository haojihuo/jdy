<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElDialog, ElMessage } from 'element-plus';
import { type GuideEntryDetail, resolveGuidePending } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { diffPayloads, normalizePayload } from './guide-view';

/** 系统更新带来了新版资料、后台又改过这一条：两边并排看，选一个 */
const props = defineProps<{ detail: GuideEntryDetail }>();
const emit = defineEmits<{ resolved: [detail: GuideEntryDetail] }>();
const open = defineModel<boolean>({ required: true });

const saving = ref<'code' | 'mine' | ''>('');
const diffs = computed(() =>
  props.detail.pending
    ? diffPayloads(normalizePayload(props.detail.entry), normalizePayload(props.detail.pending))
    : [],
);

async function choose(use: 'code' | 'mine') {
  saving.value = use;
  try {
    const d = await resolveGuidePending(props.detail.id, use, props.detail.version);
    ElMessage.success(use === 'code' ? '已换成新版，原来的内容在历史版本里' : '已保留你的版本');
    open.value = false;
    emit('resolved', d);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '没有处理成功'));
  } finally {
    saving.value = '';
  }
}
</script>

<template>
  <ElDialog
    v-model="open"
    :title="`选择版本：${detail.title}`"
    width="min(1000px, 92vw)"
    append-to-body
    :close-on-click-modal="false"
  >
    <p class="conflict__intro">
      系统更新后这条资料有了新版，但它在后台被改过，所以没有自动覆盖。下面只列出不一样的地方。
    </p>
    <div class="conflict__table">
      <div class="conflict__row is-head">
        <span />
        <span>我的版本（正在使用）</span>
        <span>系统新版</span>
      </div>
      <div v-for="d in diffs" :key="d.key" class="conflict__row">
        <span class="conflict__field">{{ d.label }}</span>
        <div v-for="side in [d.mine, d.code]" :key="side === d.mine ? 'mine' : 'code'">
          <p v-for="(l, i) in side" :key="i" :class="{ 'is-only': l.only }">{{ l.text }}</p>
          <p v-if="!side.length" class="conflict__none">（空）</p>
        </div>
      </div>
      <p v-if="!diffs.length" class="conflict__none">两边内容一样，选哪个都可以。</p>
    </div>
    <template #footer>
      <ElButton @click="open = false">先不处理</ElButton>
      <ElButton :loading="saving === 'mine'" :disabled="!!saving" @click="choose('mine')">
        保留我的
      </ElButton>
      <ElButton
        type="primary"
        :loading="saving === 'code'"
        :disabled="!!saving"
        @click="choose('code')"
      >
        用新版
      </ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.conflict__intro {
  margin: 0 0 12px;
  color: var(--el-text-color-regular);
}

.conflict__table {
  max-height: 56vh;
  overflow-y: auto;
}

.conflict__row {
  display: grid;
  grid-template-columns: 92px minmax(0, 1fr) minmax(0, 1fr);
  gap: 16px;
  padding: 10px 0;
  border-top: 1px solid var(--el-border-color-lighter);
  line-height: 1.7;

  p {
    margin: 0 0 4px;
    padding: 0 6px;
    overflow-wrap: anywhere;
  }

  .is-only {
    border-radius: 4px;
    background: var(--el-color-warning-light-9);
  }

  &.is-head {
    position: sticky;
    top: 0;
    border-top: 0;
    background: var(--el-dialog-bg-color, var(--el-bg-color));
    font-weight: 600;
  }
}

.conflict__field,
.conflict__none {
  color: var(--el-text-color-secondary);
}
</style>
