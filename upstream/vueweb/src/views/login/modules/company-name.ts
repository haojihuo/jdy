export const COMPANY_NAME_MAX_LENGTH = 128; // jdy2-f2: company name max（租户库根部门名 varchar(128)；后端 users Jdy2IdentityGuard 同值）

export type CompanyNameInvalidReason = 'empty' | 'too_long' | 'unsafe';

export type CompanyNameValidation =
  | { ok: true; name: string }
  | { ok: false; reason: CompanyNameInvalidReason };

const NAMED_ENTITIES: Record<string, string> = {
  amp: '&',
  apos: "'",
  colon: ':',
  equals: '=',
  gt: '>',
  lt: '<',
  newline: '\n',
  quot: '"',
  sol: '/',
  tab: '\t',
};

export function validateCompanyName(input: string): CompanyNameValidation {
  const name = input.trim();
  if (name === '') {
    return { ok: false, reason: 'empty' };
  }
  if (Array.from(name).length > COMPANY_NAME_MAX_LENGTH) {
    return { ok: false, reason: 'too_long' };
  }
  for (const candidate of candidates(name)) {
    if (isUnsafe(candidate)) {
      return { ok: false, reason: 'unsafe' };
    }
  }
  return { ok: true, name };
}

function candidates(value: string): string[] {
  const seeds = [value];
  const urlDecoded = rawUrlDecode(value);
  if (urlDecoded !== value) {
    seeds.push(urlDecoded);
  }

  const found: string[] = [];
  for (const seed of seeds) {
    let current = seed;
    found.push(current);
    for (let i = 0; i < 3; i += 1) {
      const decoded = decodeHtmlEntitiesOnce(current);
      if (decoded === current) break;
      found.push(decoded);
      current = decoded;
    }
  }

  return [...new Set(found)];
}

function rawUrlDecode(value: string): string {
  if (!/%[0-9A-Fa-f]{2}/.test(value)) return value;
  try {
    return decodeURIComponent(value);
  } catch {
    return value.replace(/%([0-9A-Fa-f]{2})/g, (_full, hex: string) =>
      String.fromCharCode(Number.parseInt(hex, 16)),
    );
  }
}

function decodeHtmlEntitiesOnce(value: string): string {
  return value.replace(/&(#x[0-9a-fA-F]+|#\d+|[a-zA-Z][a-zA-Z0-9]+);/g, (full, body: string) => {
    if (body.startsWith('#x') || body.startsWith('#X')) {
      return fromCode(Number.parseInt(body.slice(2), 16)) ?? full;
    }
    if (body.startsWith('#')) {
      return fromCode(Number.parseInt(body.slice(1), 10)) ?? full;
    }
    return NAMED_ENTITIES[body] ?? full;
  });
}

function fromCode(code: number): string | null {
  if (!Number.isInteger(code) || code < 0 || code > 0x10ffff) return null;
  if (code >= 0xd800 && code <= 0xdfff) return null;
  return String.fromCodePoint(code);
}

function isUnsafe(value: string): boolean {
  return (
    /[\p{Cc}\p{Cf}]/u.test(value) ||
    /<\s*\/?\s*script\b/iu.test(value) ||
    /<\s*\/?\s*[a-zA-Z!][^>]*>/u.test(value) ||
    /javascript\s*:/iu.test(value) ||
    /data\s*:\s*text\/html/iu.test(value) ||
    /\bon[a-z]+\s*=/iu.test(value)
  );
}
