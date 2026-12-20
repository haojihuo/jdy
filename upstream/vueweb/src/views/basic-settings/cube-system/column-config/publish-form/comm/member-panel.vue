<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { ArrowDown, ArrowUp, Close, User } from '@element-plus/icons-vue';
import publishMemberEmptyImage from '@/assets/svg-icon/publish-member-empty.svg';
import {
  MEMBER_ROLE_LABEL,
  MemberPickerCancelledError,
  type PickerMember,
  useMemberPicker,
} from '@/features/member-picker';
import type { MemberPickerContext, PublishMemberScope } from '../types';

defineOptions({ name: 'PublishFormMemberPanel' });

const props = withDefaults(
  defineProps<{
    memberScope: PublishMemberScope;
    members: PickerMember[];
    savedCustomMembers?: PickerMember[];
    accessMembers?: PickerMember[];
    accessMembersLoading?: boolean;
    pickerContext?: MemberPickerContext;
    pickerTitle?: string;
  }>(),
  {
    accessMembers: () => [],
    savedCustomMembers: () => [],
    accessMembersLoading: false,
    pickerTitle: '添加权限成员',
  },
);

const emit = defineEmits<{
  'update:memberPermission': [{ memberScope: PublishMemberScope; members: PickerMember[] }];
}>();

const { open: openMemberPicker } = useMemberPicker();

const MEMBER_CARD_PREVIEW_LIMIT = 5;

const memberCardsExpanded = ref(false);
const allMemberCardsExpanded = ref(false);

/** 接口载入时的自定义成员快照；Tab 切回「设置成员」时恢复，丢弃未保存编辑 */
const savedMembersBaseline = ref<PickerMember[]>([]);

watch(
  () => props.savedCustomMembers,
  (members) => {
    savedMembersBaseline.value = members.map((member) => ({ ...member }));
  },
  { immediate: true, deep: true },
);

const isAllMembersScope = computed(() => props.memberScope === 'all');

const memberScopeUi = computed({
  get: () => props.memberScope,
  set: (value: PublishMemberScope) => handleMemberScopeChange(value),
});

const pickerParams = computed(() => ({
  scene: props.pickerContext?.scene ?? 'form-publish',
  systemId: props.pickerContext?.systemId ?? 0,
  columnId: props.pickerContext?.columnId ?? 0,
  formId: props.pickerContext?.nodeId ?? '',
}));

function emitMemberPermission(memberScope: PublishMemberScope, members: PickerMember[]) {
  emit('update:memberPermission', { memberScope, members });
}

async function handlePickMembers() {
  const pool = props.accessMembers;
  if (props.accessMembersLoading) {
    ElMessage.warning('系统授权成员加载中，请稍后再试');
    return;
  }
  if (!pool.length) {
    ElMessage.warning('该系统尚未配置权限成员，请先在系统管理中添加');
    return;
  }

  const allowedMemberIds = pool.map((member) => member.id);
  const isAllScope = props.memberScope === 'all';
  const selectedIds = isAllScope ? allowedMemberIds : props.members.map((member) => member.id);
  const selectedMembers = isAllScope ? pool : props.members;

  try {
    const { members } = await openMemberPicker({
      title: props.pickerTitle,
      selectedIds,
      selectedMembers,
      allowedMemberIds,
      scopeMembers: pool,
      blockFrozenSelection: true,
      params: pickerParams.value,
    });

    const isFullSelection = members.length > 0 && members.length === pool.length;
    if (isFullSelection) {
      emitMemberPermission('all', []);
      return;
    }

    emitMemberPermission('custom', members);
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    throw error;
  }
}

function handleMemberScopeChange(value: PublishMemberScope) {
  memberCardsExpanded.value = false;
  allMemberCardsExpanded.value = false;
  if (value === 'all') {
    emitMemberPermission('all', []);
    return;
  }
  emitMemberPermission(
    'custom',
    savedMembersBaseline.value.map((member) => ({ ...member })),
  );
}

function memberRoleLabel(member: PickerMember): string {
  const role = MEMBER_ROLE_LABEL[member.permissionRole];
  return member.status === 'frozen' ? `${role} / 冻结` : role;
}

function removeMember(memberId: string) {
  emitMemberPermission(
    'custom',
    props.members.filter((member) => member.id !== memberId),
  );
}

function toggleMemberCardsExpanded() {
  memberCardsExpanded.value = !memberCardsExpanded.value;
}

function toggleAllMemberCardsExpanded() {
  allMemberCardsExpanded.value = !allMemberCardsExpanded.value;
}

const visibleMemberCards = computed(() => {
  if (memberCardsExpanded.value) return props.members;
  return props.members.slice(0, MEMBER_CARD_PREVIEW_LIMIT);
});

const hiddenMemberCardCount = computed(() =>
  Math.max(0, props.members.length - MEMBER_CARD_PREVIEW_LIMIT),
);

