<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { type DocgenDryRun, type DocgenDryRunRecipient, type DocgenField, type DocgenItemStatus, type DocgenRule, dryRunDocgenRule, fetchDocgenFields } from '@/service/api/docgen';
import { type QueryFormInstancesItem, queryFormInstances } from '@/service/api/form-designer';
import { loadApprovalFormSchema } from '@/views/approval-app/utils/form-display';
import { listText } from './automation-text';
import './docgen.scss';

defineOptions({ name: 'DocgenTrialPanel' });

/**
 * 试运行：挑一张真实单据，看按这条规则会生成什么、通知谁。什么都不会真的写、不会真的发。
 * 单据从表单自己的列表接口取，本人看不到的不会出现在这里。
 */
const props = defineProps<{
  rule: DocgenRule;
  columnName: string;
}>();

interface RecordOption {
  id: string;
  title: string;
  time: string;
}

const records = ref<RecordOption[]>([]);
const picked = ref('');
const listLoading = ref(false);
const listError = ref('');
const listed = ref(false);
const running = ref(false);
const runError = ref('');
const result = ref<DocgenDryRun | null>(null);
/** 用来给单据起个认得出的名字、按关键词找：前几个文字类字段 */
const titleFields = ref<Array<{ id: string; code: string }>>([]);
let definitionId = 0;
let searchSeq = 0;
let runSeq = 0;

const ITEM_STATUS: Record<DocgenItemStatus, { text: string; tone: string }> = {
  new: { text: '会生成', tone: 'new' },
  done: { text: '以前生成过，不会再生成', tone: 'done' },
  running: { text: '正在生成', tone: 'running' },
  uncertain: { text: '上次结果待确认', tone: 'warn' },
  invalid: { text: '生成不了', tone: 'bad' },
};

const generates = computed(() => props.rule.config.generate?.enabled !== false);
const freshCount = computed(() => (result.value?.items ?? []).filter((i) => i.status === 'new').length);
const headline = computed(() => {
  const r = result.value;
  if (!r) return null;
  if (r.outcome === 'skip') return { type: 'info' as const, text: '这张单据不会执行这条规则', detail: r.message };
  if (r.outcome === 'fail') return { type: 'error' as const, text: '这张单据按现在的设置会失败', detail: r.message };
  const parts: string[] = [];
  if (generates.value) parts.push(`会生成 ${freshCount.value} 张「${props.rule.target_name || '单据'}」`);
  if (r.notify) parts.push(`会通知 ${r.notify.recipient_count} 个人`);
  return { type: 'success' as const, text: `这张单据提交时，${parts.join('，') || '规则会执行'}`, detail: r.message };
});

/** 后端查过收件人的权限才分得出谁看不看得到 */
const accessKnown = computed(() => (result.value?.notify?.recipients ?? []).some((r) => typeof r.can_view_source === 'boolean'));

function accessOf(r: DocgenDryRunRecipient): { text: string; tone: string } {
  if (r.can_view_source === false) return { text: '看不到这张单据', tone: 'bad' };
  if (r.can_view_link === false) return { text: '点开的单据看不到', tone: 'warn' };
  if (r.can_view_source === true) return { text: '看得到', tone: 'done' };
  return { text: '没有查到', tone: 'disabled' };
}

/** 收到的内容和大家不一样的（看不到单据的，字段的位置是「（无权查看）」），内容一样的归在一起 */
const otherTexts = computed(() => {
  const n = result.value?.notify;
  const groups = new Map<string, { title: string; content: string; names: string[] }>();
  for (const r of n?.recipients ?? []) {
    const title = r.title ?? n?.title ?? '';
    const content = r.content ?? n?.content ?? '';
    if (title !== n?.title || content !== n?.content) {
      const key = `${title}\n${content}`;
      const found = groups.get(key) ?? { title, content, names: [] };
      found.names.push(r.name || `成员 #${r.user_id}`);
      groups.set(key, found);
    }
  }
  return [...groups.values()];
});
const everyoneDiffers = computed(() => {
  const n = result.value?.notify;
  return Boolean(n?.recipients.length) && otherTexts.value.reduce((sum, g) => sum + g.names.length, 0) === n?.recipient_count;
});

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

