import { type Ref, computed, ref } from 'vue';
import type { AiStudioView } from '@/service/api/ai-studio';
import { type AiTool, fetchAiTools } from '@/service/api/ai-tools';
import { extName } from '@/utils/ext-name';

/**
 * 工作台里「把 AI 小工具挂到表单上」的两条入口都从这里取数据：
 *  - 输入框里敲 `/` 选工具（需要已发布工具清单）
 *  - 主动建议：某张表单有图片字段却没挂任何工具，而企业有能看图的工具 → 在输入框上方给一条建议
 *
 * 工具清单只拉一次（同一页面内），拉失败就当没有：没有工具不影响工作台其它功能。
 */

export interface AiToolSuggestion {
  id: string;
  formKey: string;
  formName: string;
  tool: AiTool;
  /** 建议文案 */
  text: string;
}

export interface ToolPickChip {
  tool: AiTool;
  /** 用户在芯片里选的表单；空 = 让模型按选区 / 对话定位 */
  formKey: string;
}

/** 关着时原样是「 AI 小工具」（前面有个空格），一个字都不变 */
const toolWord = () => (extName.enabled ? extName.full : ` ${extName.full}`);

/** 说给模型听的那句话：工具名 + id 都给，模型照抄 toolId 不会错 */
export function composeBindInstruction(chip: ToolPickChip, formName: string, userText: string): string {
  const where = chip.formKey && formName ? `挂到「${formName}」表单上` : '挂到合适的表单上';
  const head = `把${toolWord()}「${chip.tool.name}」（toolId=${chip.tool.id}）${where}`;
  const tail = userText.trim();
  return tail ? `${head}。${tail}` : `${head}，出参回填到同名字段，没有的字段新建。`;
}

export function useAiToolPicker(view: Ref<AiStudioView | null | undefined>) {
  const tools = ref<AiTool[]>([]);
  const loaded = ref(false);
  const loading = ref(false);
  const dismissed = ref<Set<string>>(new Set());

  async function load() {
    if (loaded.value || loading.value) return;
    loading.value = true;
    try {
      const { tools: list } = await fetchAiTools();
      tools.value = list.filter((t) => t.status === 'published' && t.definition && t.visibility !== 'private');
      loaded.value = true;
    } catch {
      // 没拿到就没有建议、/ 列表为空，不打扰用户
    } finally {
      loading.value = false;
    }
  }

  /** 表单列表（供芯片里选挂到哪张） */
  const forms = computed(() =>
    (view.value?.columns ?? [])
      .filter((c) => c.node_type === 'form' || c.node_type === 'flow_form')
      .map((c) => ({ key: c.key, name: c.name })),
  );

  const imageTools = computed(() => tools.value.filter((t) => (t.definition?.inputs ?? []).some((p) => p.type === 'image' || p.type === 'images')));

  /**
   * 主动建议：有图片字段、没挂工具的表单 × 第一个能看图的工具。
   * 只给前 3 条，避免把输入框上方变成广告位。
   */
  const suggestions = computed<AiToolSuggestion[]>(() => {
    const v = view.value;
    // 扩展中心开着时由对话里的「可以加的扩展」统一问，这里不再重复提
    if (extName.enabled || !v || !imageTools.value.length) return [];
    const out: AiToolSuggestion[] = [];
    v.columns
      .filter((column) => column.node_type === 'form' || column.node_type === 'flow_form')
      .forEach((column) => {
        if (out.length >= 3) return;
        const doc = v.forms?.[column.key];
        const fields = (doc?.fieldSchema ?? []) as Array<{ type?: string; specialSettings?: Record<string, unknown> }>;
        const imageFields = fields.filter((f) => f.type === 'image_upload');
        if (!imageFields.length) return;
        const bound = imageFields.some((f) => Array.isArray(f.specialSettings?.aiBindings) && (f.specialSettings?.aiBindings as unknown[]).length > 0);
        if (bound) return;
        const tool = pickToolFor(column.name, imageTools.value);
        if (!tool) return;
        const id = `${column.key}:${tool.id}`;
        if (dismissed.value.has(id)) return;
        out.push({ id, formKey: column.key, formName: column.name, tool, text: `「${column.name}」有图片字段，可以挂「${tool.name}」上传后自动识别` });
      });
    return out;
  });

  function dismiss(id: string) {
    const next = new Set(dismissed.value);
    next.add(id);
    dismissed.value = next;
  }

  return { tools, forms, suggestions, load, loaded, dismiss };
}

/** 按表单名里的关键词挑工具（铭牌 / 证书 / 隐患），挑不中就用第一个能看图的 */
function pickToolFor(formName: string, candidates: AiTool[]): AiTool | null {
  if (!candidates.length) return null;
  // 顺序即优先级；「台账」这种泛词不能当关键词，否则所有台账都会被挑到设备工具
  const rules: Array<{ re: RegExp; keys: RegExp }> = [
    { re: /隐患|巡检|整改|随手拍/, keys: /隐患|现场|巡检/ },
    { re: /证书|证件|资质|持证|特种作业人员/, keys: /证/ },
    { re: /营业执照|供应商|相关方|承包商|客户/, keys: /执照|营业/ },
    { re: /灭火器|消防/, keys: /灭火器|消防/ },
    { re: /设备|铭牌|资产|仪器/, keys: /设备铭牌|铭牌|设备/ },
  ];
  const matched = rules
    .filter((r) => r.re.test(formName))
    .map((r) => candidates.find((t) => r.keys.test(t.name)))
    .find((t): t is AiTool => Boolean(t));
  return matched ?? candidates.find((t) => /提取|识别/.test(t.name)) ?? candidates[0] ?? null;
}
