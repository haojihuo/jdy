<script setup lang="ts">
/** 隐患详情抽屉：基本信息 + 处理记录；按权限显示「提交整改」「复查」操作。 */
import { ref, watch, computed } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { api, useHsStore, fmtDateTime } from '@/hs';
import { LOG_ACTIONS, levelType, statusType, type Hazard } from './types';

const props = defineProps<{ id: number | null }>();
const emit = defineEmits<{ (e: 'close'): void; (e: 'changed'): void }>();

const store = useHsStore();
const visible = computed({ get: () => props.id !== null, set: (v) => !v && emit('close') });
const h = ref<Hazard | null>(null);
const loading = ref(false);
const measure = ref('');
const reviewComment = ref('');
const submitting = ref(false);

async function load(): Promise<void> {
  if (props.id === null) return;
  loading.value = true;
  try {
    h.value = await api.get<Hazard>(`api/hazards/${props.id}`);
  } finally {
    loading.value = false;
  }
}
watch(() => props.id, load, { immediate: true });

const canRectify = computed(() => {
  if (!h.value || !store.can('hazard.rectify')) return false;
  const open = ['reported', 'rectifying', 'rejected'].includes(h.value.status);
  return open && (h.value.rectifier_id === store.user?.user_id || store.scope('hazard.rectify') !== 'self');
});
const canReview = computed(() => h.value?.status === 'rectified' && store.can('hazard.review'));

async function rectify(): Promise<void> {
  if (!h.value) return;
  if (measure.value.trim().length < 2) return void ElMessage.warning('请填写整改措施');
  submitting.value = true;
  try {
    h.value = await api.post<Hazard>(`api/hazards/${h.value.id}/rectify`, { version: h.value.version, rectify_measure: measure.value.trim() });
    measure.value = '';
    ElMessage.success('整改已提交，等待复查');
    emit('changed');
  } catch (e) {
    if ((e as { status?: number }).status === 409) load();
  } finally {
    submitting.value = false;
  }
}

async function review(result: 'pass' | 'reject'): Promise<void> {
  if (!h.value) return;
  if (result === 'reject' && reviewComment.value.trim() === '') return void ElMessage.warning('不通过请写明原因');
  if (result === 'pass') {
    try {
      await ElMessageBox.confirm('确认复查通过并闭环？', '复查', { type: 'warning' });
    } catch {
      return;
    }
  }
  submitting.value = true;
  try {
    h.value = await api.post<Hazard>(`api/hazards/${h.value.id}/review`, { version: h.value.version, result, comment: reviewComment.value.trim() || null });
    reviewComment.value = '';
    ElMessage.success(result === 'pass' ? '已闭环' : '已退回整改');
    emit('changed');
  } catch (e) {
    if ((e as { status?: number }).status === 409) load();
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <el-drawer v-model="visible" size="560px" :title="h ? `${h.no} · ${h.title}` : '隐患详情'" destroy-on-close>
    <div v-loading="loading">
      <template v-if="h">
        <el-descriptions :column="2" border size="small">
          <el-descriptions-item label="状态">
            <el-tag :type="statusType(h.status)" size="small">{{ h.status_text }}</el-tag>
            <el-tag v-if="h.overdue" type="danger" size="small" effect="dark" style="margin-left: 6px">已逾期</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="等级"><el-tag :type="levelType(h.level)" size="small" effect="plain">{{ h.level_text }}</el-tag></el-descriptions-item>
          <el-descriptions-item label="位置">{{ h.location || '—' }}</el-descriptions-item>
          <el-descriptions-item label="上报人">{{ h.reporter_name || h.created_by }}</el-descriptions-item>
          <el-descriptions-item label="整改责任人">{{ h.rectifier_name || (h.rectifier_id ?? '未指派') }}</el-descriptions-item>
          <el-descriptions-item label="整改期限">{{ h.rectify_deadline || '—' }}</el-descriptions-item>
          <el-descriptions-item label="上报时间" :span="2">{{ fmtDateTime(h.created_at) }}</el-descriptions-item>
          <el-descriptions-item label="描述" :span="2"><span style="white-space: pre-wrap">{{ h.description || '—' }}</span></el-descriptions-item>
          <el-descriptions-item v-if="h.rectify_measure" label="整改措施" :span="2"><span style="white-space: pre-wrap">{{ h.rectify_measure }}</span></el-descriptions-item>
          <el-descriptions-item v-if="h.review_result" label="复查意见" :span="2">
            {{ h.review_result === 'pass' ? '通过' : '不通过' }}<span v-if="h.review_comment">：{{ h.review_comment }}</span>
            <span class="hs-muted">（{{ h.reviewer_name }} · {{ fmtDateTime(h.reviewed_at) }}）</span>
          </el-descriptions-item>
        </el-descriptions>

        <el-card v-if="canRectify" shadow="never" style="margin-top: 14px">
          <template #header>提交整改</template>
          <el-input v-model="measure" type="textarea" :rows="3" maxlength="2000" show-word-limit placeholder="整改措施、完成情况" />
          <div style="text-align: right; margin-top: 10px">
            <el-button type="primary" :loading="submitting" @click="rectify">提交整改</el-button>
          </div>
        </el-card>

        <el-card v-if="canReview" shadow="never" style="margin-top: 14px">
          <template #header>复查</template>
          <el-input v-model="reviewComment" type="textarea" :rows="2" maxlength="2000" placeholder="复查意见（不通过时必填）" />
          <div style="text-align: right; margin-top: 10px; display: flex; gap: 8px; justify-content: flex-end">
            <el-button type="danger" plain :loading="submitting" @click="review('reject')">不通过，退回整改</el-button>
            <el-button type="success" :loading="submitting" @click="review('pass')">通过并闭环</el-button>
          </div>
        </el-card>

        <h4 style="margin: 18px 0 8px">处理记录</h4>
        <el-timeline>
          <el-timeline-item v-for="l in h.logs ?? []" :key="l.id" :timestamp="fmtDateTime(l.created_at)" placement="top" :type="l.action === 'review_pass' ? 'success' : l.action === 'review_reject' ? 'danger' : 'primary'">
            <b>{{ LOG_ACTIONS[l.action] }}</b> · {{ l.user_name || l.user_id }}
            <div v-if="l.comment" class="hs-muted" style="white-space: pre-wrap">{{ l.comment }}</div>
          </el-timeline-item>
        </el-timeline>
      </template>
    </div>
  </el-drawer>
</template>
