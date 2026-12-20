import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import type { Ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import axios from 'axios';
import { handleHttpUnauthorized, isSessionExpiredHttpError } from '@/service/request/shared';
import {
  type LoadedFlowEdgeRow,
  type LoadedFlowNodeRow,
  useFlowDesignerStore,
} from '../stores/flowDesigner';
import { isSupportedFlowNodeType, unsupportedFlowNodeMessage } from '../types/flow';
import { http } from '../api/http';
import {
  DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK,
  extractDataFactoryErrorMessage,
  fetchFlowQuota,
  isDataFactoryQuotaExceededError,
} from '../api/flow';
import { DATA_FACTORY_DESIGNER_ROUTE, DATA_FACTORY_LIST_ROUTE } from '../constants/navigation';

export function useDesignerPersist(opts: {
  resolveAppId: () => number;
  zoom: Ref<number>;
  pan: Ref<{ x: number; y: number }>;
  MIN_ZOOM: number;
  MAX_ZOOM: number;
  RESTORED_VIEW_ZOOM_MAX: number;
  fitView: (options?: { maxZoom?: number; padding?: number; centerYRatio?: number }) => void;
  selectedEdgeId: Ref<string | null>;
  hoveredEdgeId: Ref<string | null>;
  flushInspectorToNodeConfigs: () => string | null;
  validateFlowForPublish: () => { ok: boolean; errors: string[]; highlightIds: Set<string> };
  clearFlowEditorCaches: () => void;
}) {
  const route = useRoute();
  const router = useRouter();
  const store = useFlowDesignerStore();
  /** 已落库的数据流 id（来自保存接口或列表「编辑」进入时的 query.flowId） */
  const savedFlowId = ref<number | null>(null);
  const saveLoading = ref(false);
  const saveMessage = ref('');
  const publishLoading = ref(false);
  /** 0 未发布 1 已发布（与后端 df_flows.publish_status 一致） */
  const flowPublishStatus = ref(0);
  const flowPublishVersion = ref(0);
  const flowPublishedAtIso = ref<string | null>(null);
  function goBackToList(): void {
    router.push({ name: DATA_FACTORY_LIST_ROUTE });
  }
  const flowDetailLoading = ref(false);
  const flowDetailError = ref('');
  /** New-flow URL (no flowId): block canvas until GET /flows/quota says can_create. */
  const createQuotaChecking = ref(false);
  const createQuotaBlocked = ref(false);
  const createQuotaMessage = ref('');
  let quotaCheckSeq = 0;
  /** 详情加载序号：过期 GET 禁止写回 store，避免 A 卡片串到 B */
  let loadSeq = 0;
  function showDesignerMessage(
    message: string,
    type: 'success' | 'error' | 'warning' = 'success',
  ): void {
    if (message) ElMessage({ message, type });
  }

  function resetEditorSession(): void {
    opts.clearFlowEditorCaches();
    store.resetToNewFlow();
    opts.selectedEdgeId.value = null;
    opts.hoveredEdgeId.value = null;
    flowPublishStatus.value = 0;
    flowPublishVersion.value = 0;
    flowPublishedAtIso.value = null;
    opts.zoom.value = 1;
    opts.pan.value = { x: 80, y: 70 };
  }

  onUnmounted(() => {
    loadSeq += 1;
    quotaCheckSeq += 1;
    resetEditorSession();
  });

  async function refreshCreateQuotaGate(): Promise<boolean> {
    const seq = ++quotaCheckSeq;
    createQuotaChecking.value = true;
    createQuotaBlocked.value = false;
    createQuotaMessage.value = '';
    try {
      const quota = await fetchFlowQuota();
      if (seq !== quotaCheckSeq) return false;
      if (!quota.can_create) {
        createQuotaBlocked.value = true;
        createQuotaMessage.value = quota.message || DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK;
        return false;
      }
      return true;
    } catch (error) {
      if (seq !== quotaCheckSeq) return false;
      if (isSessionExpiredHttpError(error)) {
        await handleHttpUnauthorized(error);
        return false;
      }
      createQuotaBlocked.value = true;
      createQuotaMessage.value = '无法校验套餐额度，请稍后重试';
      return false;
    } finally {
      if (seq === quotaCheckSeq) {
        createQuotaChecking.value = false;
      }
    }
  }

  const routeFlowId = computed(() => {
    const r = route.query.flowId;
    if (r === undefined || r === null || String(r) === '') return null;
    const n = Number.parseInt(String(r), 10);
    return Number.isInteger(n) && n > 0 ? n : null;
  });

  async function loadFlowFromServer(fid: number): Promise<void> {
    const seq = ++loadSeq;
    flowDetailLoading.value = true;
    flowDetailError.value = '';
    resetEditorSession();
    try {
      const appId = opts.resolveAppId();
      const { data } = await http.get(`/api/v1/flows/${fid}`, {
        params: { app_id: appId },
      });
      if (seq !== loadSeq) return;
      if (!data?.ok || !data?.data) {
        flowDetailError.value = typeof data?.message === 'string' ? data.message : '加载工作流失败';
        resetEditorSession();
        savedFlowId.value = null;
        return;
      }
      const d = data.data as {
        flow_id?: number;
        flow_name?: string;
        canvas_json?: { zoom?: number; pan?: { x?: number; y?: number } } | null;
        nodes?: LoadedFlowNodeRow[];
        edges?: LoadedFlowEdgeRow[];
        publish_status?: number;
        publish_version?: number;
        published_at?: string | null;
      };
      store.applyLoadedFlow({
        flow_name: String(d.flow_name ?? ''),
        nodes: Array.isArray(d.nodes) ? d.nodes : [],
        edges: Array.isArray(d.edges) ? d.edges : [],
      });
      opts.selectedEdgeId.value = null;
      opts.hoveredEdgeId.value = null;
      savedFlowId.value = typeof d.flow_id === 'number' && d.flow_id > 0 ? d.flow_id : fid;
      flowPublishStatus.value = typeof d.publish_status === 'number' ? d.publish_status : 0;
      flowPublishVersion.value = typeof d.publish_version === 'number' ? d.publish_version : 0;
      flowPublishedAtIso.value = typeof d.published_at === 'string' ? d.published_at : null;
      const cj = d.canvas_json;
      let hasValidSavedZoom = false;
      if (cj && typeof cj === 'object') {
        const rawZoom = typeof cj.zoom === 'number' ? cj.zoom : Number.NaN;
        const zoomInRange =
          Number.isFinite(rawZoom) && rawZoom >= opts.MIN_ZOOM && rawZoom <= opts.MAX_ZOOM;
        if (zoomInRange && rawZoom <= opts.RESTORED_VIEW_ZOOM_MAX) {
          opts.zoom.value = rawZoom;
          hasValidSavedZoom = true;
          if (cj.pan && typeof cj.pan.x === 'number' && typeof cj.pan.y === 'number') {
            opts.pan.value = { x: cj.pan.x, y: cj.pan.y };
          }
        }
      }
      await nextTick();
      await nextTick();
      if (seq !== loadSeq) return;
      // 无合法 zoom，或历史保存的放大比例过大（>100%）：用适配视口替代，且不高于 100%，与自动排版观感一致
      if (!hasValidSavedZoom) {
        opts.fitView({ maxZoom: 1, padding: 96, centerYRatio: 0.5 });
      }
      showDesignerMessage('工作流已从服务器加载');
    } catch (e: unknown) {
      if (isSessionExpiredHttpError(e)) {
        await handleHttpUnauthorized(e);
        return;
      }
      if (seq !== loadSeq) return;
      let msg = '加载工作流失败';
      if (axios.isAxiosError(e)) {
        const body = e.response?.data as { message?: string } | undefined;
        if (typeof body?.message === 'string' && body.message) msg = body.message;
        if (e.response?.status === 404) msg = body?.message || '数据流不存在';
      } else if (e instanceof Error) {
        msg = e.message;
      }
      flowDetailError.value = msg;
      resetEditorSession();
      savedFlowId.value = null;
    } finally {
      if (seq === loadSeq) {
        flowDetailLoading.value = false;
      }
    }
  }

  watch(
    routeFlowId,
    (fid) => {
      savedFlowId.value = fid;
      if (fid) {
        quotaCheckSeq += 1;
        createQuotaChecking.value = false;
        createQuotaBlocked.value = false;
        createQuotaMessage.value = '';
        void loadFlowFromServer(fid);
      } else {
        loadSeq += 1;
        flowDetailLoading.value = false;
        flowDetailError.value = '';
        resetEditorSession();
        void refreshCreateQuotaGate();
      }
    },
    { immediate: true },
  );
  function buildSavePayload(): Record<string, unknown> {
    const appId = opts.resolveAppId();
    const payload: Record<string, unknown> = {
      app_id: appId,
      flow_name: store.flowName,
      canvas_json: {
        zoom: opts.zoom.value,
        pan: { x: opts.pan.value.x, y: opts.pan.value.y },
      },
      nodes: store.nodes.map((n) => ({
        client_id: n.id,
        type: n.type,
        name: n.name,
        node_name: n.name,
        pos_x: n.x,
        pos_y: n.y,
        config: { ...n.config },
      })),
      edges: store.edges.map((e) => ({
        client_id: e.id,
        from_client_id: e.from,
        to_client_id: e.to,
      })),
    };
    if (savedFlowId.value !== null) {
      payload.flow_id = savedFlowId.value;
    }
    return payload;
  }

  function collectUnsupportedNodeErrors(): string[] {
    return store.nodes
      .filter((n) => !isSupportedFlowNodeType(n.type))
      .map((n) => unsupportedFlowNodeMessage(n.name, n.type));
  }

  async function ensureNewFlowQuota(): Promise<boolean> {
    if (savedFlowId.value !== null) return true;
    if (createQuotaBlocked.value || createQuotaChecking.value) {
      return false;
    }
    return refreshCreateQuotaGate();
  }

  async function onPublishFlow(): Promise<void> {
    if (!(await ensureNewFlowQuota())) return;
    const publishOutputError = opts.flushInspectorToNodeConfigs();
    if (publishOutputError) {
      showDesignerMessage(publishOutputError, 'error');
      return;
    }
    saveMessage.value = '';
    const pre = opts.validateFlowForPublish();
    if (!pre.ok) {
      showDesignerMessage(pre.errors.join('；'), 'error');
      return;
    }
    publishLoading.value = true;
    const appId = opts.resolveAppId();
    try {
      const payload = buildSavePayload();
      const { data: saveData } = await http.post('/api/v1/flows/save', payload);
      const fid = saveData?.data?.flow_id;
      if (typeof fid === 'number' && Number.isInteger(fid) && fid > 0) {
        savedFlowId.value = fid;
        await router.replace({
          name: DATA_FACTORY_DESIGNER_ROUTE,
          query: { flowId: String(fid), app_id: String(opts.resolveAppId()) },
        });
      }
      const flowId = savedFlowId.value;
      if (flowId === null || flowId < 1) {
        throw new Error('保存后仍未获得有效的数据流 ID');
      }
      const { data: pubData } = await http.post(`/api/v1/flows/${flowId}/publish`, {
        app_id: appId,
      });
      if (!pubData?.ok) {
        const msg = typeof pubData?.message === 'string' ? pubData.message : '发布失败';
        throw new Error(msg);
      }
      const pd = pubData.data as {
        publish_status?: number;
        publish_version?: number;
        published_at?: string | null;
      };
      flowPublishStatus.value = typeof pd?.publish_status === 'number' ? pd.publish_status : 1;
      flowPublishVersion.value = typeof pd?.publish_version === 'number' ? pd.publish_version : 0;
      flowPublishedAtIso.value = typeof pd?.published_at === 'string' ? pd.published_at : null;
      showDesignerMessage(typeof pubData?.message === 'string' ? pubData.message : '发布成功');
    } catch (e: unknown) {
      if (isSessionExpiredHttpError(e)) {
        await handleHttpUnauthorized(e);
        return;
      }
      let msg = extractDataFactoryErrorMessage(e, '发布失败');
      if (axios.isAxiosError(e)) {
        const body = e.response?.data as
          | { message?: string; errors?: Record<string, string[]> }
          | undefined;
        if (body?.errors?.publish?.length) {
          msg = body.errors.publish.join('；');
        } else if (body?.errors) {
          const flat = Object.values(body.errors).flat().filter(Boolean);
          if (flat.length) msg = flat.join('；');
        }
      }
      if (isDataFactoryQuotaExceededError(e) && savedFlowId.value === null) {
        createQuotaBlocked.value = true;
        createQuotaMessage.value = msg;
      } else {
        ElMessage.error(msg);
      }
    } finally {
      publishLoading.value = false;
    }
  }

  async function onSaveFlow(): Promise<void> {
    if (!(await ensureNewFlowQuota())) return;
    const saveOutputError = opts.flushInspectorToNodeConfigs();
    if (saveOutputError) {
      showDesignerMessage(saveOutputError, 'error');
      return;
    }
    saveMessage.value = '';
    const unsupported = collectUnsupportedNodeErrors();
    if (unsupported.length > 0) {
      showDesignerMessage(unsupported.join('；'), 'error');
      return;
    }
    saveLoading.value = true;
    const payload = buildSavePayload();
    try {
      const { data } = await http.post('/api/v1/flows/save', payload);
      const fid = data?.data?.flow_id;
      if (typeof fid === 'number' && Number.isInteger(fid) && fid > 0) {
        savedFlowId.value = fid;
        await router.replace({
          name: DATA_FACTORY_DESIGNER_ROUTE,
          query: { flowId: String(fid), app_id: String(opts.resolveAppId()) },
        });
      }
      saveMessage.value =
        typeof data?.message === 'string' && data.message.trim() !== '' ? data.message : '保存成功';
      showDesignerMessage(saveMessage.value);
      const formulaErrors = data?.data?.formula_reference_errors;
      if (Array.isArray(formulaErrors) && formulaErrors.length > 0) {
        const detail = formulaErrors
          .map((item) => {
            if (!item || typeof item !== 'object') return '';
            const row = item as { message?: unknown };
            return typeof row.message === 'string' ? row.message : '';
          })
          .filter(Boolean)
          .join('\n');
        if (detail) showDesignerMessage(detail, 'warning');
      }
    } catch (e: unknown) {
      if (isSessionExpiredHttpError(e)) {
        await handleHttpUnauthorized(e);
        return;
      }
      const msg = extractDataFactoryErrorMessage(e, '保存失败');
      saveMessage.value = msg;
      if (isDataFactoryQuotaExceededError(e) && savedFlowId.value === null) {
        createQuotaBlocked.value = true;
        createQuotaMessage.value = msg;
      } else {
        ElMessage.error(msg);
      }
    } finally {
      saveLoading.value = false;
    }
  }
  return {
    savedFlowId,
    saveLoading,
    publishLoading,
    flowPublishStatus,
    flowPublishVersion,
    flowPublishedAtIso,
    flowDetailLoading,
    flowDetailError,
    createQuotaChecking,
    createQuotaBlocked,
    createQuotaMessage,
    goBackToList,
    onSaveFlow,
    onPublishFlow,
    showDesignerMessage,
  };
}
