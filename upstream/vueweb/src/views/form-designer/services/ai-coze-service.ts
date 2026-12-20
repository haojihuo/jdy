interface AiFieldItem {
  label: string;
  type: string;
  required?: boolean;
}

interface AiFieldsResult {
  fields: AiFieldItem[];
}

export async function generateFormByCoze(prompt: string): Promise<AiFieldsResult> {
  const response = await fetch('http://localhost:3001/api/ai/form/generate', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      prompt,
    }),
  });

  if (!response.ok) {
    throw new Error(`请求失败: ${response.status}`);
  }

  const result = (await response.json()) as {
    code?: number;
    message?: string;
    data?: AiFieldsResult;
  };

  if (result.code !== 0) {
    throw new Error(result.message || 'AI 生成失败');
  }

  return result.data || { fields: [] };
}
