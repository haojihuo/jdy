/**
 * 话里像不像带了密钥、口令。和后台 App\Extensions\SecretScanner 是同一套规则，改了要两边一起改。
 * 页面先查一遍：像密钥的不发、不存、不显示；后台照样再拦一道。
 * tests/secret-gen.php 拿后台的规则给一批造的句子打标，两边逐句要一样。
 */

const KNOWN = [
  /\bsk-[A-Za-z0-9_-]{16,}/,
  /\bAKID[A-Za-z0-9]{13,}/,
  /\bAKIA[0-9A-Z]{12,}/,
  /\bLTAI[A-Za-z0-9]{10,}/,
  /\bAIza[0-9A-Za-z_-]{30,}/,
  /\b(?:gh[pousr]_|github_pat_|glpat-|xox[abprs]-)[A-Za-z0-9_-]{10,}/,
  /\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}/,
  /-----BEGIN [A-Z ]*PRIVATE KEY/,
  /\bBearer\s+[A-Za-z0-9._~+/=-]{12,}/i,
  /\/\/[^\s/:@]+:[^\s/@]+@/,
];

const VALUE = '["\'“「]?(?=[\\x21-\\x7e]*[a-z])(?=[\\x21-\\x7e]*\\d)[\\x21-\\x7e]{8,}';
const WORDS =
  '密钥|秘钥|密匙|口令|密码|令牌|(?:secret(?:[\\s_-]?(?:key|id))?|token|(?:api|access|app|private)[\\s_-]?(?:key|secret)|password|passwd|pwd|authorization)(?![a-z0-9])';

