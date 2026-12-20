/** Q2 素材工具：页面用的小工具与路由常量（菜单由 Q5 注入，见 product/site-handoff/Q2.md §5）。 */

export const SITE_KIT_ROUTE = {
  routeKey: 'partner-center_site-kit',
  path: '/partner-center/site-kit',
  title: '素材工具',
  localIcon: 'mdi-palette-swatch-outline',
} as const;

export function fmtTime(s: string | null | undefined): string {
  if (!s) return '-';
  const d = new Date(s);
  if (Number.isNaN(d.getTime())) return s;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

export function fmtBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1024 / 1024).toFixed(2)} MB`;
}

/** 文件树分组顺序 */
const ORDER = ['manifest.json', 'schema.json', 'fixture.json', 'style.css', 'README.md'];

export interface TreeGroup {
  label: string;
  files: string[];
}

export function groupFiles(paths: string[]): TreeGroup[] {
  const root = paths.filter(p => !p.includes('/')).sort((a, b) => {
    const ia = ORDER.indexOf(a);
    const ib = ORDER.indexOf(b);
    return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib) || a.localeCompare(b);
  });
  const groups: TreeGroup[] = [{ label: '根目录', files: root }];
  for (const dir of ['templates', 'images', 'screenshots']) {
    const files = paths.filter(p => p.startsWith(`${dir}/`)).sort();
    groups.push({ label: dir, files });
  }
  return groups;
}

/** 新文件路径是否合乎包格式（服务端还会再判；这里只为了早点提示） */
export function newFilePathError(kind: 'section' | 'theme', path: string): string {
  if (kind === 'section' && /^templates\/[a-z][a-z0-9_-]{0,31}\.mustache$/.test(path)) return '';
  if (/^(README\.md|style\.css|manifest\.json)$/.test(path)) return '';
  if (kind === 'section' && /^(schema|fixture)\.json$/.test(path)) return '';
  return kind === 'section' ? '只能新建 templates/<变体>.mustache 或根目录规定文件；图片请用「上传图片」' : '主题包只有 manifest.json / style.css / README.md，图片请用「上传图片」';
}

export function langOf(path: string): string {
  if (path.endsWith('.json')) return 'JSON';
  if (path.endsWith('.css')) return 'CSS';
  if (path.endsWith('.mustache')) return '模板';
  if (path.endsWith('.md')) return '说明';
  return '';
}
