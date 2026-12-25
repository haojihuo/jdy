<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElInput, ElMessage } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import { fixApprover } from '@/service/api/ai-composer';
import PeoplePicker from './people-picker.vue';
import type { Person } from './mention-text';
import { closeGap, gapOf } from './mention-store';

/** 发布被「这一步没有审批人」拦下：选一个人 / 改成企业管理员审批 / 去掉这一步。改完不替用户发布 */
defineOptions({ name: 'AiStudioApproverGap' });
const props = defineProps<{ sessionId: number }>();
const emit = defineEmits<{ fixed: [] }>();

const steps = computed(() => gapOf(props.sessionId));
const step = computed(() => steps.value[0]);
const busy = ref('');
const picking = ref(false);
const query = ref('');

async function run(choice: 'person' | 'admin' | 'remove', person?: Person) {
  if (busy.value || !step.value) return;
  busy.value = choice;
  try {
    const { message } = await fixApprover(props.sessionId, step.value, choice, person);
    closeGap(props.sessionId, 1);
    picking.value = false;
    query.value = '';
    ElMessage.success(message);
    emit('fixed');
  } catch (error) {
    ElMessage.error(resolveAiError(error, '没有改成，请稍后再试'));
  } finally {
    busy.value = '';
  }
}
</script>

<template>
  <section v-if="step" class="gap" role="alert">
    <p class="gap__text">
      {{ step.where }}还没有审批人，先不能发布。<span v-if="steps.length > 1"
        >改好后还有 {{ steps.length - 1 }} 步。</span
      >
    </p>
    <div class="gap__row">
      <ElButton size="small" type="primary" :disabled="Boolean(busy)" @click="picking = !picking"
        >选一个人</ElButton
      >
      <ElButton
        size="small"
        :loading="busy === 'admin'"
        :disabled="Boolean(busy)"
        @click="run('admin')"
        >改成企业管理员审批</ElButton
      >
      <ElButton
        size="small"
        :loading="busy === 'remove'"
        :disabled="Boolean(busy) || !step.options[2]?.enabled"
        @click="run('remove')"
        >去掉这一步</ElButton
      >
      <ElButton size="small" text @click="closeGap(sessionId)">先不管</ElButton>
    </div>
    <p v-if="step.options[2]?.reason" class="gap__why">不能去掉：{{ step.options[2].reason }}</p>
    <div v-if="picking" class="gap__people">
      <ElInput v-model="query" size="small" placeholder="搜姓名" clearable />
      <PeoplePicker :query="query.trim()" @pick="run('person', $event)" />
    </div>
  </section>
</template>

<style scoped lang="scss">
.gap {
  margin-bottom: 8px;
  padding: 10px 12px;
  border: 1px solid var(--el-color-warning-light-5);
  border-radius: 8px;
  background: var(--el-color-warning-light-9);
  font-size: 13px;
}

.gap__text,
.gap__why {
  margin: 0;
  color: var(--el-text-color-primary);
  line-height: 1.6;
}

.gap__why {
  margin-top: 6px;
  color: var(--el-text-color-regular);
  font-size: 12px;
}

.gap__row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 8px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.gap__people {
  margin-top: 8px;
  padding: 8px;
  border-radius: 6px;
  background: var(--el-bg-color);
}
</style>
