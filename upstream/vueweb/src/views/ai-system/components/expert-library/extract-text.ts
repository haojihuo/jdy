import * as XLSX from 'xlsx';

/**
 * 在浏览器里把投喂的文件解析成纯文本。
 *
 * 解析放在前端而不是服务端，有两个原因：一是服务端要多引一堆文档解析包（PDF、
 * Word 的 PHP 实现依赖重、漏洞多），二是解析结果本来就该让人过一眼再提交 ——
 * 一份扫描版 PDF 抽出来是空的，在浏览器里当场就能看出来，不必等编译失败才知道。
 *
 * 返回的文本直接进 ai_expert_knowledge.raw_text，原件另外传 OSS 留档。
 */

/** 单个文件的文本上限。再长的资料该拆开喂，一次性塞进去只会把编译时间拖到不可用 */
const MAX_CHARS = 300_000;

export const ACCEPTED_EXTENSIONS = [
  '.txt',
  '.md',
  '.csv',
  '.xlsx',
  '.xls',
  '.docx',
  '.pdf',
] as const;

export interface ExtractedDocument {
  text: string;
  /** 被上限截断了多少字，界面要如实告诉用户 */
  truncated: boolean;
}

export function isAcceptedFile(fileName: string): boolean {
  const lower = fileName.toLowerCase();
  return ACCEPTED_EXTENSIONS.some((ext) => lower.endsWith(ext));
}

export async function extractText(file: File): Promise<ExtractedDocument> {
  const lower = file.name.toLowerCase();

  let text = '';
  if (lower.endsWith('.xlsx') || lower.endsWith('.xls')) {
    text = await extractSpreadsheet(file);
  } else if (lower.endsWith('.docx')) {
    text = await extractDocx(file);
  } else if (lower.endsWith('.pdf')) {
    text = await extractPdf(file);
  } else {
    text = await file.text();
  }

  const cleaned = normalize(text);
  if (!cleaned) {
    throw new Error(`《${file.name}》没有解析出任何文字，可能是扫描件或纯图片文档，请改为粘贴正文`);
  }

  return {
    text: cleaned.length > MAX_CHARS ? cleaned.slice(0, MAX_CHARS) : cleaned,
    truncated: cleaned.length > MAX_CHARS,
  };
}

/**
 * Excel 里最有价值的其实是表头：一份台账模板的列名就是最准的字段基线。
 *
 * 所以按行输出而不是按单元格堆一坨，并在每张工作表前标上表名 —— 抽取时模型
 * 要靠这个知道「这一批列属于哪张表单」。
 */
async function extractSpreadsheet(file: File): Promise<string> {
  const workbook = XLSX.read(await file.arrayBuffer(), { type: 'array' });

  return workbook.SheetNames.map((name) => {
    const sheet = workbook.Sheets[name];
    if (!sheet) return '';
    const rows = XLSX.utils.sheet_to_json<unknown[]>(sheet, {
      header: 1,
      blankrows: false,
      defval: '',
    });
    const body = rows
      .map((row) =>
        row
          .map((cell) => String(cell ?? '').trim())
          .filter(Boolean)
          .join(' | '),
      )
      .filter(Boolean)
      .join('\n');
    return body ? `【工作表：${name}】\n${body}` : '';
  })
    .filter(Boolean)
    .join('\n\n');
}

async function extractDocx(file: File): Promise<string> {
  // 动态导入：这几个解析库加起来不小，只有真的投喂文件时才值得加载
  const mammoth = await import('mammoth');
  const { value } = await mammoth.extractRawText({ arrayBuffer: await file.arrayBuffer() });
  return value;
}

async function extractPdf(file: File): Promise<string> {
  const pdfjs = await import('pdfjs-dist');
  // worker 用打包进来的那一份，不走 CDN：内网部署没有外网
  const worker = await import('pdfjs-dist/build/pdf.worker.mjs?url');
  pdfjs.GlobalWorkerOptions.workerSrc = worker.default;

  const doc = await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()) }).promise;
  const pages: string[] = [];

  for (let i = 1; i <= doc.numPages; i += 1) {
    // 逐页串行：并发取页对 pdfjs 没有好处，内存峰值却会翻几倍
    // eslint-disable-next-line no-await-in-loop
    const page = await doc.getPage(i);
    // eslint-disable-next-line no-await-in-loop
    const content = await page.getTextContent();
    pages.push(
      content.items
        .map((item) => ('str' in item ? item.str : ''))
        .join('')
        .trim(),
    );
  }

  await doc.destroy();
  return pages.filter(Boolean).join('\n\n');
}

/**
 * 段落结构要留住，空白噪音要去掉。
 *
 * 编译是按空行切段的，段落边界没了就只能按句号硬切，条文会被切得七零八落。
 */
function normalize(text: string): string {
  return text
    .replace(/\r\n?/g, '\n')
    .replace(/[ \t\u00A0]+/g, ' ')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}
