import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type {
  AiExpert,
  AiExpertInput,
  AiExpertKnowledgeItem,
  AiExpertPackVersion,
  AiKnowledgePack,
} from '@/service/api/ai-expert';
import {
  activateExpertPack,
  addExpertKnowledge,
  compileExpertKnowledge,
  createExpert,
  deleteExpert,
  deleteExpertKnowledge,
  fetchExpert,
  fetchExpertKnowledge,
  fetchExpertPacks,
  fetchExperts,
  saveExpertPack,
  updateExpert,
} from '@/service/api/ai-expert';
import { uploadOssFile } from '@/service/api/oss';
import { extractText, isAcceptedFile } from './extract-text';

/**
 * AI 工作流管理页的全部状态与动作。
 *
 * 抽成 composable 而不是堆在 index.vue 里：这一页有三块互相依赖的区域（专家列表、
 * 当前专家的知识库、知识包版本），任何一处改动都要牵动另外两处刷新。把「改完刷哪些」
 * 收在这里，组件那边就只剩渲染。
 */

const EMPTY_PACK: AiKnowledgePack = {
  modules: [],
  questions: [],
  completeness_rules: [],
  glossary: [],
};

/** 编译是异步的，页面靠轮询看进展 */
const POLL_INTERVAL_MS = 3000;

function errorMessage(error: unknown, fallback: string): string {
  const detail = (error as { response?: { data?: { message?: string } } })?.response?.data?.message;
  return detail || (error as Error)?.message || fallback;
}