function textOf(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value)) return value.map(textOf).filter(Boolean).join('、');
  if (typeof value === 'object') {
    const o = value as Record<string, unknown>;
    return textOf(o.label ?? o.name ?? o.text ?? '');
  }
  return String(value).trim();
}

function toOption(item: QueryFormInstancesItem): RecordOption {
  const values = titleFields.value.map((f) => textOf(item.root_values?.[f.code] ?? item.root_values?.[f.id])).filter(Boolean);
  return { id: item.mongo_instance_id, title: values.slice(0, 2).join(' · ').slice(0, 60) || '（没有文字内容的单据）', time: (item.created_at ?? '').replace('T', ' ').slice(0, 16) };
}

async function search(keyword = '') {
  searchSeq += 1;
  const mine = searchSeq;
  listLoading.value = true;
  listError.value = '';
  try {
    const word = keyword.trim();
    const ids = titleFields.value.map((f) => f.id);
    const res = await queryFormInstances({
      system_id: props.rule.source_system_id,
      column_id: props.rule.source_column_id,
      definition_id: definitionId,
      status: 'submitted',
      page: 1,
      per_page: 20,
      ...(word && ids.length ? { keyword: word, keyword_field_ids: ids } : {}),
    });
    if (mine !== searchSeq) return;
    records.value = res.items.map(toOption);
  } catch {
    if (mine === searchSeq) listError.value = '单据列表没有取到，请重试';
  } finally {
    if (mine === searchSeq) {
      listLoading.value = false;
      listed.value = true;
    }
  }
}

async function start() {
  listLoading.value = true;
  listError.value = '';
  try {
    const { source_system_id: systemId, source_column_id: columnId } = props.rule;
    const [catalog, schema] = await Promise.all([fetchDocgenFields(systemId, columnId), loadApprovalFormSchema(systemId, columnId)]);
    definitionId = catalog.definition_id;
    const codes = new Map((schema?.fieldSchema ?? []).map((f) => [String(f.id), String(f.code || f.id)]));
    const usable = (f: DocgenField) => ['serial_number', 'input_text', 'textarea', 'select', 'radio'].includes(f.type);
    titleFields.value = [...catalog.root.filter((f) => f.type === 'serial_number'), ...catalog.root.filter((f) => f.type !== 'serial_number' && usable(f))]
      .slice(0, 5)
      .map((f) => ({ id: f.id, code: codes.get(f.id) ?? f.id }));
    await search();
  } catch (e) {
    listError.value = messageOf(e);
    listLoading.value = false;
  }
}

async function run() {
  if (!picked.value) return;
  runSeq += 1;
  const mine = runSeq;
  running.value = true;
  runError.value = '';
  result.value = null;
  try {
    const res = await dryRunDocgenRule(props.rule.id, picked.value);
    if (mine === runSeq) result.value = res;
  } catch (e) {
    if (mine === runSeq) runError.value = messageOf(e);
  } finally {
    if (mine === runSeq) running.value = false;
  }
}

watch(
  () => props.rule.id,
  () => {
    picked.value = '';
    result.value = null;
    runError.value = '';
    listed.value = false;
    start();
  },
  { immediate: true },
);
</script>

