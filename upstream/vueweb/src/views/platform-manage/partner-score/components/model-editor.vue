<script setup lang="ts">
import { handlePartnerError } from '@/components/partner';
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCollapse,
  ElCollapseItem,
  ElDatePicker,
  ElDivider,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import type { EventType, ModelConfig, ScoreModel, Simulation } from '@/service/api/partner-score';
import { BANDS, publishModel, saveModel, simulateModel } from '@/service/api/partner-score';

/**
 * 评分模型编辑器（P4 §2）：草稿才可编辑；保存 → 试算 → 发布。
 * 发布：生效时间至少 7 天后；勾「立即生效」需要另一位平台管理员复核（后端判 DUAL_REVIEW_REQUIRED）。
 * 维度权重合计不强制等于 100（公式里会按适用维度的权重和归一），这里只实时提示合计值。
 */
defineOptions({ name: 'PartnerScoreModelEditor' });

const props = defineProps<{ model: ScoreModel }>();
const emit = defineEmits<{ (e: 'saved', m: ScoreModel): void }>();

const config = ref<ModelConfig>(JSON.parse(JSON.stringify(props.model.config)));
const eventTypes = ref<EventType[]>(JSON.parse(JSON.stringify(props.model.event_types ?? [])));
watch(
  () => props.model,
  (m) => {
    config.value = JSON.parse(JSON.stringify(m.config));
    eventTypes.value = JSON.parse(JSON.stringify(m.event_types ?? []));
    sim.value = null;
  },
);

const editable = computed(() => props.model.status === 'DRAFT');
const dimWeightSum = computed(() => config.value.dims.filter((d) => d.enabled).reduce((s, d) => s + Number(d.weight || 0), 0));

const AGGS = ['AVG', 'MEDIAN', 'COUNT', 'SUM', 'LATEST', 'REVIEW_BAYES', 'COMPLAINT_RATE', 'TENURE'];