/** 「密钥是 xxx」「password=xxx」：后面跟着一串字母数字 */
const NAMED =
  /(?:密钥|秘钥|密匙|口令|密码|令牌|凭证|secret|token|api[\s_-]?key|access[\s_-]?key|app[\s_-]?key|app[\s_-]?secret|password|passwd|pwd|authorization)["']?\s*(?:是|为|:|=|就是|填|用)+\s*["'“「]?[\x21-\x7E]{6,}/iu;

const LOOSE = [
  new RegExp(`(?:${WORDS})["']?\\s*${VALUE}`, 'iu'),
  new RegExp(
    `(?:${WORDS})(?!(?:[^\\x21-\\x7e]|[()]){0,8}(?:锁|柜|箱|器|型号|编号))(?:[^\\x21-\\x7e]|[()]){0,8}[:=]\\s*${VALUE}`,
    'iu',
  ),
  new RegExp(`(?<![a-z0-9])key["']?\\s*[:=]\\s*${VALUE}`, 'iu'),
  new RegExp(`(?<![a-z0-9])(?:ak|sk)["']?\\s*[:=]\\s*${VALUE}`, 'iu'),
  /(?:密码|口令|password|passwd|pwd)\s*\d{6,}/iu,
];
const ALL = [...KNOWN, NAMED, ...LOOSE];

/** 地址参数里像凭据的名字（去掉 _ - . 再比） */
const URL_CREDENTIAL =
  /(?:key|secret|token|password|passwd|pwd|credential|signature|jwt)$|^(?:ak|sk|pass|auth|authorization|sign|sig|sid|session|sessionid|ticket)$|^(?:accesskey|secretkey|secretid|ossaccesskey|qak|qsign)/i;

const match = (patterns: RegExp[], text: string) => patterns.some((p) => p.test(text));

/** 夹在中间的零宽字符去掉、全角还原成半角，免得换个写法就漏过去 */
function plain(text: string): string {
  return text
    .replace(/[\u200B-\u200F\u2060\uFEFF\u00AD]/gu, '')
    .replace(/[\uFF01-\uFF5E]/gu, (c) => String.fromCharCode(c.charCodeAt(0) - 0xfee0))
    .replace(/\u3000/gu, ' ');
}

/** 编过几层的都还原（按字节还原，不成样子的字节当成问号） */
function decode(text: string): string {
  let raw = Array.from(new TextEncoder().encode(text), (b) => String.fromCharCode(b)).join('');
  for (let i = 0; i < 3; i += 1) {
    const next = raw.replace(/%([0-9a-f]{2})/gi, (_, h: string) =>
      String.fromCharCode(Number.parseInt(h, 16)),
    );
    if (next === raw) break;
    raw = next;
  }
  return new TextDecoder()
    .decode(Uint8Array.from(raw.replace(/\+/g, ' '), (c) => c.charCodeAt(0)))
    .replace(/\uFFFD/g, '?');
}

/** 很长的一串字母数字混排，不像正常说话。编号（UUID）和图片路径不算 */
function longRun(text: string): boolean {
  const rest = text
    .replace(/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/gi, ' ')
    .replace(/\/(?:[\w-]+\/)+[\w-]+\.(?:jpe?g|png|webp|gif|bmp|pdf)\b/gi, ' ');
  return (rest.match(/[A-Za-z0-9+/_-]{32,}/g) ?? []).some(
    (run) => /[A-Za-z]/.test(run) && /\d/.test(run),
  );
}

/** 拆地址；不成样子的返回 null */
function splitUrl(url: string) {
  const m = /^https?:\/\/([^/?#]*)([^?#]*)(?:\?([^#]*))?(?:#(.*))?$/is.exec(url);
  if (!m) return null;
  const at = m[1].lastIndexOf('@');
  const host = m[1].slice(at + 1).replace(/:\d{0,5}$/, '');
  if (!host || /[^\x21-\x7E]|:(?![^[]*\])/.test(host)) return null;
  return { user: at >= 0, path: m[2], query: m[3] ?? '', hash: m[4] ?? '' };
}

/**
 * 域名后面不是路径，直接连着话或标点，20 个字以内又有一串：https://pic.example.com的zt7q…（后台 SecretScanner::afterHost）。
 * 只有大写和数字的多半是信用代码、型号，后面带 .png 这类的是文件名，都不算
 */
const AFTER_HOST =
  /\/\/[A-Za-z0-9._\-]+(?::\d{1,5}(?![A-Za-z0-9]))?(?:[^\x00-\x7f]|[,;:!()"'<>])[^/?#\r\n]{0,20}?(?<![A-Za-z0-9_\-])(?=[A-Za-z0-9_\-]*[a-z])(?=[A-Za-z0-9_\-]*\d)[A-Za-z0-9_\-]{8,}(?![A-Za-z0-9_\-])(?!\.(?:jpe?g|png|webp|gif|bmp|pdf|docx?|xlsx?)\b)/u;
const afterHost = (text: string) => AFTER_HOST.test(plain(text));

/** 话里的地址有没有带账号、口令、令牌 */
function urlHasSecret(url: string): boolean {
  const u = splitUrl(url.trim());
  if (!u) return match(ALL, decode(url.trim())) || afterHost(decode(url.trim()));
  if (u.user) return true;
  const path = decode(u.path);
  if (
    match([...KNOWN, NAMED], path) ||
    (/密钥|秘钥|密匙|口令|密码|令牌/.test(path) && match(LOOSE, path))
  )
    return true;
  return `${u.query}&${u.hash}`.split(/[&;?]/).some((pair) => {
    const cut = pair.indexOf('=');
    const name = decode(cut < 0 ? pair : pair.slice(0, cut));
    const value = decode(cut < 0 ? '' : pair.slice(cut + 1));
    if ([...value].length >= 4 && URL_CREDENTIAL.test(name.replace(/[_\-.[\]]/g, ''))) return true;
    return match(ALL, `${name}=${value}`) || longRun(value);
  });
}

export function hasSecret(text: string | null | undefined): boolean {
  if (!text) return false;
  const t = plain(text);
  if (AFTER_HOST.test(t)) return true;
  if (/^\s*https?:\/\/\S+\s*$/i.test(t)) return urlHasSecret(t);
  // {{变量}} 是引用不是内容；夹在话里的地址单独查（文件名常常是很长一串，不能按密钥算）
  const urls: string[] = [];
  const rest = t
    .replace(/\{\{\s*[a-z][a-z0-9_]{0,31}(?:\.[a-z][a-z0-9_]{0,31})?\s*\}\}/g, ' ')
    .replace(/https?:\/\/[\x21-\x7E]+/gi, (u) => {
      urls.push(u.replace(/["'<>),.;]+$/, ''));
      return ' ';
    });
  return urls.some(urlHasSecret) || match(ALL, rest) || longRun(rest);
}

/** 提到了密钥、口令这类词（密码锁、密码柜不算） */
const MENTION = new RegExp(`(?:${WORDS}|凭证)`, 'iu');
export function mentionsSecret(text: string): boolean {
  return MENTION.test(plain(text).replace(/(?:密码|密匙|口令)(?:锁|柜|箱|器)/g, ''));
}

/** 整句只有一串 8 位以上的字母数字 */
export function isBareRun(text: string): boolean {
  const t = plain(text).replace(/^[ \t\r\n"'“”「」。，,.;；!！、]+|[ \t\r\n"'“”「」。，,.;；!！、]+$/g, '');
  return /^(?!https?:\/\/)(?=[\x21-\x7E]*[A-Z0-9])[\x21-\x7E]{8,}$/i.test(t);
}

/** 正打到一半，可能是要写密钥：先不往浏览器里存 */
export function mayHoldSecret(text: string): boolean {
  return (
    hasSecret(text) ||
    mentionsSecret(text) ||
    isBareRun(text) ||
    /凭证|secret|token|key|passw|pwd|authorization|bearer|private|sk-|(?<![a-z0-9])(?:ak|sk)(?![a-z0-9])|AKI|LTAI|AIza|gh[pousr]_|github_pat|glpat|xox|eyJ|:\/\//i.test(
      plain(text),
    ) ||
    /[A-Za-z0-9+/_-]{16,}/.test(plain(text))
  );
}
