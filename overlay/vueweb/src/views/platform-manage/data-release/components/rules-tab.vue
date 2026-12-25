<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElInputNumber, ElMessage, ElOption, ElSelect, ElSkeleton, ElSwitch, ElTable, ElTableColumn } from 'element-plus';
import { fetchRules, previewRules, submitRule } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { RULE_CARDS, type RuleConfig, type RulePreview, type RuleValue, type Rules, changedConfig, configError, currentConfig, fieldLabel, parseDays, reasonError, timeText, valueText } from '../data-release-model';

/** 规则设置：默认值、范围、现行值都来自接口。改完先算影响，再写原因提交，另一人批准后生效 */
defineProps<{ canEdit: boolean }>();

const rules = ref<Rules | null>(null);
const error = ref('');
const form = reactive<RuleConfig>({});
const daysText = reactive<Record<string, string>>({});
const cards = computed(() => (rules.value ? RULE_CARDS.map((c) => ({ ...c, fields: c.fields.filter((f) => f.key in rules.value!.defaults) })).filter((c) => c.fields.length || c.note) : []));
const changed = computed(() => (rules.value ? changedConfig(rules.value, form) : {}));
const dirty = computed(() => Object.keys(changed.value).length > 0);

function fill() {
  if (!rules.value) return;
  const now = currentConfig(rules.value);
  for (const k of Object.keys(form)) delete form[k];
  Object.assign(form, JSON.parse(JSON.stringify(now)) as RuleConfig);
  for (const [k, v] of Object.entries(now)) if (Array.isArray(v)) daysText[k] = v.join('、');
  formError.value = '';
}
async function load() {
  try {
    rules.value = await fetchRules();
    error.value = '';
    fill();
  } catch (e) {
    rules.value = null;
    error.value = jdy2ErrorMessage(e, '规则没有加载出来');
  }
}
function onDays(key: string, text: string) {
  daysText[key] = text;
  const v = parseDays(text);
  form[key] = (v ?? '') as RuleValue;
}

const formError = ref('');
const dialog = ref(false);
const preview = ref<RulePreview | null>(null);
const reason = ref('');
const dialogError = ref('');
const busy = ref(false);

async function openPreview() {
  if (busy.value || !rules.value) return;
  formError.value = configError(rules.value, form) ?? '';
  if (formError.value) return;
  busy.value = true;
  try {
    preview.value = await previewRules(changed.value);
    reason.value = '';
    dialogError.value = '';
    dialog.value = true;
  } catch (e) {
    formError.value = jdy2ErrorMessage(e, '影响没有算出来，先不能提交');
  } finally {
    busy.value = false;
  }
}
async function submit() {
  if (busy.value || !rules.value) return;
  dialogError.value = reasonError(reason.value) ?? '';
  if (dialogError.value) return;
  busy.value = true;
  try {
    await submitRule(rules.value.active?.version ?? 0, changed.value, reason.value.trim());
    dialog.value = false;
    ElMessage.success('已提交，等另一位员工批准后生效');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') dialogError.value = jdy2ErrorMessage(e, '没有提交成功，请稍后再试');
  } finally {
    busy.value = false;
  }
}
const limitText = (key: string) => (rules.value?.limits[key] ? `可填 ${rules.value.limits[key][0]} 到 ${rules.value.limits[key][1]}` : '');

onMounted(load);
defineExpose({ reload: load });
</script>

