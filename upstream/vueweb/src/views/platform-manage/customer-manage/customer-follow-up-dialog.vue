<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  fetchPlatformCustomerFollowUp,
  savePlatformCustomerFollowUp,
} from '@/service/api/platform-customers';
import {
  MemberPickerCancelledError,
  openMemberPicker,
} from '@/features/member-picker/composables/use-member-picker';
import type { PickerMember } from '@/features/member-picker/types';
import MemberPicker from '@/features/member-picker/index.vue';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const emit = defineEmits<{
  success: [];
}>();

const visible = defineModel<boolean>({ required: true });

/** UI copy via unicode escapes to avoid source-file encoding corruption */
const UI = {
  title: '\u5BA2\u6237\u8DDF\u8FDB',
  portrait: '\u5BA2\u6237\u753B\u50CF',
  portraitPlaceholder:
    '\u8BF7\u8F93\u5165\u5BA2\u6237\u753B\u50CF\uFF0C\u5982\u884C\u4E1A\u7279\u5F81\u3001\u5408\u4F5C\u610F\u5411\u3001\u5173\u6CE8\u70B9\u7B49',
  followers: '\u8DDF\u8FDB\u4EBA',
  pickBtn: '\u9009\u62E9\u4EBA\u5458',
  pickTitle: '\u9009\u62E9\u8DDF\u8FDB\u4EBA',
  pickEmpty: '\u672A\u9009\u62E9\u8DDF\u8FDB\u4EBA\uFF0C\u6700\u591A 100 \u4EBA',
  tooMany: '\u8DDF\u8FDB\u4EBA\u6700\u591A\u9009\u62E9 100 \u4EBA',
  pickOpenFailed: '\u6253\u5F00\u9009\u4EBA\u5931\u8D25',
  missingCompany: '\u672A\u9009\u4E2D\u5BA2\u6237',
  loadFailed: '\u52A0\u8F7D\u5BA2\u6237\u8DDF\u8FDB\u5931\u8D25',
  saveOk: '\u5BA2\u6237\u8DDF\u8FDB\u5DF2\u4FDD\u5B58',
  cancel: '\u53D6\u6D88',
  confirm: '\u786E\u5B9A',
} as const;

const FOLLOWER_LIMIT = 100;

const loading = ref(false);
const submitting = ref(false);
const portrait = ref('');
const followers = ref<Array<{ id: string; name: string }>>([]);
const followerCountText = computed(
  () => `\u5DF2\u9009 ${followers.value.length}/${FOLLOWER_LIMIT}`,
);

async function loadFollowUp() {
  const companyId = props.item?.company_id;
  if (!companyId) {
    portrait.value = '';
    followers.value = [];
    return;
  }

  loading.value = true;
  try {
    const data = await fetchPlatformCustomerFollowUp(companyId);
    portrait.value = data.customer_portrait || '';
    followers.value = Array.isArray(data.followers)
      ? data.followers.map((f) => ({ id: String(f.id), name: f.name }))
      : [];
  } catch (error) {
    // Fallback to list-row snapshot if detail API fails
    portrait.value = props.item?.customer_portrait || '';
    followers.value = Array.isArray(props.item?.followers)
      ? props.item.followers.map((f) => ({ id: String(f.id), name: f.name }))
      : [];
    ElMessage.error(extractPlatformCustomerErrorMessage(error) || UI.loadFailed);
  } finally {
    loading.value = false;
  }
}

async function pickFollowers() {
  try {
    const result = await openMemberPicker({
      title: UI.pickTitle,
      maxSelection: FOLLOWER_LIMIT,
      selectedIds: followers.value.map((f) => f.id),
      selectedMembers: followers.value.map(
        (f) =>
          ({
            id: f.id,
            name: f.name,
            jobNo: '',
            department: '',
            orgId: '',
            permissionRole: 'employee',
            status: 'normal',
          }) satisfies PickerMember,
      ),
    });
    followers.value = result.members.map((m) => ({ id: m.id, name: m.name }));
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    ElMessage.error(UI.pickOpenFailed);
  }
}

function removeFollower(id: string) {
  followers.value = followers.value.filter((f) => f.id !== id);
}

async function handleConfirm() {
  const companyId = props.item?.company_id;
  if (!companyId) {
    ElMessage.warning(UI.missingCompany);
    return;
  }
  if (followers.value.length > FOLLOWER_LIMIT) {
    ElMessage.warning(UI.tooMany);
    return;
  }

  submitting.value = true;
  try {
    await savePlatformCustomerFollowUp(companyId, {
      customer_portrait: portrait.value.trim(),
      followers: followers.value.map((f) => ({ id: f.id, name: f.name })),
    });
    ElMessage.success(UI.saveOk);
    visible.value = false;
    emit('success');
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    loadFollowUp();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="640px"
    top="10vh"
    :show-fullscreen="false"
    class="customer-follow-up-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div v-loading="loading" class="customer-dialog__body">
      <div class="customer-dialog__grid">
        <div class="customer-dialog__field customer-dialog__field--full">
          <label class="customer-dialog__label">{{ UI.portrait }}</label>
          <ElInput
            v-model="portrait"
            class="customer-dialog__textarea"
            type="textarea"
            :rows="4"
            maxlength="500"
            show-word-limit
            :disabled="loading || submitting"
            :placeholder="UI.portraitPlaceholder"
          />
        </div>

        <div class="customer-dialog__field customer-dialog__field--full">
          <label class="customer-dialog__label">{{ UI.followers }}</label>
          <div class="follow-picker">
            <div class="follow-picker__head">
              <button
                class="follow-picker__btn"
                type="button"
                :disabled="loading || submitting"
                @click="pickFollowers"
              >
                {{ UI.pickBtn }}
              </button>
              <span class="follow-picker__count">{{ followerCountText }}</span>
            </div>
            <div class="follow-picker__tags">
              <ElTag
                v-for="person in followers"
                :key="person.id"
                closable
                class="follow-picker__tag"
                @close="removeFollower(person.id)"
              >
                {{ person.name }}
              </ElTag>
              <span v-if="!followers.length" class="follow-picker__empty">
                {{ UI.pickEmpty }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--ghost"
          type="button"
          :disabled="submitting"
          @click="visible = false"
        >
          {{ UI.cancel }}
        </button>
        <button
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          :disabled="loading || submitting"
          @click="handleConfirm"
        >
          {{ UI.confirm }}
        </button>
      </div>
    </template>
  </StandardDialog>

  <!-- Unified member picker: uses current logged-in company's org members. Must be mounted for openMemberPicker to render. -->
  <MemberPicker />
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';

.follow-picker {
  display: flex;
  flex-direction: column;
  gap: 10px;
  width: 100%;
}

.follow-picker__head {
  display: flex;
  align-items: center;
  gap: 10px;
}

.follow-picker__count {
  color: #8a92a4;
  font-size: 13px;
}

.follow-picker__btn {
  align-self: flex-start;
  height: 32px;
  padding: 0 14px;
  border: 1px solid #dfe5ef;
  border-radius: 4px;
  background: #fff;
  color: #2f3542;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.follow-picker__btn:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.follow-picker__btn:hover:not(:disabled) {
  border-color: rgb(var(--primary-color));
  color: rgb(var(--primary-color));
}

.follow-picker__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  min-height: 32px;
  align-items: center;
}

.follow-picker__tag {
  margin: 0;
}

.follow-picker__empty {
  color: #8a92a4;
  font-size: 13px;
}
</style>
