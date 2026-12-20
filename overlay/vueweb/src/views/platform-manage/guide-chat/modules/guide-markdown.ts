import DOMPurify from 'dompurify';

/**
 * 教程回答的 Markdown → HTML。
 * 模型输出不可信：先去掉链接、图片、网址和 HTML 标签（后端落库时也做一遍，但流式过来的是原文），
 * 其余文字全部转义后再拼标签，最后按白名单过一遍 DOMPurify —— 白名单里没有 a / img / style，外链和原始 HTML 出不来。
 * 站内入口、配图、来源由页面按资料条目单独渲染，不从正文取。
 */

const LINK = /!?\[([^\]\n]*)\]\((?:[^()\n]|\([^()\n]*\))*\)/g;

/** refIds：来源的资料编号，顺序即 [1] [2]；把正文里的 [[资料编号]] 换成对应数字，认不出的去掉 */
export function cleanAnswer(raw: string, refIds: string[], streaming = false): string {
  let text = raw.replace(/\r\n?/g, '\n').replace(LINK, '$1');
  if (streaming) {
    // 末尾还没写完的引用、链接、标签先不显示，免得闪一下源码
    text = text
      .replace(/\s*\[\[[^\]\n]*\]?$/, '')
      .replace(/!?\[([^\]\n]*)\]\([^)\n]*$/, '$1')
      .replace(/<\/?[a-zA-Z!][^>\n]*$/, '');
  }
  return text
    .replace(/<[^>\n]{1,200}>/g, '')
    .replace(/(?:https?:\/\/|www\.)[^\s，。；、）」]+/gi, '')
    .replace(/\s*\[\[([^[\]\n]{1,300})\]\]/g, (_, ids: string) => {
      const nos = ids
        .split(/[\s,，、]+/)
        .map((id) => refIds.indexOf(id) + 1)
        .filter((n) => n > 0);
      return [...new Set(nos)].map((n) => `[${n}]`).join('');
    });
}

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function inline(text: string, refCount: number): string {
  return escapeHtml(text)
    .split(/(`[^`]+`)/)
    .map((part, i) => {
      if (i % 2 === 1) return `<code>${part.slice(1, -1)}</code>`;
      return part
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/(^|[^*])\*([^*\s][^*]*)\*(?!\*)/g, '$1<em>$2</em>')
        .replace(/\[(\d{1,2})\]/g, (m, n: string) =>
          Number(n) >= 1 && Number(n) <= refCount
            ? `<sup class="guide-cite" data-cite="${n}">${n}</sup>`
            : m,
        );
    })
    .join('');
}

interface ListItem {
  text: string;
  children: { ordered: boolean; text: string }[];
}

interface ListState {
  ordered: boolean;
  start: number;
  items: ListItem[];
}

const ITEM = /^(\s*)(?:([-*•])\s+|(\d{1,3})(?:\.\s+|[、)）]\s*))(.*)$/;
const TABLE_RULE = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;

function cells(line: string): string[] {
  return line
    .trim()
    .replace(/^\|/, '')
    .replace(/\|$/, '')
    .split('|')
    .map((c) => c.trim());
}

/** 拼出未过滤的 HTML（所有文字已转义）；单独导出给测试用 */
export function markdownToHtml(markdown: string, refCount = 0): string {
  const lines = markdown.replace(/\r\n?/g, '\n').split('\n');
  const html: string[] = [];
  let para: string[] = [];
  let list: ListState | null = null;
  const fmt = (s: string) => inline(s, refCount);

  const closePara = () => {
    if (para.length) html.push(`<p>${fmt(para.join(' '))}</p>`);
    para = [];
  };
  const closeList = () => {
    if (!list) return;
    const body = list.items
      .map((it) => {
        const tag = it.children[0]?.ordered ? 'ol' : 'ul';
        const sub = it.children.length
          ? `<${tag}>${it.children.map((c) => `<li>${fmt(c.text)}</li>`).join('')}</${tag}>`
          : '';
        return `<li>${fmt(it.text)}${sub}</li>`;
      })
      .join('');
    // 步骤中间夹了别的段落时接着原来的序号，不从 1 重来
    const start = list.ordered && list.start !== 1 ? ` start="${list.start}"` : '';
    html.push(list.ordered ? `<ol${start}>${body}</ol>` : `<ul>${body}</ul>`);
    list = null;
  };
  const close = () => {
    closePara();
    closeList();
  };

  for (let i = 0; i < lines.length; i += 1) {
    const line = lines[i];
    const trimmed = line.trim();
    const item = ITEM.exec(line);
    const heading = /^(#{1,6})\s+(.+)$/.exec(trimmed);
    const current = list as ListState | null;

    if (trimmed.startsWith('```')) {
      close();
      const body: string[] = [];
      while (i + 1 < lines.length && !lines[i + 1].trim().startsWith('```')) {
        i += 1;
        body.push(lines[i]);
      }
      i += 1;
      html.push(`<pre><code>${escapeHtml(body.join('\n'))}</code></pre>`);
    } else if (!trimmed) {
      closePara();
      // 步骤之间空一行很常见：后面还是列表就不断开
      const next = lines.slice(i + 1).find((l) => l.trim());
      if (!next || !(ITEM.test(next) || /^\s{2,}/.test(next))) closeList();
    } else if (
      trimmed.includes('|') &&
      i + 1 < lines.length &&
      lines[i + 1].includes('|') &&
      TABLE_RULE.test(lines[i + 1])
    ) {
      close();
      const head = cells(line);
      const rows: string[][] = [];
      i += 1;
      while (i + 1 < lines.length && lines[i + 1].includes('|')) {
        i += 1;
        rows.push(cells(lines[i]));
      }
      const th = head.map((c) => `<th>${fmt(c)}</th>`).join('');
      const tr = rows
        .map((r) => `<tr>${head.map((_, k) => `<td>${fmt(r[k] ?? '')}</td>`).join('')}</tr>`)
        .join('');
      html.push(
        `<div class="guide-table"><table><thead><tr>${th}</tr></thead><tbody>${tr}</tbody></table></div>`,
      );
    } else if (heading) {
      close();
      const tag = heading[1].length > 3 ? 'h5' : 'h4';
      html.push(`<${tag}>${fmt(heading[2])}</${tag}>`);
    } else if (/^(-{3,}|\*{3,})$/.test(trimmed)) {
      close();
      html.push('<hr>');
    } else if (trimmed.startsWith('>')) {
      close();
      html.push(`<blockquote>${fmt(trimmed.replace(/^>\s?/, ''))}</blockquote>`);
    } else if (item) {
      closePara();
      const ordered = Boolean(item[3]);
      const last = current?.items[current.items.length - 1];
      if (item[1].length >= 2 && last) {
        last.children.push({ ordered, text: item[4] });
      } else {
        if (!current || current.ordered !== ordered) {
          closeList();
          list = { ordered, start: ordered ? Number(item[3]) : 1, items: [] };
        }
        (list as ListState | null)?.items.push({ text: item[4], children: [] });
      }
    } else if (current && /^\s{2,}/.test(line)) {
      // 缩进的续行并到上一项
      const last = current.items[current.items.length - 1];
      const target = last.children[last.children.length - 1] ?? last;
      target.text += ` ${trimmed}`;
    } else {
      closeList();
      para.push(trimmed);
    }
  }
  close();
  return html.join('');
}

export function sanitizeGuideHtml(html: string): string {
  return DOMPurify.sanitize(html, {
    ALLOWED_TAGS: [
      'p', 'h4', 'h5', 'ul', 'ol', 'li', 'strong', 'em', 'code', 'pre', 'blockquote', 'hr', 'sup',
      'div', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    ], // prettier-ignore
    ALLOWED_ATTR: ['class', 'start', 'data-cite'],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false,
  });
}

export function renderGuideMarkdown(raw: string, refIds: string[], streaming = false): string {
  return sanitizeGuideHtml(markdownToHtml(cleanAnswer(raw, refIds, streaming), refIds.length));
}
