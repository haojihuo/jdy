import { onBeforeUnmount, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type OpsSnapshot,
  fetchOpsConfigStatus,
  opsConfigErrorMessage,
  requestOpsConfigProbe,
} from '@/service/api/ops-config';
import { probeArrived } from './ops-config-view';

/** 平台后台 W4：加载快照 +「立即探测」（写触发文件后每 5 秒轮询，最多 150 秒） */
export function useOpsConfig() {
  const snapshot = ref<OpsSnapshot | null>(null);
  const loading = ref(false);
  const error = ref('');
  const probing = ref(false);
  let timer: ReturnType<typeof setTimeout> | null = null;

  async function load(silent = false) {
    if (!silent) loading.value = true;
    error.value = '';
    try {
      snapshot.value = await fetchOpsConfigStatus();
    } catch (e) {
      error.value = opsConfigErrorMessage(e);
    } finally {
      loading.value = false;
    }
  }

  function stopPolling() {
    if (timer) clearTimeout(timer);
    timer = null;
  }

  async function probe() {
    if (probing.value) return;
    probing.value = true;
    try {
      const r = await requestOpsConfigProbe();
      ElMessage.info(r.state === 'pending' ? '上一次探测还在排队，稍等' : '已提交探测，约 1–2 分钟出结果');
      const since = r.requested_at;
      const deadline = Date.now() + 150 * 1000;
      const tick = async () => {
        await load(true);
        if (probeArrived(snapshot.value, since)) {
          probing.value = false;
          ElMessage.success('探测完成，已刷新');
          return;
        }
        if (Date.now() > deadline) {
          probing.value = false;
          ElMessage.warning('探测还没出结果：检查服务器 /etc/cron.d/jdy2-config-status 是否在跑');
          return;
        }
        timer = setTimeout(tick, 5000);
      };
      timer = setTimeout(tick, 5000);
    } catch (e) {
      probing.value = false;
      ElMessage.error(opsConfigErrorMessage(e, '探测失败'));
    }
  }

  onBeforeUnmount(stopPolling);

  return { snapshot, loading, error, probing, load, probe };
}
