<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue';
import { ElButton, ElIcon, ElInput, ElRadio, ElRadioGroup } from 'element-plus';
import { ArrowRight } from '@element-plus/icons-vue';
import type { CustomPageDataScope, CustomPageManifest } from '@/service/api/custom-page';
import CodeEditor from './code-editor.vue';
import SourceWordsCard from './source-words.vue';
import { scopeOfManifest } from './manifest-words';
import { saveAndBuild } from './save-action';
import { studioKey } from './use-studio';

/**
 * 「清单」：这个页面能读哪些数据。页面里的代码只能按清单里的名字取数，清单以外的一概读不到，
 * 所以「谁能看到什么」看这一页就够了。上面是说成人话的，下面可以展开看 / 改原始的 JSON（改了要过服务端检查）。
 */
defineOptions({ name: 'CustomPageStudioManifest' });

const studio = inject(studioKey)!;
const rawOpen = ref(false);
const note = ref('');

const words = computed(() => studio.words.value);
const readonly = computed(() => studio.assistantBusy.value || studio.saving.value);
const canSave = computed(
  () => !readonly.value && (studio.dirty.value || !studio.hasVersion.value) && !studio.manifestSyntaxError.value,
);
/** 草稿里现在选的；写法不对、解析不了的时候按最近保存的那一版 */
const scope = computed<CustomPageDataScope>(() => {
  try {
    // 第一版还没存、也没写的，存的时候服务端会记成「按查看人」
    const draft = JSON.parse(studio.manifestDraft.value) as CustomPageManifest;
    return !studio.hasVersion.value && !draft.data_scope ? 'viewer' : scopeOfManifest(draft);
  } catch {
    return scopeOfManifest(studio.head.value?.manifest);
  }
});

function setScope(value: string | number | boolean | undefined) {
  if (readonly.value || studio.manifestSyntaxError.value) return;
  const { data_scope: _old, ...rest } = JSON.parse(studio.manifestDraft.value) as CustomPageManifest;
  const next: CustomPageManifest = { data_scope: value === 'all' ? 'all' : 'viewer', ...rest };
  studio.manifestDraft.value = JSON.stringify(next, null, 2);
}

const riskyCount = computed(() => words.value.filter((item) => item.risky).length);
const problems = computed(() => {
  const out: Array<{ where: string; message: string }> = [];
  if (studio.manifestDirty.value && studio.manifestSyntaxError.value) {
    out.push({ where: '写法', message: studio.manifestSyntaxError.value });
  }
  for (const item of studio.manifestErrors.value) out.push({ where: item.path || '清单', message: item.message });
  return out;
});
const summary = computed(() => {
  if (!studio.hasVersion.value) return '还没有保存过';
  const n = words.value.length;
  if (!n) return '这个页面不读任何数据';
  const forms = words.value.filter((item) => item.kind === 'form').length;
  const flows = words.value.filter((item) => item.kind === 'flow').length;
  const parts = [forms ? `${forms} 张表单` : '', flows ? `${flows} 个数据流` : ''].filter(Boolean);
  return `这个页面读 ${parts.join('、') || `${n} 个数据源`}`;
});

async function save() {
  const done = await saveAndBuild(studio, note.value);
  if (done) note.value = '';
}

// 服务端说清单不对：把原始 JSON 展开，问题就列在它上面
watch(
  () => studio.manifestErrors.value.length,
  (count) => {
    if (count > 0) rawOpen.value = true;
  },
);
</script>