const showMemberExpandCard = computed(
  () => !memberCardsExpanded.value && hiddenMemberCardCount.value > 0,
);

const showMemberCollapseCard = computed(
  () => memberCardsExpanded.value && props.members.length > MEMBER_CARD_PREVIEW_LIMIT,
);

const visibleAllMemberCards = computed(() => {
  if (allMemberCardsExpanded.value) return props.accessMembers;
  return props.accessMembers.slice(0, MEMBER_CARD_PREVIEW_LIMIT);
});

const hiddenAllMemberCardCount = computed(() =>
  Math.max(0, props.accessMembers.length - MEMBER_CARD_PREVIEW_LIMIT),
);

const showAllMemberExpandCard = computed(
  () => !allMemberCardsExpanded.value && hiddenAllMemberCardCount.value > 0,
);

const showAllMemberCollapseCard = computed(
  () => allMemberCardsExpanded.value && props.accessMembers.length > MEMBER_CARD_PREVIEW_LIMIT,
);

watch(
  () => props.members.length,
  () => {
    memberCardsExpanded.value = false;
  },
);

watch(
  () => props.accessMembers.length,
  () => {
    allMemberCardsExpanded.value = false;
  },
);
</script>

<template>
  <div class="publish-member-panel">
    <ElRadioGroup v-model="memberScopeUi" class="publish-member-panel__radio-group">
      <ElRadioButton value="all">全部成员</ElRadioButton>
      <ElRadioButton value="custom">设置成员</ElRadioButton>
    </ElRadioGroup>

    <template v-if="isAllMembersScope">
      <div class="publish-member-panel__cards-panel">
        <ElSkeleton v-if="accessMembersLoading" animated :rows="2" />

        <template v-else-if="accessMembers.length">
          <div class="publish-member-panel__cards-toolbar">
            <p class="publish-member-panel__cards-title">
              共
              <strong>{{ accessMembers.length }}</strong>
              人
            </p>
          </div>

          <div class="publish-member-panel__card-grid">
            <article
              v-for="member in visibleAllMemberCards"
              :key="member.id"
              class="publish-member-panel__card publish-member-panel__card--readonly"
            >
              <div class="publish-member-panel__card-avatar" aria-hidden="true">
                <ElIcon><User /></ElIcon>
              </div>
              <div class="publish-member-panel__card-info">
                <p class="publish-member-panel__card-name">{{ member.name }}</p>
                <p
                  class="publish-member-panel__card-role"
                  :class="`publish-member-panel__card-role--${member.permissionRole}`"
                >
                  {{ memberRoleLabel(member) }}
                </p>
              </div>
            </article>

            <button
              v-if="showAllMemberExpandCard"
              type="button"
              class="publish-member-panel__card publish-member-panel__card--expand"
              @click="toggleAllMemberCardsExpanded"
            >
              <span class="publish-member-panel__card-expand-text">
                +{{ hiddenAllMemberCardCount }}人 展开
              </span>
              <ElIcon><ArrowDown /></ElIcon>
            </button>

            <button
              v-if="showAllMemberCollapseCard"
              type="button"
              class="publish-member-panel__card publish-member-panel__card--expand"
              @click="toggleAllMemberCardsExpanded"
            >
              <span class="publish-member-panel__card-expand-text">收起</span>
              <ElIcon><ArrowUp /></ElIcon>
            </button>
          </div>
        </template>

        <div v-else-if="!accessMembersLoading" class="publish-member-panel__empty-state">
          <img
            :src="publishMemberEmptyImage"
            alt=""
            class="publish-member-panel__empty-image"
            aria-hidden="true"
          />
          <p class="publish-member-panel__empty-title">暂无系统授权成员</p>
          <p class="publish-member-panel__empty-desc">请先在系统管理中添加</p>
        </div>
      </div>
    </template>

    <template v-else>
      <div v-if="members.length" class="publish-member-panel__cards-panel">
        <div class="publish-member-panel__cards-toolbar">
          <p class="publish-member-panel__cards-title">
            已选择
            <strong>{{ members.length }}</strong>
            人
          </p>
          <ElButton link type="primary" @click="handlePickMembers">调整成员</ElButton>
        </div>

        <div class="publish-member-panel__card-grid">
          <article
            v-for="member in visibleMemberCards"
            :key="member.id"
            class="publish-member-panel__card"
          >
            <button
              type="button"
              class="publish-member-panel__card-remove"
              aria-label="移除成员"
              @click="removeMember(member.id)"
            >
              <ElIcon><Close /></ElIcon>
            </button>
            <div class="publish-member-panel__card-avatar" aria-hidden="true">
              <ElIcon><User /></ElIcon>
            </div>
            <div class="publish-member-panel__card-info">
              <p class="publish-member-panel__card-name">{{ member.name }}</p>
              <p
                class="publish-member-panel__card-role"
                :class="`publish-member-panel__card-role--${member.permissionRole}`"
              >
                {{ memberRoleLabel(member) }}
              </p>
            </div>
          </article>

          <button
            v-if="showMemberExpandCard"
            type="button"
            class="publish-member-panel__card publish-member-panel__card--expand"
            @click="toggleMemberCardsExpanded"
          >
            <span class="publish-member-panel__card-expand-text">
              +{{ hiddenMemberCardCount }}人 展开
            </span>
            <ElIcon><ArrowDown /></ElIcon>
          </button>

          <button
            v-if="showMemberCollapseCard"
            type="button"
            class="publish-member-panel__card publish-member-panel__card--expand"
            @click="toggleMemberCardsExpanded"
          >
            <span class="publish-member-panel__card-expand-text">收起</span>
            <ElIcon><ArrowUp /></ElIcon>
          </button>
        </div>
      </div>

      <div v-else class="publish-member-panel__cards-panel">
        <div
          class="publish-member-panel__empty-state"
          :class="{ 'is-clickable': accessMembers.length > 0 }"
          :role="accessMembers.length > 0 ? 'button' : undefined"
          :tabindex="accessMembers.length > 0 ? 0 : undefined"
          @click="accessMembers.length > 0 && handlePickMembers()"
          @keydown.enter.prevent="accessMembers.length > 0 && handlePickMembers()"
          @keydown.space.prevent="accessMembers.length > 0 && handlePickMembers()"
        >
          <img
            :src="publishMemberEmptyImage"
            alt=""
            class="publish-member-panel__empty-image"
            aria-hidden="true"
          />
          <p class="publish-member-panel__empty-title">
            {{ accessMembers.length > 0 ? '点击选择权限成员' : '暂无系统授权成员' }}
          </p>
          <p class="publish-member-panel__empty-desc">
            {{ accessMembers.length > 0 ? '从系统已授权人员中选择' : '请先在系统管理中添加' }}
          </p>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.publish-member-panel {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.publish-member-panel__radio-group {
  :deep(.el-radio-button__inner) {
    min-width: 132px;
    padding: 8px 16px;
    font-size: 13px;
  }
}

.publish-member-panel__cards-panel {
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}

.publish-member-panel__cards-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.publish-member-panel__cards-title {
  margin: 0;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 20px;

  strong {
    color: var(--el-text-color-primary);
    font-weight: 600;
  }
}

.publish-member-panel__card-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.publish-member-panel__card {
  position: relative;
  display: flex;
  align-items: center;
  gap: 10px;
  width: 148px;
  min-height: 56px;
  padding: 10px 24px 10px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}

.publish-member-panel__card--readonly {
  padding-right: 10px;
}

.publish-member-panel__card-remove {
  position: absolute;
  top: 6px;
  right: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 18px;
  height: 18px;
  padding: 0;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: var(--el-text-color-placeholder);
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
  }
}

