import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import {
  type CompanySubscriptionMeDto,
  type CompanySubscriptionStatus,
  fetchMyCompanySubscription,
} from '@/service/api/company-subscription';
import { SetupStoreId } from '@/enum';

function emptySnapshot(): CompanySubscriptionMeDto {
  return {
    company_id: 0,
    plan_id: null,
    plan_code: null,
    plan_name: null,
    status: null,
    expires_at: null,
    grace_ends_at: null,
    remaining_days: null,
    readonly: false,
    is_platform: false,
  };
}

export const useSubscriptionStore = defineStore(SetupStoreId.Subscription, () => {
  const snapshot = ref<CompanySubscriptionMeDto>(emptySnapshot());
  const loaded = ref(false);
  const loading = ref(false);
  const dialogVisible = ref(false);
  /** Session-level: user closed the notice dialog once. */
  const dialogDismissed = ref(false);
  let inflight: Promise<CompanySubscriptionMeDto | null> | null = null;

  const readonly = computed(() => Boolean(snapshot.value.readonly));
  const status = computed<CompanySubscriptionStatus | null>(() => snapshot.value.status);
  const isGrace = computed(() => status.value === 'grace');
  const needsNotice = computed(() => readonly.value || isGrace.value);
  const planName = computed(() => snapshot.value.plan_name);
  const expiresAt = computed(() => snapshot.value.expires_at);
  const graceEndsAt = computed(() => snapshot.value.grace_ends_at);
  const remainingDays = computed(() => snapshot.value.remaining_days);

  function reset() {
    snapshot.value = emptySnapshot();
    loaded.value = false;
    loading.value = false;
    dialogVisible.value = false;
    dialogDismissed.value = false;
    inflight = null;
  }

  function openNoticeDialog() {
    if (!needsNotice.value) return;
    dialogVisible.value = true;
  }

  /** @deprecated use openNoticeDialog */
  function openExpiredDialog() {
    openNoticeDialog();
  }

  function closeNoticeDialog() {
    dialogVisible.value = false;
    dialogDismissed.value = true;
  }

  /** @deprecated use closeNoticeDialog */
  function closeExpiredDialog() {
    closeNoticeDialog();
  }

  async function refresh(options?: { force?: boolean }): Promise<CompanySubscriptionMeDto | null> {
    if (!options?.force && inflight) {
      return inflight;
    }

    loading.value = true;
    inflight = (async () => {
      try {
        const next = await fetchMyCompanySubscription();
        snapshot.value = next;
        loaded.value = true;
        const shouldNotice = Boolean(next.readonly) || next.status === 'grace';
        if (shouldNotice && !dialogDismissed.value) {
          dialogVisible.value = true;
        }
        return next;
      } catch {
        // Fail-open on the UI: keep previous / empty snapshot writable.
        loaded.value = true;
        return null;
      } finally {
        loading.value = false;
        inflight = null;
      }
    })();

    return inflight;
  }

  return {
    snapshot,
    loaded,
    loading,
    dialogVisible,
    dialogDismissed,
    readonly,
    status,
    isGrace,
    needsNotice,
    planName,
    expiresAt,
    graceEndsAt,
    remainingDays,
    reset,
    refresh,
    openNoticeDialog,
    closeNoticeDialog,
    openExpiredDialog,
    closeExpiredDialog,
  };
});