<template>
  <div class="pgs-pane pgs-manifest">
    <div class="pgs-bar">
      <div class="pgs-bar__info">
        <span>{{ summary }}</span>
        <span v-if="riskyCount" class="atx-status is-danger">{{ riskyCount }} 处会公开成员信息</span>
        <span v-if="studio.manifestDirty.value" class="pgs-manifest__dirty">有没保存的修改</span>
      </div>
      <div v-if="studio.hasDraft.value && (studio.manifestDirty.value || rawOpen)" class="pgs-bar__actions">
        <ElInput
          v-model="note"
          class="pgs-manifest__note"
          size="small"
          maxlength="60"
          placeholder="这一版改了什么（选填）"
          :disabled="!canSave"
          @keyup.enter="save"
        />
        <ElButton v-if="studio.dirty.value && studio.hasVersion.value" size="small" :disabled="readonly" @click="studio.discard()">
          放弃修改
        </ElButton>
        <ElButton type="primary" size="small" :loading="studio.saving.value" :disabled="!canSave" @click="save">
          保存并编译
        </ElButton>
      </div>
    </div>

    <div v-if="!studio.hasDraft.value" class="pgs-empty">
      <h3 class="pgs-empty__title">还没有数据清单</h3>
      <p class="pgs-empty__desc">
        清单写明这个页面能读哪些表单、哪些字段、带什么条件。页面里的代码只能按清单取数，清单以外的读不到。页面助手做页面时会先把清单定下来。
      </p>
    </div>

    <div v-else class="pgs-scroll">
      <div class="pgs-manifest__inner">
        <p class="pgs-manifest__lead">
          页面只读得到下面这些。一条一条的记录，每个人只看得到自己在表单里有权限看的；隐藏的字段，没有设计权限的人看不到。
        </p>

        <div class="pgs-manifest__scope">
          <span id="pgs-scope-label" class="pgs-manifest__scope-label">总条数怎么算</span>
          <ElRadioGroup
            :model-value="scope"
            :disabled="readonly || !!studio.manifestSyntaxError.value"
            aria-labelledby="pgs-scope-label"
            @change="setScope"
          >
            <ElRadio value="viewer">按查看人</ElRadio>
            <ElRadio value="all">按全部数据</ElRadio>
          </ElRadioGroup>
          <p class="pgs-manifest__scope-hint">
            {{
              scope === 'all'
                ? '总条数和分组汇总过的数据流，所有能打开页面的人看到的都是全部数据的数；记录本身还是只给有权限的人。'
                : '每个人看到的总条数，只算自己在表单里有权限看的记录。数据流只给有来源表单全部数据权限的人看。'
            }}改了要点「保存并编译」，发布以后才对别人生效。
          </p>
        </div>

        <div v-if="studio.manifestDirty.value && studio.hasVersion.value" class="pgs-manifest__stale">
          下面说的是上次保存的清单。你改的内容保存以后，这里才会跟着变。
        </div>

        <div v-if="words.length" class="pgs-manifest__list">
          <SourceWordsCard v-for="item in words" :key="item.key" :item="item" />
        </div>
        <div v-else class="pgs-manifest__none">
          {{ studio.hasVersion.value ? '这一版的清单是空的：页面不读任何数据，只显示写在代码里的内容。' : '保存以后，这里会把清单说成人话。' }}
        </div>

        <section class="atx-fold pgs-manifest__raw">
          <button type="button" class="atx-fold__head" :aria-expanded="rawOpen" @click="rawOpen = !rawOpen">
            <ElIcon class="atx-fold__arrow" :class="{ 'is-open': rawOpen }"><ArrowRight /></ElIcon>
            <span class="atx-fold__title">原始清单（JSON）</span>
            <span class="atx-fold__summary">
              {{ studio.assistantBusy.value ? '页面助手这一轮还没结束，这会儿只能看' : '可以直接改；保存时服务端会检查，不对的不会存' }}
            </span>
          </button>
          <div v-if="rawOpen" class="pgs-manifest__raw-body">
            <ul v-if="problems.length" class="pgs-errors pgs-manifest__problems" role="alert">
              <li v-for="(item, index) in problems" :key="index" class="pgs-errors__item">
                <span class="pgs-errors__line">{{ item.where }}</span>
                <span>{{ item.message }}</span>
              </li>
            </ul>
            <div class="pgs-manifest__editor">
              <CodeEditor
                v-model="studio.manifestDraft.value"
                language="json"
                label="数据清单 JSON"
                :readonly="readonly"
                @save="save"
              />
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pgs-manifest__inner {
  display: flex;
  flex-direction: column;
  gap: 16px;
  max-width: 920px;
  margin: 0 auto;
}

.pgs-manifest__lead {
  max-width: 680px;
  margin: 0;
  font-size: 14px;
  line-height: 1.7;
  color: var(--at-text);
}

.pgs-manifest__scope {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 16px;
  align-items: center;
  margin: 0 0 16px;
  padding: 10px 16px;
  background: #fff;
  border: 1px solid #e3e7ee;
  border-radius: 8px;
}

.pgs-manifest__scope-label {
  font-weight: 600;
  font-size: 14px;
}

.pgs-manifest__scope-hint {
  flex-basis: 100%;
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.7;
}

.pgs-manifest__dirty {
  font-weight: 500;
  color: var(--at-amber);
}

.pgs-manifest__note {
  width: 220px;
}

.pgs-manifest__stale {
  padding: 8px 12px;
  font-size: 13px;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: var(--at-radius-sm);
}

.pgs-manifest__list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.pgs-manifest__none {
  padding: 20px;
  font-size: 13px;
  color: var(--at-muted);
  background: var(--at-surface);
  border: 1px dashed var(--at-line);
  border-radius: var(--at-radius);
}

.pgs-manifest__raw-body {
  border-top: 1px solid var(--at-line-soft);
}

.pgs-manifest__problems {
  padding: 8px;
  background: var(--el-color-danger-light-9);
  border-bottom: 1px solid var(--el-color-danger-light-7);
}

.pgs-manifest__editor {
  display: flex;
  height: 420px;
  overflow: hidden;
  border-radius: 0 0 var(--at-radius) var(--at-radius);
}
</style>
