<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon } from 'element-plus';
import { Loading } from '@element-plus/icons-vue';
import type { AiResearchNote } from '@/service/api/ai-context';
import DockEmpty from './dock-empty.vue';
import { hostOf, safeHttpUrl } from './dock-model';

/** AI 联网查到的资料：查了什么、得到什么、出处在哪 */
defineOptions({ name: 'AiStudioDockSources' });

const props = defineProps<{ notes: AiResearchNote[] }>();

/** 没查成的不摆出来：用户没要求它查，失败也不耽误生成 */
const shown = computed(() =>
  props.notes
    .filter((n) => n.status === 'done' || n.status === 'pending')
    .slice()
    .reverse(),
);

function sourceUrl(note: AiResearchNote, index: number) {
  return safeHttpUrl(note.sources?.[index - 1]?.url);
}
</script>

<template>
  <DockEmpty
    v-if="!shown.length"
    title="还没有查过资料"
    hint="需要行业规范、标准或通行做法时，AI 会自己上网查，查到的内容和出处会列在这里。"
  />

  <div v-else class="flex flex-col gap-3">
    <article v-for="n in shown" :key="n.id" class="dock-card rd-8px p-3">
      <div class="flex items-center gap-1.5 text-14px font-600">
        <ElIcon v-if="n.status === 'pending'" class="is-loading shrink-0" :size="14"><Loading /></ElIcon>
        <span class="min-w-0 break-words">{{ n.status === 'pending' ? `正在查：${n.query}` : n.query }}</span>
      </div>

      <template v-if="n.status === 'done'">
        <p v-if="n.summary" class="mb-0 mt-1.5 text-13px leading-relaxed">{{ n.summary }}</p>
        <ul v-if="n.findings?.length" class="mb-0 mt-1.5 pl-4 text-13px leading-relaxed">
          <li v-for="(f, i) in n.findings" :key="i">
            {{ f.point }}
            <template v-for="s in f.sources" :key="s">
              <a v-if="sourceUrl(n, s)" :href="sourceUrl(n, s)" target="_blank" rel="noopener noreferrer nofollow" class="dock-link">[{{ s }}]</a>
            </template>
          </li>
        </ul>

        <div v-if="n.sources?.length" class="dock-sources mt-2 flex flex-col gap-1 pt-2">
          <template v-for="(s, i) in n.sources" :key="i">
            <a
              v-if="safeHttpUrl(s.url)"
              :href="safeHttpUrl(s.url)"
              target="_blank"
              rel="noopener noreferrer nofollow"
              class="dock-source flex items-baseline gap-1.5 text-13px"
              :title="s.url"
            >
              <span class="shrink-0 text-12px text-[var(--el-text-color-secondary)]">{{ i + 1 }}</span>
              <span class="min-w-0 flex-1 truncate">{{ s.title || s.url }}</span>
              <span class="max-w-140px shrink-0 truncate text-12px text-[var(--el-text-color-secondary)]">
                {{ s.site_name || hostOf(s.url) }}
              </span>
            </a>
            <span v-else class="truncate text-13px text-[var(--el-text-color-secondary)]">{{ i + 1 }} {{ s.title }}</span>
          </template>
        </div>
      </template>
    </article>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-sources {
  border-top: 1px solid var(--el-border-color-lighter);
}
.dock-link,
.dock-source {
  color: var(--el-color-primary);
  text-decoration: none;
}
.dock-source:hover {
  text-decoration: underline;
}
</style>