export function useWorkflow() {
  const experts = ref<AiExpert[]>([]);
  const activeExpertId = ref<number | null>(null);
  const pack = ref<AiKnowledgePack>(EMPTY_PACK);
  const knowledge = ref<AiExpertKnowledgeItem[]>([]);
  const versions = ref<AiExpertPackVersion[]>([]);

  const loading = ref(false);
  const busy = ref(false);
  /** 正在解析/上传的文件名，界面据此显示进度文案 */
  const parsing = ref('');

  let pollTimer: ReturnType<typeof setTimeout> | null = null;

  const activeExpert = computed(
    () => experts.value.find((e) => e.id === activeExpertId.value) ?? null,
  );
  const editable = computed(() => activeExpert.value?.editable ?? false);

  /** 还有没有正在编译的知识条目 —— 决定要不要继续轮询 */
  const compiling = computed(() => knowledge.value.some((k) => k.status === 'compiling'));

  async function loadExperts() {
    loading.value = true;
    try {
      experts.value = await fetchExperts();
      // 首次进来自动选中第一个，省掉一次点击；已选中的那个被删了则退回第一个
      if (!experts.value.some((e) => e.id === activeExpertId.value)) {
        activeExpertId.value = experts.value[0]?.id ?? null;
      }
      await loadExpertDetail();
    } catch (error) {
      ElMessage.error(errorMessage(error, '专家列表加载失败'));
    } finally {
      loading.value = false;
    }
  }

  async function loadExpertDetail() {
    const id = activeExpertId.value;
    if (id === null) {
      pack.value = EMPTY_PACK;
      knowledge.value = [];
      versions.value = [];
      return;
    }

    const [detail, items, packs] = await Promise.all([
      fetchExpert(id),
      fetchExpertKnowledge(id),
      fetchExpertPacks(id),
    ]);

    pack.value = detail.pack ?? EMPTY_PACK;
    knowledge.value = items;
    versions.value = packs;

    schedulePoll();
  }

  /**
   * 有条目在编译就接着轮询，编译完就停。
   *
   * 轮询失败刻意不提示也不停：本地开发跑的是单进程 PHP 开发服务器，编译期间它
   * 腾不出手回别的请求，这里报错只会在正常流程里弹出一片红。
   */
  function schedulePoll() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }

    if (!compiling.value || activeExpertId.value === null) return;

    pollTimer = setTimeout(async () => {
      const id = activeExpertId.value;
      if (id === null) return;

      try {
        knowledge.value = await fetchExpertKnowledge(id);
        // 编译完会出新版本知识包，顺手把树和版本列表也刷了
        if (!compiling.value) {
          const [detail, packs] = await Promise.all([fetchExpert(id), fetchExpertPacks(id)]);
          pack.value = detail.pack ?? EMPTY_PACK;
          versions.value = packs;
        }
      } catch {
        // 忽略，下一轮再试
      }

      schedulePoll();
    }, POLL_INTERVAL_MS);
  }

  function stopPolling() {
    if (pollTimer !== null) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
  }

  async function selectExpert(id: number) {
    if (activeExpertId.value === id) return;
    activeExpertId.value = id;
    loading.value = true;
    try {
      await loadExpertDetail();
    } catch (error) {
      ElMessage.error(errorMessage(error, '专家详情加载失败'));
    } finally {
      loading.value = false;
    }
  }

  /** 写操作统一包一层：置忙、报错、刷新，省得每个动作各写一遍 */
  async function run<T>(action: () => Promise<T>, success: string): Promise<T | null> {
    busy.value = true;
    try {
      const result = await action();
      await loadExperts();
      ElMessage.success(success);
      return result;
    } catch (error) {
      ElMessage.error(errorMessage(error, '操作失败'));
      return null;
    } finally {
      busy.value = false;
    }
  }

  // ---------- 专家 ----------

  async function saveExpert(input: AiExpertInput & { code?: string }, expertId: number | null) {
    const created = await run(
      async () => {
        if (expertId === null) {
          const expert = await createExpert({ ...input, code: input.code ?? 'expert' });
          activeExpertId.value = expert.id;
          return expert;
        }
        return updateExpert(expertId, input);
      },
      expertId === null ? '专家已创建' : '专家已更新',
    );

    return created;
  }

  function removeExpert(expertId: number) {
    return run(async () => {
      await deleteExpert(expertId);
      if (activeExpertId.value === expertId) activeExpertId.value = null;
    }, '专家已删除');
  }

  // ---------- 知识库 ----------

  /**
   * 投喂文件：浏览器里解析出纯文本，原件另外传 OSS 留档。
   *
   * 原件上传失败不阻断投喂 —— 正文已经拿到了，编译不依赖 OSS。留档没留上只是
   * 少了一份「当初喂的是哪个文件」的凭据，不值得让整次投喂失败。
   */
  async function feedFile(file: File) {
    if (!isAcceptedFile(file.name)) {
      ElMessage.error(`不支持的文件类型：${file.name}`);
      return;
    }

    const id = activeExpertId.value;
    if (id === null) return;

    parsing.value = file.name;
    try {
      const { text, truncated } = await extractText(file);

      if (truncated) {
        ElMessage.warning(`《${file.name}》内容过长，已截取前 30 万字，建议拆成多份投喂`);
      }

      let ossFileId: number | undefined;
      try {
        ossFileId = (await uploadOssFile(file, 'ai-expert-knowledge')).id;
      } catch {
        ElMessage.warning('原件留档失败，但正文已提交编译');
      }

      await run(
        () =>
          addExpertKnowledge(id, {
            title: file.name.replace(/\.[^.]+$/, ''),
            raw_text: text,
            source_type: 'file',
            file_name: file.name,
            oss_file_id: ossFileId,
          }),
        '已提交编译，稍候刷新查看结果',
      );
    } catch (error) {
      ElMessage.error(errorMessage(error, `《${file.name}》解析失败`));
    } finally {
      parsing.value = '';
    }
  }

  function feedText(title: string, text: string) {
    const id = activeExpertId.value;
    if (id === null) return Promise.resolve(null);

    return run(
      () => addExpertKnowledge(id, { title, raw_text: text, source_type: 'paste' }),
      '已提交编译，稍候刷新查看结果',
    );
  }

  function recompile(knowledgeId: number) {
    const id = activeExpertId.value;
    if (id === null) return Promise.resolve(null);
    return run(() => compileExpertKnowledge(id, knowledgeId), '已重新提交编译');
  }

  function removeKnowledge(knowledgeId: number) {
    const id = activeExpertId.value;
    if (id === null) return Promise.resolve(null);
    return run(() => deleteExpertKnowledge(id, knowledgeId), '已删除并重新合并知识包');
  }

  // ---------- 知识包 ----------

  function savePack(next: AiKnowledgePack) {
    const id = activeExpertId.value;
    if (id === null) return Promise.resolve(null);
    return run(() => saveExpertPack(id, next), '知识包已保存为新版本');
  }

  function activateVersion(version: number) {
    const id = activeExpertId.value;
    if (id === null) return Promise.resolve(null);
    return run(() => activateExpertPack(id, version), `已切换到 v${version}`);
  }

  return {
    experts,
    activeExpertId,
    activeExpert,
    editable,
    pack,
    knowledge,
    versions,
    loading,
    busy,
    parsing,
    compiling,
    loadExperts,
    selectExpert,
    stopPolling,
    saveExpert,
    removeExpert,
    feedFile,
    feedText,
    recompile,
    removeKnowledge,
    savePack,
    activateVersion,
  };
}