.publish-member-panel__card-avatar {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 50%;
  background: var(--el-fill-color-blank);
  color: var(--el-color-primary);
  font-size: 16px;
}

.publish-member-panel__card-info {
  flex: 1;
  min-width: 0;
}

.publish-member-panel__card-name {
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 600;
  line-height: 1.3;
}

.publish-member-panel__card-role {
  display: inline-block;
  max-width: 100%;
  margin: 4px 0 0;
  padding: 1px 6px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 500;
  line-height: 18px;
}

.publish-member-panel__card-role--superAdmin {
  background: #fef3c7;
  color: #b45309;
}

.publish-member-panel__card-role--admin {
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}

.publish-member-panel__card-role--employee {
  background: #eef2f7;
  color: #64748b;
}

.publish-member-panel__card--expand {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  width: 108px;
  min-height: 56px;
  padding: 10px;
  border-style: dashed;
  background: var(--el-fill-color-blank);
  color: var(--el-text-color-secondary);
  cursor: pointer;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    color: var(--el-color-primary);
  }
}

.publish-member-panel__card-expand-text {
  font-size: 12px;
  font-weight: 500;
  line-height: 1.3;
}

.publish-member-panel__empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  padding: 24px 16px;
  text-align: center;

  &.is-clickable {
    cursor: pointer;
    border-radius: 8px;

    &:hover,
    &:focus-visible {
      background: var(--el-fill-color-blank);
      outline: none;
    }
  }
}

.publish-member-panel__empty-image {
  display: block;
  width: 100px;
  height: 80px;
  object-fit: contain;
  opacity: 0.92;
}

.publish-member-panel__empty-title {
  margin: 0;
  color: var(--el-text-color-primary);
  font-size: 14px;
  font-weight: 500;
  line-height: 1.4;
}

.publish-member-panel__empty-desc {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}
</style>
