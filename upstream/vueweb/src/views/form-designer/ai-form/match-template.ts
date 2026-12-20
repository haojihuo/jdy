// 系统模板已迁移到后端，本地模板仅保留为历史备份。
import { type AiFormTemplate, aiFormTemplates } from './templates';

function normalizeAiInput(input: string): string {
  return input.trim().toLowerCase();
}

export function matchAiFormTemplate(input: string): AiFormTemplate | null {
  const normalizedInput = normalizeAiInput(input);
  if (!normalizedInput) return null;

  return (
    aiFormTemplates.find((template) =>
      template.keywords.some((keyword) => normalizedInput.includes(keyword.toLowerCase())),
    ) || null
  );
}
