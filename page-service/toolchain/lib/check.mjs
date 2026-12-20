// 页面源码的自检：只看、不执行。脚本和模板里的表达式都按语法树查，不是按字符串找。
import { parse as babelParse, parseExpression } from '@babel/parser';
import {
  ALLOWED_IMPORTS,
  FORBIDDEN_GLOBALS,
  FORBIDDEN_NAMES,
  FORBIDDEN_TAGS,
  SOURCE_FUNCTIONS,
  SOURCE_METHODS,
  URL_ATTRS,
} from './rules.mjs';

const own = (table, name) => (Object.prototype.hasOwnProperty.call(table, name) ? table[name] : null);

/**
 * @typedef {{line: number|null, column: number|null, rule: string, message: string}} Problem
 * @typedef {{problems: Problem[], sources: Set<string>, used: Set<string>, where?: string}} Ctx
 */

function report(ctx, node, rule, message) {
  const loc = node && node.loc ? node.loc.start : null;
  ctx.problems.push({
    line: ctx.fixedLine ?? (loc ? loc.line : null),
    column: ctx.fixedLine != null ? null : loc ? loc.column + 1 : null,
    rule,
    message: ctx.where ? `${ctx.where}${message}` : message,
  });
}

/** 字符串字面量（或没有插值的模板字符串）的值；别的回 null。 */
function literalText(node) {
  if (!node) return null;
  if (node.type === 'StringLiteral') return node.value;
  if (node.type === 'TemplateLiteral' && node.expressions.length === 0) return node.quasis.map((q) => q.value.cooked ?? '').join('');
  return null;
}

/** 这个标识符是不是只是个名字（属性名、对象的键、方法名），不是在引用一个变量。 */
function isPlainName(parent, key, node) {
  if (!parent) return false;
  switch (parent.type) {
    case 'MemberExpression':
    case 'OptionalMemberExpression':
      return key === 'property' && !parent.computed;
    case 'ObjectProperty':
      // { document: 1 } 是名字；{ document }（简写）是在引用变量
      return key === 'key' && !parent.computed && !parent.shorthand;
    case 'ObjectMethod':
    case 'ClassMethod':
    case 'ClassProperty':
    case 'ClassPrivateMethod':
    case 'TSPropertySignature':
    case 'TSMethodSignature':
      return key === 'key' && !parent.computed;
    case 'LabeledStatement':
    case 'BreakStatement':
    case 'ContinueStatement':
      return true;
    default:
      return false;
  }
}

function checkSourceCall(ctx, node) {
  const callee = node.callee;
  let what = null;
  if (callee.type === 'Identifier' && SOURCE_FUNCTIONS.has(callee.name)) {
    what = `${callee.name}()`;
  } else if (
    (callee.type === 'MemberExpression' || callee.type === 'OptionalMemberExpression') &&
    !callee.computed &&
    callee.object.type === 'Identifier' &&
    callee.object.name === 'sdk' &&
    callee.property.type === 'Identifier' &&
    SOURCE_METHODS.has(callee.property.name)
  ) {
    what = `sdk.${callee.property.name}()`;
  }
  if (!what) return;
  const first = node.arguments[0];
  const name = literalText(first);
  if (name === null) {
    report(ctx, first ?? node, 'source-name-literal', `${what} 的第一个参数要直接写数据源的名字（一个字符串），不能是变量或拼出来的`);
    return;
  }
  if (!ctx.sources.has(name)) {
    const known = [...ctx.sources];
    report(ctx, first, 'unknown-source', `数据清单里没有名叫 ${name} 的数据源${known.length ? `（清单里有：${known.join('、')}）` : '（清单是空的）'}`);
    return;
  }
  ctx.used.add(name);
}

/** 是不是 sdk.<名字>(…) 这样的调用。 */
function isSdkCall(node, method) {
  const callee = node.callee;
  return (
    (callee.type === 'MemberExpression' || callee.type === 'OptionalMemberExpression') &&
    !callee.computed &&
    callee.object.type === 'Identifier' &&
    callee.object.name === 'sdk' &&
    callee.property.type === 'Identifier' &&
    callee.property.name === method
  );
}

/** 对象字面量里名叫 name 的那一项（{ source: 'x' }、{ 'source': 'x' }、简写 { source } 都算）；没有回 null。 */
function propertyOf(objectNode, name) {
  for (const p of objectNode.properties) {
    if (p.type !== 'ObjectProperty' || p.computed) continue;
    const key = p.key.type === 'Identifier' ? p.key.name : p.key.type === 'StringLiteral' ? p.key.value : null;
    if (key === name) return p;
  }
  return null;
}

/**
 * sdk.open({ source: 'x', record: … })：数据源的名字要直接写、要在清单里；要打开一条记录必须说是哪个数据源的。
 * 参数不是直接写出来的对象（传了个变量）这里看不出来，运行时由平台按清单再核一遍。
 */
