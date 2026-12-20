/**
 * FD8 修复 F2（E01 P2-1 / E10 P1-5）：新密码强度规则，与 users-service 的 App\Support\Jdy2\PasswordPolicy 同一套。
 * 格式仍是 6–18 位字母 / 数字 / 下划线；另外必须同时有字母和数字，不能是重复字符、连续字符或常见弱口令。
 */
export const JDY2_PASSWORD_HINT =
  '密码需 6–18 位，只能是字母、数字、下划线，且必须同时包含字母和数字；不能用 123456、abc123、password 这类常见密码';

const COMMON = new Set([
  'password', 'passw0rd', 'password1', 'password123', 'qwerty', 'qwerty123', 'qwe123', 'qwer1234', 'asdf1234', 'asd123',
  'abc123', 'abc1234', 'abc12345', 'abcd1234', 'a123456', 'a1234567', 'a12345678', 'aa123456', 'a1b2c3', 'a1b2c3d4',
  '123456a', '123456abc', '1234abcd', '123abc', '1q2w3e', '1q2w3e4r', '1qaz2wsx', 'zxcvbnm123', 'iloveyou1',
  'admin123', 'admin888', 'root123', 'test123', 'woaini1314', 'aaa111', 'abc123456', 'qq123456', 'a11111', 'a111111',
]);

function isDigit(c: string) {
  return c >= '0' && c <= '9';
}

function isSequence(s: string): boolean {
  if (s.length < 3) return false;
  return [1, -1].some(step => {
    for (let i = 1; i < s.length; i += 1) {
      const a = s[i - 1];
      const b = s[i];
      if (isDigit(a) !== isDigit(b) || b.charCodeAt(0) - a.charCodeAt(0) !== step) return false;
    }
    return true;
  });
}

/** null = 合格；否则返回给用户看的原因（与后端文案一致） */
export function jdy2PasswordProblem(password: string): string | null {
  if (!/^\w{6,18}$/.test(password)) return '密码需 6–18 位，只能是字母、数字、下划线';
  if (!/[A-Za-z]/.test(password) || !/\d/.test(password)) return '密码必须同时包含字母和数字';
  const lower = password.toLowerCase();
  if (COMMON.has(lower) || /^(.)\1+$/.test(lower) || isSequence(lower)) {
    return '密码太简单（如 123456、abc123、password 这类常见密码），请换一个';
  }
  return null;
}
