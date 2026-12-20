import assert from 'node:assert/strict';
import test from 'node:test';
import { jdy2PasswordProblem } from './jdy2-password-policy';

/** 与 users-service tests/Unit/Jdy2PasswordPolicyTest 同一组样例：前后端判定必须一致 */
test('F2 弱口令：拒绝', () => {
  for (const p of ['123456', '12345678', 'abcdef', 'abc123', 'ABC123', 'password', 'Password1', 'a123456', 'qwerty123', 'aaaaaa', '111111', '654321', 'abc', '密码abc123', 'abc 123', 'abcdefghij1234567890']) {
    assert.notEqual(jdy2PasswordProblem(p), null, p);
  }
});

test('F2 弱口令：通过', () => {
  for (const p of ['Jdy2fix88', 'k7m3p9q2', 'hello_2026', 'Zx9_wq81']) {
    assert.equal(jdy2PasswordProblem(p), null, p);
  }
});