function checkOpenCall(ctx, node) {
  if (!isSdkCall(node, 'open')) return;
  const target = node.arguments[0];
  if (!target || target.type !== 'ObjectExpression') return;
  if (target.properties.some((p) => p.type === 'SpreadElement')) return;
  const source = propertyOf(target, 'source');
  const record = propertyOf(target, 'record');
  const column = propertyOf(target, 'column');
  if (!source) {
    if (record) {
      report(ctx, record, 'open-record-source', "要打开一条记录，写 sdk.open({ source: '数据源名字', record: 行的 _id })——说数据源的名字，不要写栏目号");
    } else if (!column) {
      report(ctx, target, 'open-target', "sdk.open() 没有说要打开什么：sdk.open({ source: '数据源名字', record: 行的 _id })，或者 sdk.open({ column: 栏目号 })");
    }
    return;
  }
  const name = literalText(source.value);
  if (name === null) {
    report(ctx, source.value, 'source-name-literal', 'sdk.open() 的 source 要直接写数据源的名字（一个字符串），不能是变量或拼出来的');
    return;
  }
  // 数据源是表单的还是数据流的，编译这里不知道（只收到名字）；写了数据流的，运行时平台会回错
  if (!ctx.sources.has(name)) {
    const known = [...ctx.sources];
    report(ctx, source.value, 'unknown-source', `数据清单里没有名叫 ${name} 的数据源${known.length ? `（清单里有：${known.join('、')}）` : '（清单是空的）'}`);
    return;
  }
  ctx.used.add(name);
}

function visit(ctx, node, parent, key) {
  if (!node || typeof node.type !== 'string') return;

  switch (node.type) {
    case 'ImportDeclaration':
    case 'ExportAllDeclaration':
    case 'ExportNamedDeclaration': {
      const from = node.source ? node.source.value : null;
      if (from !== null && own(ALLOWED_IMPORTS, from) === null) {
        report(ctx, node.source, 'import', `不能引入 ${from}，只能从 ${Object.keys(ALLOWED_IMPORTS).join('、')} 引入`);
      }
      break;
    }
    case 'ImportExpression':
    case 'Import':
      report(ctx, node, 'dynamic-import', '不能用 import() 现加载模块');
      break;
    case 'Identifier':
    case 'JSXIdentifier': {
      const hard = own(FORBIDDEN_NAMES, node.name);
      if (hard !== null) {
        report(ctx, node, 'forbidden-api', `不能用 ${node.name}：${hard}`);
      } else if (!isPlainName(parent, key, node)) {
        const soft = own(FORBIDDEN_GLOBALS, node.name);
        if (soft !== null) report(ctx, node, 'global-access', soft);
      }
      break;
    }
    case 'StringLiteral': {
      // obj['fetch'] 这种写法
      const computedKey =
        parent &&
        ((parent.type === 'MemberExpression' || parent.type === 'OptionalMemberExpression') && key === 'property' && parent.computed);
      if (computedKey) {
        const hard = own(FORBIDDEN_NAMES, node.value);
        if (hard !== null) report(ctx, node, 'forbidden-api', `不能用 ${node.value}：${hard}`);
      }
      break;
    }
    case 'CallExpression':
    case 'OptionalCallExpression':
      checkSourceCall(ctx, node);
      checkOpenCall(ctx, node);
      break;
    default:
      break;
  }

  for (const k of Object.keys(node)) {
    if (k === 'loc' || k === 'start' || k === 'end' || k === 'extra' || k === 'leadingComments' || k === 'trailingComments' || k === 'innerComments') {
      continue;
    }
    const child = node[k];
    if (Array.isArray(child)) {
      for (const c of child) if (c && typeof c.type === 'string') visit(ctx, c, node, k);
    } else if (child && typeof child.type === 'string') {
      visit(ctx, child, node, k);
    }
  }
}

function plugins(ts) {
  return ts ? ['typescript'] : [];
}

/**
 * 查一段脚本。
 * @param {string} code
 * @param {{sources: Set<string>, used: Set<string>, problems: Problem[], ts?: boolean, startLine?: number, where?: string, fixedLine?: number}} opts
 */
export function checkScript(code, opts) {
  let ast;
  try {
    ast = babelParse(code, {
      sourceType: 'module',
      startLine: opts.startLine ?? 1,
      plugins: plugins(opts.ts),
      errorRecovery: false,
    });
  } catch (e) {
    opts.problems.push({
      line: opts.fixedLine ?? (e.loc ? e.loc.line : null),
      column: opts.fixedLine != null ? null : e.loc ? e.loc.column + 1 : null,
      rule: 'syntax',
      message: `${opts.where ?? ''}脚本有语法错误：${String(e.message).replace(/\s*\(\d+:\d+\)\s*$/, '')}`,
    });
    return;
  }
  visit(opts, ast.program, null, null);
}

/** 模板里的一个表达式。v-for、v-slot、带分号的事件处理不是普通表达式，换几种包法试。 */
function checkTemplateExpression(text, ctx, line, forSource) {
  const sub = { ...ctx, fixedLine: line, where: '模板里' };
  const candidates = forSource != null ? [forSource] : [text, `()=>{${text}}`, `(${text})=>0`];
  for (const code of candidates) {
    let ast;
    try {
      ast = parseExpression(code, { plugins: plugins(ctx.ts) });
    } catch {
      continue;
    }
    visit(sub, ast, null, null);
    return;
  }
  // 哪种都解析不了（编译那一步会报语法错）：至少按词把不许用的名字找出来
  for (const name of Object.keys(FORBIDDEN_NAMES)) {
    if (new RegExp(`(^|[^\\w$])${name}([^\\w$]|$)`).test(text)) {
      ctx.problems.push({ line, column: null, rule: 'forbidden-api', message: `模板里不能用 ${name}：${FORBIDDEN_NAMES[name]}` });
    }
  }
}

