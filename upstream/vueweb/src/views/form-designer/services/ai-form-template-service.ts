import { getAuthorization } from '@/service/request/shared';
import { isSubformIntent } from '../utils/ai-create-form-intent';
import { getAiApiBaseURL } from './ai-api-base';

const TEMPLATES_PATH = '/api/form-templates';

export interface FormTemplateListItem {
  templateCode: string;
  templateName: string;
  keywords?: string[];
  description?: string;
}

export interface FormTemplateApplyResponse {
  code: number;
  source?: string;
  templateCode?: string;
  message?: string;
  updated_schema?: Record<string, unknown>;
}

function resolveTemplatesBaseUrl(): string {
  return `${getAiApiBaseURL()}${TEMPLATES_PATH}`;
}

function buildTemplateHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
  };
  const authorization = getAuthorization();
  if (authorization) {
    headers.Authorization = authorization;
  }
  return headers;
}

function normalizeFormTemplateListItem(raw: unknown): FormTemplateListItem | null {
  if (!raw || typeof raw !== 'object') {
    return null;
  }

  const record = raw as Record<string, unknown>;
  const templateCode = String(record.templateCode || record.code || '').trim();
  const templateName = String(record.templateName || record.name || record.title || '').trim();
  if (!templateCode || !templateName) {
    return null;
  }

  return {
    templateCode,
    templateName,
    keywords: Array.isArray(record.keywords)
      ? record.keywords.map((item) => String(item))
      : undefined,
    description: typeof record.description === 'string' ? record.description : undefined,
  };
}

function unwrapTemplateList(payload: unknown): FormTemplateListItem[] {
  let rawList: unknown[] = [];

  if (Array.isArray(payload)) {
    rawList = payload;
  } else if (payload && typeof payload === 'object') {
    const record = payload as Record<string, unknown>;
    if (Array.isArray(record.data)) {
      rawList = record.data;
    } else if (Array.isArray(record.list)) {
      rawList = record.list;
    } else if (Array.isArray(record.items)) {
      rawList = record.items;
    }
  }

  return rawList
    .map((item) => normalizeFormTemplateListItem(item))
    .filter((item): item is FormTemplateListItem => item !== null);
}

export async function getFormTemplates(): Promise<FormTemplateListItem[]> {
  const response = await fetch(resolveTemplatesBaseUrl(), {
    method: 'GET',
    headers: buildTemplateHeaders(),
  });

  if (!response.ok) {
    throw new Error(`获取模板列表失败: ${response.status}`);
  }

  const payload = (await response.json()) as unknown;
  return unwrapTemplateList(payload);
}

/** @deprecated 使用 getFormTemplates */
export const fetchFormTemplateList = getFormTemplates;

export async function fetchFormTemplateDetail(templateCode: string): Promise<unknown> {
  const response = await fetch(`${resolveTemplatesBaseUrl()}/${encodeURIComponent(templateCode)}`, {
    method: 'GET',
    headers: buildTemplateHeaders(),
  });

  if (!response.ok) {
    throw new Error(`获取模板详情失败: ${response.status}`);
  }

  return response.json();
}

export async function applyFormTemplate(templateCode: string): Promise<FormTemplateApplyResponse> {
  // eslint-disable-next-line no-console -- 联调系统模板 apply
  console.log('[form-template] apply start', templateCode);

  try {
    const response = await fetch(`${resolveTemplatesBaseUrl()}/apply`, {
      method: 'POST',
      headers: buildTemplateHeaders(),
      body: JSON.stringify({ templateCode }),
    });

    if (!response.ok) {
      throw new Error(`应用系统模板失败: ${response.status}`);
    }

    const result = (await response.json()) as FormTemplateApplyResponse;
    // eslint-disable-next-line no-console -- 联调系统模板 apply
    console.log('[form-template] apply success', result);
    return result;
  } catch (error) {
    // eslint-disable-next-line no-console -- 联调系统模板 apply
    console.log('[form-template] apply failed', error);
    throw error;
  }
}

export function normalizeTemplateLookupText(text: string): string {
  return text.trim().toLowerCase().replace(/\s+/g, '');
}

export function resolveTemplateFromPrompt(
  prompt: string,
  templates: FormTemplateListItem[],
): FormTemplateListItem | null {
  const trimmedPrompt = prompt.trim();
  if (!trimmedPrompt || isSubformIntent(trimmedPrompt)) {
    return null;
  }

  const normalizedPrompt = normalizeTemplateLookupText(trimmedPrompt);
  if (!normalizedPrompt || !templates.length) {
    return null;
  }

  for (const template of templates) {
    if (normalizedPrompt.includes(normalizeTemplateLookupText(template.templateCode))) {
      return template;
    }
  }

  for (const template of templates) {
    if (
      template.keywords?.some((keyword) =>
        normalizedPrompt.includes(normalizeTemplateLookupText(keyword)),
      )
    ) {
      return template;
    }
  }

  for (const template of templates) {
    if (normalizedPrompt.includes(normalizeTemplateLookupText(template.templateName))) {
      return template;
    }
  }

  return null;
}
