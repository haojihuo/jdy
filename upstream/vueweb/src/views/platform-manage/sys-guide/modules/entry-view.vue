<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElTag } from 'element-plus';
import type { GuideEntryDetail } from '@/service/api/ai-guide';
import GuideImage from './guide-image.vue';
import {
  AUDIENCE_LABEL,
  CONFIDENCE_LABEL,
  PLAN_OPTIONS,
  ROLE_OPTIONS,
  STATUS_LABEL,
  formatTime,
  isSafePath,
  labelsOf,
  normalizePayload,
  supportMeta,
} from './guide-view';

/** 一条资料的只读展示；资料库和教程问答的来源抽屉共用 */
const props = defineProps<{ detail: GuideEntryDetail }>();

const router = useRouter();
const p = computed(() => normalizePayload(props.detail.entry));
const links = computed(() =>
  p.value.nav
    .filter((n) => isSafePath(n.path))
    .map((n) => ({ ...n, href: router.resolve(n.path).href })),
);
const lists = computed(() =>
  [
    { label: '能做什么', items: p.value.can, ordered: false },
    { label: '不能做什么', items: p.value.cannot, ordered: false },
    { label: '操作步骤', items: p.value.steps, ordered: true },
    { label: '替代做法', items: p.value.alternatives, ordered: false },
    { label: '用户会怎么问', items: p.value.questions, ordered: false },
  ].filter((l) => l.items.length),
);
const facts = computed(() =>
  [
    { label: '所属模块', text: props.detail.module_label },
    { label: '使用范围', text: AUDIENCE_LABEL[p.value.audience] },
    { label: '谁能操作', text: labelsOf(p.value.roles, ROLE_OPTIONS) },
    {
      label: '适用版本',
      text: [labelsOf(p.value.plans, PLAN_OPTIONS) || '不限或未注明', p.value.plan_note]
        .filter(Boolean)
        .join('。'),
    },
    { label: '平台开关', text: p.value.switches.join('、') },
    { label: '核实程度', text: CONFIDENCE_LABEL[p.value.confidence] },
    { label: '关键词', text: p.value.keywords.join('、') },
    { label: '资料编号', text: props.detail.key },
    { label: '最近更新', text: formatTime(props.detail.updated_at) },
  ].filter((f) => f.text),
);
</script>

<template>
  <div class="entry">
    <div class="entry__head">
      <ElTag :type="supportMeta(p.support).type">{{ supportMeta(p.support).label }}</ElTag>
      <ElTag v-if="detail.status !== 'active'" type="info">{{ STATUS_LABEL[detail.status] }}</ElTag>
      <p>{{ p.summary }}</p>
    </div>

    <section v-for="l in lists" :key="l.label">
      <h4>{{ l.label }}</h4>
      <component :is="l.ordered ? 'ol' : 'ul'">
        <li v-for="(item, i) in l.items" :key="i">{{ item }}</li>
      </component>
    </section>

    <section v-if="p.images.length">
      <h4>配图和视频</h4>
      <div class="entry__images">
        <GuideImage
          v-for="img in p.images"
          :key="img.name"
          :name="img.name"
          :caption="img.caption"
          :width="240"
        />
      </div>
    </section>

    <section v-if="links.length">
      <h4>站内入口</h4>
      <ul>
        <li v-for="n in links" :key="n.path">
          <a :href="n.href" target="_blank" rel="noopener">{{ n.label }}</a>
        </li>
      </ul>
    </section>

    <dl class="entry__facts">
      <template v-for="f in facts" :key="f.label">
        <dt>{{ f.label }}</dt>
        <dd>{{ f.text }}</dd>
      </template>
    </dl>

    <details v-if="p.sources.length" class="entry__sources">
      <summary>依据（给研发核对用，{{ p.sources.length }} 处）</summary>
      <ul>
        <li v-for="(s, i) in p.sources" :key="i">
          <code>{{ s.path }}</code>
          <span v-if="s.note">{{ s.note }}</span>
        </li>
      </ul>
    </details>
  </div>
</template>

<style scoped lang="scss">
.entry {
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.75;
  overflow-wrap: anywhere;

  h4 {
    margin: 18px 0 4px;
    font-size: 13px;
    font-weight: 600;
  }

  ul,
  ol {
    margin: 0;
    padding-left: 20px;
  }

  ul {
    list-style: disc;
  }

  ol {
    list-style: decimal;
  }

  li {
    margin: 3px 0;
  }

  a {
    color: var(--el-color-primary);
  }
}

.entry__head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  p {
    width: 100%;
    margin: 0;
    font-weight: 500;
  }
}

.entry__images {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 6px;
}

.entry__facts {
  display: grid;
  grid-template-columns: 72px minmax(0, 1fr);
  gap: 6px 12px;
  margin: 20px 0 0;
  padding-top: 14px;
  border-top: 1px solid var(--el-border-color-lighter);
  font-size: 13px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
  }
}

.entry__sources {
  margin-top: 14px;
  color: var(--el-text-color-secondary);
  font-size: 12px;

  summary {
    cursor: pointer;
  }

  code {
    margin-right: 8px;
  }
}
</style>