<template>
  <div>
    <ElAlert v-if="error" type="error" :closable="false" :title="error"><ElButton size="small" @click="load">重新加载</ElButton></ElAlert>
    <ElSkeleton v-else-if="!rules" :rows="6" animated />
    <template v-else>
      <ElAlert v-if="!rules.active" class="mb-12px" type="info" :closable="false" title="还没有生效的规则，下面是建议的默认值。提交并由另一人批准后才开始使用。" />
      <ElAlert v-if="rules.pending" class="mb-12px" type="warning" :closable="false" title="已有一张改规则的单子在等批准，处理完才能再提交。" />
      <div class="rules__cards">
        <section v-for="c in cards" :key="c.title" class="rules__card">
          <h3>{{ c.title }}</h3>
          <p v-if="c.note" class="rules__note">{{ c.note }}</p>
          <div v-for="f in c.fields" :key="f.key" class="rules__field">
            <span class="rules__label">{{ fieldLabel(f.key, rules.labels) }}</span>
            <template v-if="!canEdit || rules.pending">{{ valueText(f.key, form[f.key]) }}</template>
            <template v-else-if="f.type === 'number'">
              <ElInputNumber v-model="form[f.key] as number" :precision="0" :controls="false" :aria-label="f.label" class="rules__num" />
              <span class="rules__note">{{ f.unit }} {{ limitText(f.key) }}</span>
            </template>
            <ElInput v-else-if="f.type === 'days'" :model-value="daysText[f.key]" :aria-label="f.label" maxlength="60" placeholder="例如 30、15、7" @update:model-value="(v: string) => onDays(f.key, v)" />
            <ElSwitch v-else-if="f.type === 'switch'" v-model="form[f.key] as boolean" :aria-label="f.label" active-text="允许" inactive-text="不允许" inline-prompt />
            <template v-else>
              <ElSelect v-model="form[f.key] as string" :aria-label="f.label" class="rules__sel">
                <ElOption value="manual" label="每批由人批准" />
                <ElOption value="auto" label="到时间自动执行" :disabled="!rules.auto.allowed" />
              </ElSelect>
              <span v-if="!rules.auto.allowed" class="rules__note">先由人批准顺利做完 {{ rules.auto.need ?? '几' }} 批，才能改成自动（现在 {{ rules.auto.good_batches ?? '没查到' }} 批）</span>
            </template>
          </div>
        </section>
      </div>
      <div v-if="formError" class="rules__error">{{ formError }}</div>
      <div v-if="canEdit && !rules.pending" class="rules__acts">
        <ElButton type="primary" :disabled="!dirty" :loading="busy" @click="openPreview">{{ rules.active ? '看影响并提交' : '启用这套规则' }}</ElButton>
        <ElButton :disabled="!dirty || !rules.active" @click="fill">放弃修改</ElButton>
      </div>
      <h3 class="rules__sub">改过的版本</h3>
      <ElTable :data="rules.history" size="small" empty-text="还没有改过">
        <ElTableColumn label="版本" width="70" prop="version" />
        <ElTableColumn label="生效时间" width="150"><template #default="{ row }">{{ timeText(row.effective_from) }}</template></ElTableColumn>
        <ElTableColumn label="缓冲 / 保留" width="150"><template #default="{ row }">{{ valueText('plan.buffer_days', row.config['plan.buffer_days']) }} / {{ valueText('plan.keep_days', row.config['plan.keep_days']) }}</template></ElTableColumn>
        <ElTableColumn label="原因" min-width="180"><template #default="{ row }">{{ row.reason ?? '—' }}</template></ElTableColumn>
      </ElTable>
    </template>

    <ElDialog v-model="dialog" title="确认改动和影响" width="min(600px, calc(100vw - 24px))" append-to-body :close-on-click-modal="false" class="release-dialog">
      <template v-if="preview">
        <ul class="rules__diff">
          <li v-for="d in preview.diff" :key="d.key">{{ d.label }}：从 {{ valueText(d.key, d.before) }} 改为 <b>{{ valueText(d.key, d.after) }}</b></li>
          <li v-if="!preview.diff.length">和现在的规则一样</li>
        </ul>
        <ElAlert type="info" :closable="false" :title="preview.note ?? '没有查到影响说明'" />
        <p class="rules__note">截止日变晚 {{ preview.later ?? '没查到' }} 家，不变 {{ preview.unchanged ?? '没查到' }} 家。已经在缓冲或保留期的企业，日期只会变晚，不会变早。</p>
        <ElTable v-if="preview.items.length" :data="preview.items" size="small" max-height="220">
          <ElTableColumn label="企业" prop="company_name" min-width="150" />
          <ElTableColumn label="现在的日期" prop="before" width="120" />
          <ElTableColumn label="改后的日期" prop="after" width="120" />
        </ElTable>
      </template>
      <div class="mb-4px mt-12px text-13px">原因（必填）</div>
      <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="为什么要改，至少 4 个字" />
      <div v-if="dialogError" class="rules__error">{{ dialogError }}</div>
      <template #footer>
        <ElButton @click="dialog = false">取消</ElButton>
        <ElButton type="primary" :loading="busy" :disabled="!preview?.diff.length" @click="submit">提交，等另一人批准</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.rules__cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr));
  gap: 12px;
}

.rules__card {
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 6px;
}

.rules__card h3,
.rules__sub {
  margin: 0 0 10px;
  font-size: 15px;
  font-weight: 600;
}

.rules__sub {
  margin-top: 20px;
}

.rules__field {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 8px;
  min-height: 32px;
  margin-bottom: 8px;
}

.rules__label {
  width: 150px;
}

.rules__field > :deep(.el-input) {
  flex: 1;
  min-width: 160px;
}

.rules__num {
  width: 80px;
}

.rules__sel {
  width: 150px;
}

.rules__note {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

p.rules__note {
  margin: 8px 0;
}

.rules__error {
  margin-top: 8px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.rules__acts {
  margin-top: 12px;
}

.rules__diff {
  margin: 0 0 12px;
  padding-left: 18px;
  line-height: 1.8;
  list-style: disc;
}
</style>
