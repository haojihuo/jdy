<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type CounterBalance,
  type CounterLedgerItem,
  type CounterReview,
  type CounterRule,
  correctCounterBalance,
  fetchCounterBalance,
  fetchCounterLedger,
  fetchCounterReviews,
} from '@/service/api/counters';
import { fetchDocgenFields } from '@/service/api/docgen';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { deltaText, isPlainNumber, numText } from './counter-text';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './counter.scss';

defineOptions({ name: 'DocgenCounterLedger' });

/** 加减记录：每一次变动从几变成几、哪张单、谁提交的；待核对的单子排最上面，写明怎么处理 */
const props = defineProps<{ rule: CounterRule; columnName: string }>();

const items = ref<CounterLedgerItem[]>([]);
const reviews = ref<CounterReview[]>([]);
const nextId = ref<number | null>(null);
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
const viewer = reactive({ visible: false, recordId: '', title: '', definitionId: 0 });
const fix = reactive({ visible: false, loading: false, saving: false, error: '', actual: '', reason: '', balance: null as CounterBalance | null });

const messageOf = (e: unknown) => (e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试');

async function reload() {
  loading.value = true;
  error.value = '';
  try {
    const [page, held] = await Promise.all([fetchCounterLedger(props.rule.id), fetchCounterReviews(props.rule.id)]);
    items.value = page.items;
    nextId.value = page.next_before_id;
    reviews.value = held.items;
  } catch (e) {
    error.value = messageOf(e);
  } finally {
    loading.value = false;
  }
}
reload();

async function loadMore() {
  if (!nextId.value || loadingMore.value) return;
  loadingMore.value = true;
  try {
    const page = await fetchCounterLedger(props.rule.id, nextId.value);
    const seen = new Set(items.value.map((i) => i.id));
    items.value = [...items.value, ...page.items.filter((i) => !seen.has(i.id))];
    nextId.value = page.next_before_id;
  } catch (e) {
    ElMessage.error(messageOf(e));
  } finally {
    loadingMore.value = false;
  }
}

async function view(recordId: string, title: string) {
  try {
    if (!viewer.definitionId) viewer.definitionId = (await fetchDocgenFields(props.rule.system_id, props.rule.column_id)).definition_id;
    Object.assign(viewer, { recordId, title: `${props.columnName} · ${title}`, visible: true });
  } catch (e) {
    ElMessage.error(messageOf(e));
  }
}

async function loadBalance(id: number) {
  fix.loading = true;
  try {
    fix.balance = await fetchCounterBalance(id);
  } catch (e) {
    fix.balance = null;
    fix.error = messageOf(e);
  } finally {
    fix.loading = false;
  }
}

function openFix(item: CounterLedgerItem) {
  Object.assign(fix, { visible: true, error: '', actual: '', reason: '', balance: null });
  loadBalance(item.balance_id);
}

async function saveFix() {
  const { balance } = fix;
  if (!balance || fix.saving) return;
  fix.error = '';
  if (!isPlainNumber(fix.actual)) fix.error = '请填实际的数';
  else if (!fix.reason.trim()) fix.error = '请写一句为什么改，以后好查';
  if (fix.error) return;
  fix.saving = true;
  try {
    await correctCounterBalance(balance.id, { actual: fix.actual.trim(), reason: fix.reason.trim(), seq: balance.seq });
    ElMessage.success('已校正，并留了记录');
    fix.visible = false;
    reload();
  } catch (e) {
    // 刚才又有单子提交过，数已经变了：换成最新的数，让人重新核对
    if ((e as { status?: number }).status === 409) {
      await loadBalance(balance.id);
      fix.error = '刚才又有单子提交，数已经变了。下面已经换成最新的，请重新核对再保存。';
    } else fix.error = messageOf(e);
  } finally {
    fix.saving = false;
  }
}

defineExpose({ reload, loading });
</script>

<template>
  <div v-loading="loading" class="dc-ledger">
    <ElAlert v-if="error" type="error" show-icon :closable="false" class="dg-block" :title="error">
      <ElButton link type="primary" @click="reload">重新加载</ElButton>
    </ElAlert>
    <template v-else>
      <section v-if="reviews.length" class="dc-review" aria-label="待核对">
        <h3 class="dc-review__title">{{ reviews.length }} 张单子待核对</h3>
        <p>这几张保存到一半断了，系统拿不准该算多少，先把数占住：可能显示少了，但不会多发。</p>
        <ol class="dc-review__how">
          <li>点「看单子」，核对内容对不对。</li>
          <li>到「{{ columnName }}」的数据列表里找到它，点「编辑」，把内容改对，再提交一次，数就对上了。</li>
          <li>这张单子不要了，就删掉它，占住的数会退回。</li>
        </ol>
        <ul class="dc-review__list">
          <li v-for="r in reviews" :key="r.record_id">
            <div>
              <strong>{{ r.title || '没有标题的单子' }}</strong>
              <span class="dg-runlist__time">{{ r.actor_name }} · {{ r.since }}</span>
            </div>
            <span v-for="(h, i) in r.holds" :key="i">占住{{ h.target_title ? `「${h.target_title}」的` : '' }}「{{ h.field_label }}」，{{ String(h.amount).startsWith('-') ? '要减' : '要加' }} {{ numText(h.amount).replace('-', '') }}</span>
            <span v-if="r.message" class="dg-reason">{{ r.message }}</span>
            <ElButton link type="primary" @click="view(r.record_id, r.title)">看单子</ElButton>
          </li>
        </ul>
      </section>

      <div v-if="items.length" class="dg-runlist dc-runlist" role="table" aria-label="加减记录">
        <div class="dg-runlist__row dg-runlist__row--head" role="row">
          <span role="columnheader">时间</span>
          <span role="columnheader">改了哪一条</span>
          <span role="columnheader">从几变成几</span>
          <span role="columnheader">哪张单、谁提交的</span>
          <span role="columnheader">操作</span>
        </div>
        <div v-for="i in items" :key="i.id" class="dg-runlist__row" role="row">
          <span role="cell" class="dg-runlist__time">{{ i.at }}</span>
          <span role="cell" class="dc-runlist__name">{{ i.target_title }}<br /><span class="dg-runlist__time">{{ i.field_label }}</span></span>
          <span role="cell" class="dc-runlist__nums">
            {{ numText(i.before) }} → {{ numText(i.after) }}
            <b :class="String(i.delta).startsWith('-') ? 'is-minus' : 'is-plus'">{{ deltaText(i.delta) }}</b>
            <span v-if="i.exceeded" class="dg-tag dg-tag--warn">超出范围</span>
          </span>
          <span role="cell" class="dg-runlist__note">
            <ElButton v-if="i.source" link type="primary" @click="view(i.source.record_id, i.source.title)">{{ i.source.title || '查看单子' }}</ElButton>
            <span>{{ [i.actor_name, i.reason_text].filter(Boolean).join(' · ') }}</span>
            <span v-if="i.note" class="dg-reason">{{ i.note }}</span>
          </span>
          <span role="cell" class="dg-runlist__op"><ElButton link type="primary" @click="openFix(i)">校正</ElButton></span>
        </div>
      </div>
      <ElEmpty v-else-if="!loading" :image-size="88" description="还没有加减过">
        <p class="dg-hint dg-hint--center">{{ rule.status === 'enabled' ? `有人提交「${columnName}」时，这里会记一行。` : '规则还没有启用，启用以后才会加减。' }}</p>
      </ElEmpty>
      <div v-if="nextId" class="dg-runlist__more">
        <ElButton link type="primary" :loading="loadingMore" @click="loadMore">看更早的</ElButton>
      </div>
    </template>

    <StandardDialog v-model="fix.visible" title="校正这个数" width="460px" append-to-body :show-fullscreen="false" class="dc-fix">
      <div v-loading="fix.loading">
        <ElAlert v-if="fix.error" type="error" show-icon :closable="false" class="dg-block" :title="fix.error" />
        <template v-if="fix.balance">
          <p>「{{ fix.balance.title }}」的「{{ fix.balance.field_label }}」现在是 <b>{{ numText(fix.balance.value) }}</b></p>
          <label class="dc-fix__item">实际是多少<ElInput v-model="fix.actual" inputmode="decimal" placeholder="填盘点出来的数" /></label>
          <label class="dc-fix__item">为什么改<ElInput v-model="fix.reason" maxlength="200" placeholder="比如：月底盘点" /></label>
        </template>
      </div>
      <template #footer>
        <ElButton @click="fix.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="fix.saving" :disabled="!fix.balance" @click="saveFix">保存</ElButton>
      </template>
    </StandardDialog>
    <DocgenRecordViewDialog
      v-if="viewer.recordId"
      v-model:visible="viewer.visible"
      :system-id="rule.system_id"
      :column-id="rule.column_id"
      :definition-id="viewer.definitionId"
      :record-id="viewer.recordId"
      :title="viewer.title"
    />
  </div>
</template>