function checkUrlValue(ctx, node, attr, value) {
  const v = value.trim();
  if (/^\s*(javascript|vbscript)\s*:/i.test(v)) {
    report(ctx, node, 'external-url', `${attr} 里不能写 javascript: 地址，点了要做的事写成 @click`);
    return;
  }
  if (attr === 'href' || attr === 'xlink:href') {
    if (v !== '' && !v.startsWith('#')) {
      report(ctx, node, 'external-url', '页面里不能放链接，要打开平台里的栏目用 sdk.open()');
    }
    return;
  }
  if (/^(https?:)?\/\//i.test(v) || /^(data|blob|file|ftp)\s*:/i.test(v) || v.startsWith('/')) {
    report(ctx, node, 'external-url', `${attr} 不能写死地址：表单里的图片用 sdk.images(值) 拿地址，别处的图片放不进来`);
  }
}

/**
 * 查模板。ast 是 @vue/compiler-sfc 给的 descriptor.template.ast（行号是整份源码里的行号）。
 */
export function checkTemplate(ast, ctx) {
  const walk = (node) => {
    if (!node) return;
    switch (node.type) {
      case 1: {
        // ELEMENT
        const tag = String(node.tag).toLowerCase();
        if (FORBIDDEN_TAGS.has(tag)) {
          report(ctx, node, 'forbidden-tag', `模板里不能用 <${node.tag}> 标签`);
        }
        for (const prop of node.props ?? []) {
          if (prop.type === 6) {
            // 普通属性
            const name = String(prop.name).toLowerCase();
            if (/^on/i.test(name)) {
              report(ctx, prop, 'forbidden-api', `不能写 ${prop.name}="…" 这种内联事件，用 @${name.slice(2)}`);
            } else if (URL_ATTRS.has(name) && prop.value) {
              checkUrlValue(ctx, prop, prop.name, prop.value.content);
            }
          } else if (prop.type === 7) {
            // 指令
            if (prop.name === 'html') {
              report(ctx, prop, 'v-html', '不能用 v-html，文字用 {{ }}，要换行、加粗用标签和样式');
            }
            const argName = prop.arg && prop.arg.type === 4 && prop.arg.isStatic ? String(prop.arg.content).toLowerCase() : null;
            if (prop.name === 'bind' && argName && (argName === 'innerhtml' || argName === 'outerhtml' || argName === 'srcdoc')) {
              report(ctx, prop, 'v-html', `不能绑定 ${prop.arg.content}`);
            }
            if (prop.arg && prop.arg.type === 4 && !prop.arg.isStatic) {
              checkTemplateExpression(prop.arg.content, ctx, prop.arg.loc.start.line);
            }
            if (prop.exp && prop.exp.type === 4 && prop.exp.content.trim() !== '') {
              const forSource = prop.name === 'for' && prop.forParseResult ? prop.forParseResult.source.content : null;
              checkTemplateExpression(prop.exp.content, ctx, prop.exp.loc.start.line, forSource);
              const lit = prop.name === 'bind' && argName && URL_ATTRS.has(argName) ? prop.exp.content.trim().match(/^(['"`])([^'"`$]*)\1$/) : null;
              if (lit) checkUrlValue(ctx, prop, argName, lit[2]);
            }
          }
        }
        for (const c of node.children ?? []) walk(c);
        break;
      }
      case 5: // {{ }}
        if (node.content && node.content.type === 4) {
          checkTemplateExpression(node.content.content, ctx, node.content.loc.start.line);
        }
        break;
      case 0: // ROOT
        for (const c of node.children ?? []) walk(c);
        break;
      default:
        break;
    }
  };
  walk(ast);
}

/** 查样式：不能引外面的样式、不能引站外的图。 */
export function checkStyle(css, startLine, problems) {
  const lines = css.split('\n');
  lines.forEach((text, i) => {
    const line = startLine + i;
    if (/@import\b/i.test(text)) {
      problems.push({ line, column: null, rule: 'style', message: '样式里不能用 @import' });
    }
    const re = /url\(\s*(['"]?)([^'")]*)\1\s*\)/gi;
    let m;
    while ((m = re.exec(text)) !== null) {
      if (!/^data:image\//i.test(m[2].trim()) && !m[2].trim().startsWith('#')) {
        problems.push({ line, column: null, rule: 'style', message: '样式里的 url() 不能引外面的文件（背景用颜色、渐变，或者 data: 开头的小图）' });
      }
    }
    if (/expression\s*\(|behavior\s*:|-moz-binding/i.test(text)) {
      problems.push({ line, column: null, rule: 'style', message: '样式里有不允许的写法' });
    }
  });
}