const saving = ref(false);
async function save() {
  saving.value = true;
  try {
    const m = await saveModel(props.model.id, { config: config.value, event_types: eventTypes.value });
    ElMessage.success('草稿已保存');
    emit('saved', m);
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

const sim = ref<Simulation | null>(null);
const simulating = ref(false);
async function simulate() {
  simulating.value = true;
  try {
    await saveModel(props.model.id, { config: config.value, event_types: eventTypes.value });
    sim.value = await simulateModel(props.model.id);
  } catch (e) {
    handlePartnerError(e, '试算失败');
  } finally {
    simulating.value = false;
  }
}

const effectiveAt = ref<string | null>(null);
const immediate = ref(false);
const minDate = () => Date.now() + 7 * 86400_000 - 60_000;
async function publish() {
  if (!immediate.value && !effectiveAt.value) {
    ElMessage.warning('请选择生效时间（至少 7 天后），或勾选立即生效');
    return;
  }
  try {
    await saveModel(props.model.id, { config: config.value, event_types: eventTypes.value });
    const m = await publishModel(props.model.id, { effective_at: immediate.value ? null : effectiveAt.value, immediate: immediate.value });
    ElMessage.success(
      m.status === 'PENDING_APPROVAL' ? '已提交，等待另一位管理员复核后立即生效' : '已发布，生效前会通知受影响的伙伴',
    );
    emit('saved', m);
  } catch (e) {
    handlePartnerError(e, '发布失败');
  }
}
const bandKeys = ['S', 'A', 'B', 'C'] as const;
const simRows = computed(() =>
  (['S', 'A', 'B', 'C', 'D'] as const).map((b) => ({ band: b, before: sim.value?.band_before?.[b] ?? 0, after: sim.value?.band_after?.[b] ?? 0 })),
);
</script>

<template>
  <div class="model-editor">
    <ElAlert v-if="!editable" type="info" :closable="false" show-icon title="只有草稿可以编辑；要修改请先「复制为草稿」。" class="mb-12px" />
    <ElForm label-width="120px" :disabled="!editable" size="small">
      <div class="grid">
        <ElFormItem label="新入驻初始分"><ElInputNumber v-model="config.initial" :min="0" :max="100" /></ElFormItem>
        <ElFormItem label="收缩先验 prior"><ElInputNumber v-model="config.prior" :min="0" :max="100" /></ElFormItem>
        <ElFormItem label="加分上限 B_max"><ElInputNumber v-model="config.b_max" :min="0" :max="100" /></ElFormItem>
        <ElFormItem label="保护期（天）"><ElInputNumber v-model="config.protect_days" :min="0" :max="3650" /></ElFormItem>
        <ElFormItem label="提前结束：客户≥"><ElInputNumber v-model="config.protect_exit.clients" :min="0" /></ElFormItem>
        <ElFormItem label="且评价≥"><ElInputNumber v-model="config.protect_exit.reviews" :min="0" /></ElFormItem>
      </div>
      <ElFormItem label="分档线">
        <span v-for="b in bandKeys" :key="b" class="band-input">
          <ElTag :type="BANDS[b].type" size="small">{{ b }} ≥</ElTag>
          <ElInputNumber v-model="config.bands[b]" :min="0" :max="100" controls-position="right" style="width: 90px" />
        </span>
        <span class="muted">低于 C 线为 D 档</span>
      </ElFormItem>
    </ElForm>

    <ElDivider content-position="left">
      维度与指标
      <ElTag :type="dimWeightSum === 100 ? 'success' : 'warning'" size="small">启用维度权重合计 {{ dimWeightSum }}</ElTag>
    </ElDivider>
    <ElCollapse>
      <ElCollapseItem v-for="d in config.dims" :key="d.code" :name="d.code">
        <template #title>
          <span class="dim-title">
            {{ d.code }} {{ d.name }}
            <ElTag size="small" :type="d.enabled ? 'primary' : 'info'">{{ d.enabled ? `权重 ${d.weight}` : '停用' }}</ElTag>
          </span>
        </template>
        <ElForm inline size="small" :disabled="!editable">
          <ElFormItem label="启用"><ElSwitch v-model="d.enabled" /></ElFormItem>
          <ElFormItem label="权重"><ElInputNumber v-model="d.weight" :min="0" :max="100" /></ElFormItem>
          <ElFormItem label="窗口（天）"><ElInputNumber v-model="d.window_days" :min="1" :max="3650" /></ElFormItem>
        </ElForm>
        <ElTable :data="d.indicators" size="small">
          <ElTableColumn label="指标" min-width="160">
            <template #default="{ row }">{{ row.code }} {{ row.name }}</template>
          </ElTableColumn>
          <ElTableColumn label="启用" width="70">
            <template #default="{ row }"><ElSwitch v-model="row.enabled" :disabled="!editable" size="small" /></template>
          </ElTableColumn>
          <ElTableColumn label="权重" width="110">
            <template #default="{ row }"><ElInputNumber v-model="row.weight" :min="0" :disabled="!editable" size="small" style="width: 90px" /></template>
          </ElTableColumn>
          <ElTableColumn label="算法" width="140">
            <template #default="{ row }">
              <ElSelect v-model="row.agg" size="small" :disabled="!editable">
                <ElOption v-for="a in AGGS" :key="a" :label="a" :value="a" />
              </ElSelect>
            </template>
          </ElTableColumn>
          <ElTableColumn label="尺度" width="110">
            <template #default="{ row }">
              <ElSelect v-model="row.scale" size="small" :disabled="!editable">
                <ElOption label="线性" value="LINEAR" />
                <ElOption label="对数" value="LOG" />
              </ElSelect>
            </template>
          </ElTableColumn>
          <ElTableColumn label="good / bad / x_good" width="300">
            <template #default="{ row }">
              <template v-if="row.scale === 'LOG'">
                <ElInputNumber v-model="row.x_good" size="small" :disabled="!editable" style="width: 120px" />
              </template>
              <template v-else>
                <ElInputNumber v-model="row.good" size="small" :disabled="!editable" style="width: 120px" />
                <ElInputNumber v-model="row.bad" size="small" :disabled="!editable" style="width: 120px" />
              </template>
            </template>
          </ElTableColumn>
          <ElTableColumn label="n_min" width="110">
            <template #default="{ row }"><ElInputNumber v-model="row.n_min" :min="0" size="small" :disabled="!editable" style="width: 90px" /></template>
          </ElTableColumn>
        </ElTable>
      </ElCollapseItem>
    </ElCollapse>

    <ElDivider content-position="left">奖惩事件（写入时冻结分值，改了不追溯）</ElDivider>
    <ElTable :data="eventTypes" size="small">
      <ElTableColumn label="事件" min-width="170">
        <template #default="{ row }">
          <div>{{ row.name }}</div>
          <div class="muted">{{ row.code }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="触发业务事件" min-width="170">
        <template #default="{ row }"><ElInput v-model="row.trigger_event" size="small" :disabled="!editable" placeholder="手工 / 裁定" /></template>
      </ElTableColumn>
      <ElTableColumn label="分值" width="110">
        <template #default="{ row }"><ElInputNumber v-model="row.points" :step="0.5" size="small" :disabled="!editable" style="width: 90px" /></template>
      </ElTableColumn>
      <ElTableColumn label="全额天" width="100">
        <template #default="{ row }"><ElInputNumber v-model="row.full_days" :min="0" size="small" :disabled="!editable" style="width: 80px" :controls="false" /></template>
      </ElTableColumn>
      <ElTableColumn label="衰减天" width="100">
        <template #default="{ row }"><ElInputNumber v-model="row.decay_days" :min="0" size="small" :disabled="!editable" style="width: 80px" :controls="false" /></template>
      </ElTableColumn>
      <ElTableColumn label="30天上限" width="100">
        <template #default="{ row }"><ElInputNumber v-model="row.cap_30d" :min="0" size="small" :disabled="!editable" style="width: 80px" :controls="false" /></template>
      </ElTableColumn>
      <ElTableColumn label="可申诉" width="70">
        <template #default="{ row }"><ElSwitch v-model="row.appealable" size="small" :disabled="!editable" /></template>
      </ElTableColumn>
      <ElTableColumn label="故障豁免" width="80">
        <template #default="{ row }"><ElSwitch v-model="row.incident_exempt" size="small" :disabled="!editable" /></template>
      </ElTableColumn>
      <ElTableColumn label="启用" width="70">
        <template #default="{ row }"><ElSwitch v-model="row.enabled" size="small" :disabled="!editable" /></template>
      </ElTableColumn>
    </ElTable>

    <div v-if="editable" class="actions">
      <ElButton type="primary" :loading="saving" @click="save">保存草稿</ElButton>
      <ElButton :loading="simulating" @click="simulate">试算（用昨日数据）</ElButton>
      <ElDatePicker
        v-model="effectiveAt"
        type="datetime"
        value-format="YYYY-MM-DDTHH:mm:ssZ"
        placeholder="生效时间（≥ 7 天后）"
        :disabled="immediate"
        :disabled-date="(d: Date) => d.getTime() < minDate() - 86400_000"
      />
      <span class="switch">立即生效（需双人） <ElSwitch v-model="immediate" /></span>
      <ElButton type="success" @click="publish">发布</ElButton>
    </div>

    <template v-if="sim">
      <ElDivider content-position="left">试算结果（{{ sim.count }} 个伙伴身份）</ElDivider>
      <div class="sim">
        <ElTable :data="sim.histogram" size="small" style="width: 260px">
          <ElTableColumn label="分数段" prop="bucket" />
          <ElTableColumn label="人数" prop="count" width="80" />
        </ElTable>
        <ElTable :data="simRows" size="small" style="width: 280px">
          <ElTableColumn label="分档" prop="band" width="70" />
          <ElTableColumn label="现在" prop="before" />
          <ElTableColumn label="试算后" prop="after" />
        </ElTable>
        <ElTable :data="sim.movers" size="small" class="flex-1" max-height="320">
          <ElTableColumn label="跨档伙伴" prop="partner_name" min-width="140" />
          <ElTableColumn label="变化" min-width="200">
            <template #default="{ row }">
              {{ row.from_band }}（{{ Number(row.from_total).toFixed(1) }}） → {{ row.to_band }}（{{ Number(row.to_total).toFixed(1) }}）
            </template>
          </ElTableColumn>
        </ElTable>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
}
.band-input {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-right: 12px;
}
.dim-title {
  display: inline-flex;
  gap: 8px;
  align-items: center;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.actions {
  margin-top: 16px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  .switch {
    font-size: 13px;
  }
}
.sim {
  display: flex;
  gap: 12px;
  align-items: flex-start;
}
.flex-1 {
  flex: 1;
}
</style>