<template>
  <div class="dg-trial">
    <ElAlert type="info" show-icon :closable="false" class="dg-block" title="只是试算：不会真的生成单据，也不会真的发通知" />
    <div class="dg-trial__pick">
      <label class="dg-trial__label" for="dg-trial-record">拿哪张「{{ columnName }}」来试</label>
      <ElSelect
        id="dg-trial-record"
        v-model="picked"
        filterable
        remote
        remote-show-suffix
        :remote-method="search"
        :loading="listLoading"
        placeholder="选一张已经提交的单据，可以输关键词找"
        no-data-text="没有找到单据"
        class="dg-trial__select"
        @change="run"
      >
        <ElOption v-for="r in records" :key="r.id" :value="r.id" :label="r.title">
          <span class="dg-trial__option">{{ r.title }}</span>
          <span class="dg-option-note">{{ r.time }}</span>
        </ElOption>
      </ElSelect>
      <ElButton v-if="picked" :loading="running" @click="run">再试一次</ElButton>
    </div>

    <ElAlert v-if="listError" type="error" show-icon :closable="false" class="dg-block" :title="listError">
      <ElButton link type="primary" @click="start">重新加载</ElButton>
    </ElAlert>
    <ElEmpty v-else-if="listed && !listLoading && !records.length && !picked" :image-size="72" description="还没有可以试的单据">
      <p class="dg-hint dg-hint--center">先提交一张「{{ columnName }}」，再回来试运行。规则已经保存，不会丢。</p>
    </ElEmpty>

    <ElAlert v-if="runError" type="error" show-icon :closable="false" class="dg-block" :title="runError" />
    <div v-loading="running" class="dg-trial__result" aria-live="polite">
      <template v-if="result && headline">
        <ElAlert :type="headline.type" show-icon :closable="false" class="dg-block" :title="headline.text" :description="headline.detail || undefined" />

        <section v-if="result.items.length" class="dg-trial__card">
          <h4 class="dg-trial__title">会生成的单据</h4>
          <ul class="dg-trial__items">
            <li v-for="item in result.items" :key="item.key">
              <div class="dg-trial__item-head">
                <span>「{{ rule.target_name || '单据' }}」<template v-if="item.row_no">· 来自明细第 {{ item.row_no }} 行</template></span>
                <span class="dg-tag" :class="`dg-tag--${ITEM_STATUS[item.status].tone}`">{{ ITEM_STATUS[item.status].text }}</span>
              </div>
              <dl v-if="item.summary.length" class="dg-trial__values">
                <div v-for="(s, i) in item.summary" :key="i">
                  <dt>{{ s.label }}</dt>
                  <dd>{{ s.text || '（空）' }}</dd>
                </div>
              </dl>
              <ul v-if="item.problems.length" class="dg-problems">
                <li v-for="(p, i) in item.problems" :key="i">{{ p }}</li>
              </ul>
            </li>
          </ul>
          <p class="dg-field-note">这里只列出前几项内容，生成时所有配好的字段都会填。</p>
        </section>

        <section v-if="result.notify" class="dg-trial__card">
          <h4 class="dg-trial__title">会发的通知</h4>
          <ElAlert v-for="(b, i) in result.notify.blocked ?? []" :key="i" type="warning" show-icon :closable="false" class="dg-block" :title="b.message" />
          <template v-if="accessKnown">
            <p class="dg-trial__to">发给 {{ result.notify.recipient_count }} 个人：</p>
            <ul class="dg-trial__people">
              <li v-for="r in result.notify.recipients" :key="r.user_id">
                {{ r.name || `成员 #${r.user_id}` }}
                <span class="dg-tag" :class="`dg-tag--${accessOf(r).tone}`">{{ accessOf(r).text }}</span>
              </li>
            </ul>
            <p v-if="result.notify.recipient_count > result.notify.recipients.length" class="dg-field-note">这里只列出前 {{ result.notify.recipients.length }} 个人。</p>
          </template>
          <p v-else class="dg-trial__to">
            发给：
            <template v-if="result.notify.recipients.length">
              {{ result.notify.recipients.map((r) => r.name || `成员 #${r.user_id}`).join('、') }}
              <template v-if="result.notify.recipient_count > result.notify.recipients.length">等 {{ result.notify.recipient_count }} 人</template>
            </template>
            <template v-else>没有人</template>
          </p>
          <template v-if="!everyoneDiffers">
            <p v-if="otherTexts.length" class="dg-trial__to">看得到单据的人，收到的内容会是：</p>
            <div class="dg-trial__message">
              <strong>{{ result.notify.title }}</strong>
              <p>{{ result.notify.content }}</p>
            </div>
          </template>
          <template v-for="(g, i) in otherTexts" :key="i">
            <p class="dg-trial__to">{{ listText(g.names, 5) }}收到的内容会是：</p>
            <div class="dg-trial__message">
              <strong>{{ g.title }}</strong>
              <p>{{ g.content }}</p>
            </div>
          </template>
          <p v-if="result.notify.link" class="dg-field-note">点开看到的是{{ result.notify.link === 'target' ? `生成出来的「${rule.target_name || '单据'}」` : `提交的这张「${columnName}」` }}。</p>
          <p v-if="result.notify.note" class="dg-warn-text">{{ result.notify.note }}</p>
        </section>
      </template>
    </div>
  </div>
</template>
