<script setup lang="ts">
import { computed, inject, nextTick, ref, watch } from 'vue';
import { ElButton, ElInput, ElMessageBox } from 'element-plus';
import CodeEditor from './code-editor.vue';
import { saveAndBuild } from './save-action';
import { studioKey } from './use-studio';

/**
 * 「代码」：页面的源码（一个 Vue 单文件）。改完「保存并编译」= 存成新的一版 + 服务端编译自检；
 * 没过的话问题列在下面，点一条跳到那一行。
 */
defineOptions({ name: 'CustomPageStudioCode' });

const studio = inject(studioKey)!;
const editorRef = ref<InstanceType<typeof CodeEditor> | null>(null);
const note = ref('');

const head = computed(() => studio.head.value);
/** 最新一版编译时的问题；代码一改，行号就对不上了，只在没改的时候标在行上 */
const errors = computed(() => (head.value?.build_status === 'failed' ? head.value.build_errors : []));
const errorLines = computed(() =>
  studio.codeDirty.value ? [] : errors.value.map((item) => item.line ?? 0).filter((line) => line > 0),
);
const readonly = computed(() => studio.assistantBusy.value || studio.saving.value);
const canSave = computed(() => !readonly.value && (studio.dirty.value || !studio.hasVersion.value));

const stateText = computed(() => {
  if (studio.assistantBusy.value) return '页面助手这一轮还没结束，这会儿只能看（想自己改，先让它停下）';
  if (!head.value) return '还没有保存过';
  if (studio.codeDirty.value) return `在第 ${head.value.version_no} 版上有没保存的修改`;
  if (studio.manifestDirty.value) return `第 ${head.value.version_no} 版 ·「清单」里有没保存的修改`;
  return `第 ${head.value.version_no} 版`;
});

async function save() {
  const done = await saveAndBuild(studio, note.value);
  if (done) note.value = '';
}

async function discard() {
  try {
    await ElMessageBox.confirm('「代码」和「清单」里没保存的修改都会丢掉，回到上次保存的样子。', '放弃修改？', {
      confirmButtonText: '放弃修改',
      cancelButtonText: '接着改',
      type: 'warning',
    });
  } catch {
    return;
  }
  studio.discard();
}

function jumpTo(line: number | null | undefined, column: number | null | undefined) {
  if (line && line > 0) editorRef.value?.goto(line, column && column > 0 ? column : 1);
}

watch(
  () => studio.jump.value,
  async (target) => {
    if (!target) return;
    await nextTick();
    jumpTo(target.line, target.column);
  },
  { immediate: true },
);
</script>

<template>
  <div class="pgs-pane pgs-code-tab">
    <div class="pgs-bar">
      <div class="pgs-bar__info">
        <span :class="{ 'pgs-code-tab__dirty': studio.codeDirty.value && !studio.assistantBusy.value }">{{ stateText }}</span>
        <span v-if="head && head.build_status === 'failed' && !studio.codeDirty.value" class="atx-status is-danger">
          没有编译通过，{{ errors.length }} 处问题
        </span>
        <span v-else-if="head && head.build_status === 'ok' && !studio.dirty.value" class="atx-status is-ok">编译通过</span>
      </div>
      <div v-if="studio.hasDraft.value" class="pgs-bar__actions">
        <ElInput
          v-model="note"
          class="pgs-code-tab__note"
          size="small"
          maxlength="60"
          placeholder="这一版改了什么（选填）"
          :disabled="!canSave"
          @keyup.enter="save"
        />
        <ElButton v-if="studio.dirty.value && studio.hasVersion.value" size="small" :disabled="readonly" @click="discard">
          放弃修改
        </ElButton>
        <ElButton type="primary" size="small" :loading="studio.saving.value" :disabled="!canSave" @click="save">
          保存并编译
        </ElButton>
      </div>
    </div>

    <div v-if="!studio.hasDraft.value" class="pgs-empty">
      <h3 class="pgs-empty__title">还没有代码</h3>
      <p class="pgs-empty__desc">
        页面助手做出第一版以后，代码会出现在这里，你可以接着手改。想自己从头写，就从一份能编译的空白模板开始。
      </p>
      <div class="pgs-empty__actions">
        <ElButton :disabled="studio.assistantBusy.value" @click="studio.useStarter()">从空白模板开始</ElButton>
      </div>
    </div>

    <template v-else>
      <CodeEditor
        ref="editorRef"
        v-model="studio.codeDraft.value"
        language="vue"
        label="页面源码"
        :readonly="readonly"
        :error-lines="errorLines"
        @save="save"
      />
      <div v-if="errors.length" class="pgs-code-tab__problems" role="region" aria-label="编译问题">
        <p class="pgs-code-tab__problems-head">
          第 {{ head?.version_no }} 版编译时的 {{ errors.length }} 处问题
          <span v-if="studio.codeDirty.value" class="atx-hint">（代码改过了，行号可能对不上；保存并编译以后重新检查）</span>
        </p>
        <ul class="pgs-errors">
          <li v-for="(item, index) in errors.slice(0, 50)" :key="index">
            <button type="button" class="pgs-errors__item is-link" @click="jumpTo(item.line, item.column)">
              <span class="pgs-errors__line">{{ item.line ? `第 ${item.line} 行` : '整个文件' }}</span>
              <span>{{ item.message }}</span>
            </button>
          </li>
        </ul>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.pgs-code-tab__dirty {
  font-weight: 500;
  color: var(--at-amber);
}

.pgs-code-tab__note {
  width: 220px;
}

.pgs-code-tab__problems {
  flex: none;
  max-height: 34%;
  padding: 10px 12px 12px;
  overflow: auto;
  background: var(--at-surface);
  border-top: 1px solid var(--at-line);
}

.pgs-code-tab__problems-head {
  margin: 0 0 4px;
  padding: 0 12px;
  font-size: 13px;
  font-weight: 600;
  color: var(--at-ink);

  .atx-hint {
    font-weight: 400;
  }
}
</style>
