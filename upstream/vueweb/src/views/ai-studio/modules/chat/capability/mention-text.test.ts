import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  type MentionTag,
  filterMenu,
  findTrigger,
  fromWire,
  insertPerson,
  rebase,
  segments,
  settleName,
  snapCaret,
  toWire,
  trimmed,
} from './mention-text';

const zhang = { user_id: 1, iam_user_id: 11, name: '张三', label: '张三' };
const at = (text: string, p = zhang): MentionTag => ({
  ...p,
  at: text.indexOf(`@${p.label}`),
  len: p.label.length + 1,
});
const hit = (s: string) => {
  const t = findTrigger(s, s.length);
  return t ? `${t.sign}${t.query}` : null;
};

test('该弹的弹', () => {
  assert.equal(hit('/'), '/');
  assert.equal(hit('帮我 /zj'), '/zj');
  assert.equal(hit('好的，/专家'), '/专家');
  assert.equal(hit('@'), '@');
  assert.equal(hit('让@张'), '@张');
  assert.equal(hit('抄送 @李'), '@李');
});

test('网址、路径、分数、邮箱、代码不弹', () => {
  for (const s of [
    'https:/',
    'https://',
    'https://a.com/b',
    'a/b',
    '1/2',
    'C:/dir',
    '/usr/bin',
    'tom@',
    'tom@qq',
    'a.b-c@ex',
    '`/',
    '```\n@',
    '`a @x',
    '//',
    'x/@',
  ]) {
    assert.equal(hit(s), null, s);
  }
  assert.equal(hit('`code` @张'), '@张');
  assert.equal(hit('/ '), null);
  assert.equal(hit('@张三 '), null);
});

test('光标在中间也按光标前面认', () => {
  assert.deepEqual(findTrigger('让 @张 审批', 4), { sign: '@', at: 2, query: '张' });
  assert.equal(findTrigger('让 @张 审批', 7), null);
});

test('选人：换掉正在打的字，补一个空格', () => {
  const e = insertPerson('让 @张审批', [], 2, 4, zhang);
  assert.equal(e.text, '让 @张三 审批');
  assert.equal(e.caret, 6);
  assert.deepEqual([e.tags[0].at, e.tags[0].len], [2, 3]);
  assert.equal(insertPerson('让 @ 审批', [], 2, 3, zhang).text, '让 @张三 审批');
});

test('前后加字，人跟着挪', () => {
  const t = '让 @张三 审批';
  assert.equal(rebase(t, `请${t}`, [at(t)], 1).tags[0].at, 3);
  assert.equal(rebase(t, `${t}吧`, [at(t)], 9).tags[0].at, 2);
});

test('删一个字，整个人一起没', () => {
  const t = '让 @张三 审批';
  assert.deepEqual(rebase(t, '让 @张 审批', [at(t)], 4), { text: '让  审批', tags: [], caret: 2 });
  assert.equal(rebase(t, '让 张三 审批', [at(t)], 2).text, '让  审批');
});

test('选中一段删掉，碰到的人都没，没碰到的留着', () => {
  const li = { user_id: 2, iam_user_id: 12, name: '李四', label: '李四' };
  const t = '让 @张三 审批 抄送 @李四';
  const e = rebase(t, '让 @批 抄送 @李四', [at(t), at(t, li)], 3);
  assert.equal(e.text, '让 批 抄送 @李四');
  assert.deepEqual(
    e.tags.map((x) => [x.name, x.at]),
    [['李四', 7]],
  );
});

test('两个人一起删', () => {
  const li = { user_id: 2, iam_user_id: 12, name: '李四', label: '李四' };
  const t = '@张三 @李四 审';
  const e = rebase(t, '@张四 审', [at(t), at(t, li)], 2);
  assert.equal(e.text, ' 审');
  assert.equal(e.tags.length, 0);
});

test('整段替换、中间插字', () => {
  const t = '让 @张三 审批';
  assert.deepEqual(rebase(t, 'x', [at(t)], 1), { text: 'x', tags: [], caret: 1 });
  assert.deepEqual(rebase(t, '让 @张x三 审批', [at(t)], 5), {
    text: '让 @张x三 审批',
    tags: [],
    caret: 5,
  });
});

test('光标不停在人名里', () => {
  const t = '让 @张三 审批';
  assert.equal(snapCaret([at(t)], 4, 5), 2);
  assert.equal(snapCaret([at(t)], 3, 2), 5);
  assert.equal(snapCaret([at(t)], 5, 6), 5);
});

test('发送：去空白、按字数算位置', () => {
  const t = '  😀 @张三 审 ';
  const x = trimmed(t, [at(t)]);
  assert.equal(x.text, '😀 @张三 审');
  assert.deepEqual(toWire(x.text, x.tags), [{ user_id: 1, iam_user_id: 11, label: '张三', at: 2 }]);
  assert.deepEqual(fromWire(x.text, [{ at: 2, len: 3 }]), [{ at: 3, len: 3 }]);
});

test('显示分段', () => {
  assert.deepEqual(
    segments('让 @张三 审', [{ at: 2, len: 3 }])
      .map((s) => (s.person ? `[${s.text}]` : s.text))
      .join(''),
    '让 [@张三] 审',
  );
});

test('候选选定后换成 @', () => {
  const p = { ...zhang, label: '张三·生产部' };
  assert.equal(settleName('让张三审批', [], '张三', p).text, '让@张三·生产部 审批');
});

test('菜单按名字、拼音、首字母找', () => {
  const item = (title: string, pinyin: string, initials: string, keywords = '') => ({
    id: title,
    title,
    desc: '',
    action: { type: 'x' },
    enabled: true,
    reason: null,
    cost: null,
    keywords,
    pinyin,
    initials,
  });
  const g = [
    {
      key: 'a',
      title: '',
      hint: null,
      items: [
        item('安全专家', 'anquanzhuanjia', 'aqzj'),
        item('上传附件', 'shangchuanfujian', 'scfj', '文件'),
      ],
    },
  ];
  const names = (q: string) => filterMenu(g, q).flatMap((x) => x.items.map((i) => i.title));
  assert.deepEqual(names('专家'), ['安全专家']);
  assert.deepEqual(names('aq'), ['安全专家']);
  assert.deepEqual(names('ZJ'), ['安全专家']);
  assert.deepEqual(names('shangc'), ['上传附件']);
  assert.deepEqual(names('文件'), ['上传附件']);
  assert.deepEqual(names('zzz'), []);
});
