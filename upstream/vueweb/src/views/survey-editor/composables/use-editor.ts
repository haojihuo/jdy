import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { SurveyFull, SurveyMe, SurveyQuestion, SurveyQuestionType, SurveySchema, SurveySettings } from '@/service/api/survey';
import { fetchSurvey, fetchSurveyMe, surveyErrorMessage, transitionSurvey, updateSurvey } from '@/service/api/survey';
import {
  blankSchema,
  createQuestion,
  defaultExamConfig,
  defaultQuestionExam,
  defaultSettings,
  isScorable,
  newId,
  typeMeta,
} from '@/views/survey/shared/question-types';

export type SaveState = 'idle' | 'dirty' | 'saving' | 'saved' | 'error';

/**
 * 编辑器状态机：
 * - schema / settings 为本地权威副本，用户编辑直接改它们；
 * - 任意改动 → dirty → 1.5s 去抖后 PUT；保存成功只回填 survey 的元信息（状态 / 版本 / 未发布标记），不覆盖正在编辑的 schema；
 * - 发布前先 flush 保存，再 POST publish。
 */
export function useEditor(surveyId: number) {
  const loading = ref(true);
  const loadError = ref('');
  const survey = ref<SurveyFull | null>(null);
  const me = ref<SurveyMe | null>(null);
  const schema = reactive<SurveySchema>(blankSchema());
  const settings = reactive<SurveySettings>(defaultSettings());
  const selectedId = ref<string | null>(null);
  const saveState = ref<SaveState>('idle');
  const saveError = ref('');
  const lastSavedAt = ref<Date | null>(null);
  const publishing = ref(false);

  let loaded = false;
  let timer: ReturnType<typeof setTimeout> | null = null;
  let inflight: Promise<void> | null = null;
  let pendingAgain = false;

  const selected = computed(() => schema.questions.find((q) => q.id === selectedId.value) ?? null);
  const answerableCount = computed(() => schema.questions.filter((q) => typeMeta(q.type).answerable).length);
  const previewBase = computed(() => me.value?.public_base ?? '');

  // ---------- 加载 ----------
  async function load() {
    loading.value = true;
    loadError.value = '';
    try {
      const [s, m] = await Promise.all([fetchSurvey(surveyId), fetchSurveyMe()]);
      survey.value = s;
      me.value = m;
      Object.assign(schema, s.schema);
      Object.assign(settings, s.settings);
      // 老问卷没有考试配置：补默认值，保证属性面板可直接 v-model
      schema.exam = { ...defaultExamConfig(), ...(schema.exam ?? {}) };
      schema.questions.forEach((q) => {
        if (isScorable(q.type) && !q.exam) q.exam = defaultQuestionExam();
      });
      selectedId.value = schema.questions[0]?.id ?? null;
      // deep watch 是异步触发的，必须等它把这次"装载"产生的变更消费掉再放开保存，否则一打开就自动 PUT 一次
      await nextTick();
      loaded = true;
      saveState.value = 'idle';
    } catch (e) {
      loadError.value = surveyErrorMessage(e, '加载问卷失败');
    } finally {
      loading.value = false;
    }
  }

  // ---------- 保存 ----------
  function scheduleSave() {
    if (!loaded) return;
    saveState.value = 'dirty';
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => void flush(), 1500);
  }

  async function flush(): Promise<void> {
    if (timer) {
      clearTimeout(timer);
      timer = null;
    }
    if (inflight) {
      pendingAgain = true;
      return inflight;
    }
    if (saveState.value !== 'dirty' && saveState.value !== 'error') return;
    saveState.value = 'saving';
    inflight = (async () => {
      try {
        const res = await updateSurvey(surveyId, {
          title: schema.title,
          schema: JSON.parse(JSON.stringify(schema)),
          settings: JSON.parse(JSON.stringify(settings)),
        });
        if (survey.value) {
          // 只回填元信息；schema 保持本地版本，避免打断输入
          const { schema: _s, settings: _st, ...meta } = res;
          Object.assign(survey.value, meta);
        }
        lastSavedAt.value = new Date();
        saveState.value = pendingAgain ? 'dirty' : 'saved';
        saveError.value = '';
      } catch (e) {
        saveState.value = 'error';
        saveError.value = surveyErrorMessage(e, '保存失败');
      } finally {
        inflight = null;
        if (pendingAgain) {
          pendingAgain = false;
          saveState.value = 'dirty';
          void flush();
        }
      }
    })();
    return inflight;
  }

  watch(() => [schema, settings], scheduleSave, { deep: true });

  function beforeUnload(e: BeforeUnloadEvent) {
    if (saveState.value === 'dirty' || saveState.value === 'saving') {
      e.preventDefault();
      e.returnValue = '';
    }
  }
  window.addEventListener('beforeunload', beforeUnload);
  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', beforeUnload);
    if (timer) clearTimeout(timer);
  });

  // ---------- 题目操作 ----------
  function insertIndex(): number {
    if (!selectedId.value) return schema.questions.length;
    const i = schema.questions.findIndex((q) => q.id === selectedId.value);
    return i < 0 ? schema.questions.length : i + 1;
  }

  function addQuestion(type: SurveyQuestionType, at?: number) {
    const q = createQuestion(type);
    const idx = at ?? insertIndex();
    schema.questions.splice(idx, 0, q);
    selectedId.value = q.id;
    return q;
  }

  function removeQuestion(id: string) {
    const i = schema.questions.findIndex((q) => q.id === id);
    if (i < 0) return;
    schema.questions.splice(i, 1);
    // 清理指向它的逻辑
    schema.questions.forEach((q) => {
      if (q.logic.show?.qid === id) q.logic.show = null;
      q.logic.jumps = q.logic.jumps.filter((j) => j.to !== id);
    });
    if (selectedId.value === id) {
      selectedId.value = schema.questions[Math.min(i, schema.questions.length - 1)]?.id ?? null;
    }
  }

  function duplicateQuestion(id: string) {
    const i = schema.questions.findIndex((q) => q.id === id);
    if (i < 0) return;
    const src = schema.questions[i];
    const copy: SurveyQuestion = JSON.parse(JSON.stringify(src));
    copy.id = newId('q');
    const optMap = new Map<string, string>();
    const rowMap = new Map<string, string>();
    copy.options = copy.options?.map((o) => {
      const nid = newId('o');
      optMap.set(o.id, nid);
      return { ...o, id: nid };
    });
    copy.rows = copy.rows?.map((r) => {
      const nid = newId('r');
      rowMap.set(r.id, nid);
      return { ...r, id: nid };
    });
    // 标准答案引用的是选项 / 空格 id，复制后跟着换
    if (copy.exam && copy.exam.answer !== null && copy.exam.answer !== undefined) {
      const a = copy.exam.answer;
      if (copy.type === 'blank' && typeof a === 'object' && !Array.isArray(a)) {
        copy.exam.answer = Object.fromEntries(Object.entries(a).map(([k, v]) => [rowMap.get(k) ?? k, v]));
      } else if (copy.type === 'checkbox' && Array.isArray(a)) {
        copy.exam.answer = a.map((x: string) => optMap.get(x) ?? x);
      } else if (typeof a === 'string' && optMap.has(a)) {
        copy.exam.answer = optMap.get(a);
      }
    }
    copy.logic = { show: null, jumps: [] };
    if (copy.title && typeMeta(copy.type).answerable) copy.title = `${copy.title}（复制）`;
    schema.questions.splice(i + 1, 0, copy);
    selectedId.value = copy.id;
  }

  function moveQuestion(from: number, to: number) {
    if (from === to || from < 0 || to < 0 || from >= schema.questions.length || to > schema.questions.length) return;
    const [q] = schema.questions.splice(from, 1);
    schema.questions.splice(to > from ? to - 1 : to, 0, q);
    sanitizeLogic();
  }

  function moveBy(id: string, delta: number) {
    const i = schema.questions.findIndex((q) => q.id === id);
    const j = i + delta;
    if (i < 0 || j < 0 || j >= schema.questions.length) return;
    const [q] = schema.questions.splice(i, 1);
    schema.questions.splice(j, 0, q);
    sanitizeLogic();
  }

  /** 顺序变了以后：显示逻辑来源必须在前、跳题目标必须在后，不满足的直接清掉（与后端 normalizer 一致） */
  function sanitizeLogic() {
    const index = new Map(schema.questions.map((q, i) => [q.id, i]));
    schema.questions.forEach((q, i) => {
      if (q.logic.show && (index.get(q.logic.show.qid) ?? -1) >= i) q.logic.show = null;
      q.logic.jumps = q.logic.jumps.filter((j) => j.to === '__end' || (index.get(j.to) ?? -1) > i);
    });
  }

  function changeType(id: string, type: SurveyQuestionType) {
    const q = schema.questions.find((x) => x.id === id);
    if (!q || q.type === type) return;
    const fresh = createQuestion(type);
    const keepOptions = typeMeta(q.type).hasOptions && typeMeta(type).hasOptions;
    q.type = type;
    q.props = fresh.props;
    q.options = keepOptions ? q.options : fresh.options;
    q.rows = typeMeta(type).hasRows ? q.rows?.length ? q.rows : fresh.rows : undefined;
    // 判断 / 量表的选项是固定语义，不沿用旧选项
    if (type === 'judge' || type === 'scale') q.options = fresh.options;
    q.exam = fresh.exam ? { ...fresh.exam, score: q.exam?.score ?? fresh.exam.score } : undefined;
    if (!typeMeta(type).jumpSource) q.logic.jumps = [];
    if (!typeMeta(type).answerable) q.required = false;
    // 其它题的显示逻辑若引用本题且新类型不能做来源 → 清理
    if (!typeMeta(type).logicSource) {
      schema.questions.forEach((x) => {
        if (x.logic.show?.qid === id) x.logic.show = null;
      });
    }
  }

  // ---------- 发布 / 状态 ----------
  async function publish() {
    if (!survey.value) return;
    if (!answerableCount.value) {
      ElMessage.warning('至少需要一道可作答的题目才能发布');
      return;
    }
    const isUpdate = survey.value.published_version > 0;
    try {
      await ElMessageBox.confirm(
        isUpdate
          ? '将把当前编辑内容更新到正在收集的问卷。已收到的答卷保留原版本；修改后的题目可能影响统计口径。'
          : '发布后问卷链接即可填写。之后仍可继续编辑并再次发布更新。',
        isUpdate ? '发布更新' : '发布问卷',
        { confirmButtonText: isUpdate ? '发布更新' : '发布', type: 'info' },
      );
    } catch {
      return;
    }
    publishing.value = true;
    try {
      await flush();
      if (saveState.value === 'error') throw new Error(saveError.value || '保存失败');
      const res = await transitionSurvey(surveyId, 'publish');
      const { schema: _s, settings: _st, ...meta } = res;
      Object.assign(survey.value, meta);
      survey.value.published_schema = res.published_schema;
      ElMessage.success(isUpdate ? '已发布更新' : '发布成功，可以分享了');
      return res;
    } catch (e) {
      ElMessage.error(surveyErrorMessage(e, '发布失败'));
    } finally {
      publishing.value = false;
    }
    return undefined;
  }

  async function transition(action: 'pause' | 'resume' | 'end') {
    if (!survey.value) return;
    try {
      const res = await transitionSurvey(surveyId, action);
      const { schema: _s, settings: _st, ...meta } = res;
      Object.assign(survey.value, meta);
      ElMessage.success({ pause: '已暂停收集', resume: '已恢复收集', end: '已结束收集' }[action]);
    } catch (e) {
      ElMessage.error(surveyErrorMessage(e, '操作失败'));
    }
  }

  return {
    loading,
    loadError,
    survey,
    me,
    schema,
    settings,
    selectedId,
    selected,
    saveState,
    saveError,
    lastSavedAt,
    publishing,
    answerableCount,
    previewBase,
    load,
    flush,
    addQuestion,
    removeQuestion,
    duplicateQuestion,
    moveQuestion,
    moveBy,
    changeType,
    publish,
    transition,
  };
}

export type EditorApi = ReturnType<typeof useEditor>;
