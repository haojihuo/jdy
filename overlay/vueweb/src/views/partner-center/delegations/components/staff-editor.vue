<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElOption, ElSelect, ElTable, ElTableColumn } from 'element-plus';
import { fetchStaffCandidates } from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import { PARTNER_STAFF_ROLES, STAFF_ROLE_LABEL } from '@/components/delegation/delegation-dict';

/**
 * 指派委托成员（P5 §5.3）：从本伙伴「委托成员」里选人，每人一个委托内角色。
 * 候选人由后端给（只含本企业被分配了委托成员角色的员工；席位上限 p_delegation_staff 由后端校验）。
 */
defineOptions({ name: 'DelegationStaffEditor' });

type Row = { user_id: number; role: Api.PartnerDelegation.StaffRole };

const props = defineProps<{ modelValue: Row[]; maxStaff?: number | null; hasBuild: boolean; hasData: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [v: Row[]] }>();
const { handlePartnerError } = usePartnerError();

const candidates = ref<Api.PartnerDelegation.StaffCandidate[]>([]);
const loading = ref(false);
const pick = ref<number | null>(null);

const roles = computed(() =>
  PARTNER_STAFF_ROLES.filter((r) => (r === 'builder' ? props.hasBuild : r === 'data_operator' ? props.hasData : true)),
);
const available = computed(() => candidates.value.filter((c) => !props.modelValue.some((r) => r.user_id === c.user_id)));
const full = computed(() => Boolean(props.maxStaff && props.modelValue.length >= props.maxStaff));

function nameOf(uid: number) {
  const c = candidates.value.find((x) => x.user_id === uid);
  return c ? `${c.name}${c.mobile_tail ? `（尾号 ${c.mobile_tail}）` : ''}` : `#${uid}`;
}

function add() {
  if (!pick.value) return;
  const defaultRole: Api.PartnerDelegation.StaffRole = props.modelValue.length === 0 ? 'lead' : props.hasData && !props.hasBuild ? 'data_operator' : 'builder';
  emit('update:modelValue', [...props.modelValue, { user_id: pick.value, role: defaultRole }]);
  pick.value = null;
}

function setRole(uid: number, role: Api.PartnerDelegation.StaffRole) {
  emit('update:modelValue', props.modelValue.map((r) => (r.user_id === uid ? { ...r, role } : r)));
}

function remove(uid: number) {
  emit('update:modelValue', props.modelValue.filter((r) => r.user_id !== uid));
}

onMounted(async () => {
  loading.value = true;
  try {
    candidates.value = await fetchStaffCandidates();
  } catch (e) {
    handlePartnerError(e, '可指派的成员加载失败');
  } finally {
    loading.value = false;
  }
});
</script>

<template>
  <div>
    <div class="mb-8px flex items-center gap-8px">
      <ElSelect v-model="pick" filterable :loading="loading" placeholder="选择委托成员" class="w-260px" :disabled="full">
        <ElOption v-for="c in available" :key="c.user_id" :label="`${c.name}${c.mobile_tail ? `（尾号 ${c.mobile_tail}）` : ''}`" :value="c.user_id" />
      </ElSelect>
      <ElButton :disabled="!pick || full" @click="add">添加</ElButton>
      <span class="text-12px text-#909399">
        <template v-if="maxStaff">企业限定最多 {{ maxStaff }} 人。</template>候选人来自「团队成员」里的委托成员。
      </span>
    </div>
    <ElTable :data="modelValue" size="small" border empty-text="还没有指派成员（至少需要一位负责人）">
      <ElTableColumn label="成员" min-width="180">
        <template #default="{ row }">{{ nameOf(row.user_id) }}</template>
      </ElTableColumn>
      <ElTableColumn label="委托内角色" width="200">
        <template #default="{ row }">
          <ElSelect :model-value="row.role" size="small" @update:model-value="(v: Api.PartnerDelegation.StaffRole) => setRole(row.user_id, v)">
            <ElOption v-for="r in roles" :key="r" :label="STAFF_ROLE_LABEL[r]" :value="r" />
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn label="" width="70">
        <template #default="{ row }">
          <ElButton link type="danger" size="small" @click="remove(row.user_id)">移除</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>
