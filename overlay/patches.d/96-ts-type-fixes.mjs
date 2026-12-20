/**
 * 96-ts-type-fixes.mjs —— 平台后台第三波 Y4（契约 product/24 F8）：vue-tsc 类型清理（只改类型，不改运行行为）。
 * 交接单 product/admin-handoff/Y4.md §1.3 有逐条清单与「为什么不改变运行行为」的说明。
 *
 * 与其它补丁不同，这里是「软补丁」：锚点不在（上游改了这一段）就打印「~ 跳过」并继续，**不记失败**——
 * 类型修复没打上只会让 vue-tsc 多几条报错，不影响构建与运行，不值得让每日更新回滚。
 * 只改 .d.ts 里的类型声明、以及 .ts 里函数形参的类型标注（编译后被擦除，生成的 JS 不变）。marker 一律 `jdy2-typefix: Y4`。
 *
 * 动了上游哪里：
 *   src/typings/app.d.ts
 *     App.I18n.Schema 补齐语言包里早已存在、但类型里漏声明的键（zh-cn / en-us 两份语言包都有，取值不动）：
 *       page.login.common.loginAccountPlaceholder；page.login.pwdLogin 的选公司 / 建企业 15 个键；
 *       page.login.register.successCreateEnterprise；form.loginAccount（FormMsg）。
 *     → 消掉 locales/langs/{zh-cn,en-us}.ts 各 4 条 TS2353、hooks/common/form.ts 2 条、views/login/modules/pwd-login.vue 8 条、
 *       code-login.vue 1 条 TS2345 / TS2769（共 19 条）。
 *   src/views/form-designer/modules/runtime/dev-fixture.ts
 *     createDemoBasicFieldsModel 的形参类型：键从「字段 id 值」（field_name…）改为「demoFieldIds 的键」（name…），
 *     与函数体（values.name …）和全部调用方（form-runtime.dev-demo.vue、form-runtime-chain.test.ts 传的都是 name…）一致。
 *     → 消掉 dev-fixture.ts 20 条 TS2339/TS2353、form-runtime.dev-demo.vue 1 条 TS2353（共 21 条）。
 */
export default function tsTypeFixes(ctx) {
  const { vueweb, path, fs, checkOnly } = ctx;
  if (!vueweb) return;

  const MARK = 'jdy2-typefix: Y4';

  /** 软替换：已打过 → 跳过；锚点恰好出现一次 → 替换；否则打印原因跳过（不记失败） */
  function soft({ file, id, search, replacement }) {
    const full = path.join(vueweb, file);
    if (!fs.existsSync(full)) {
      console.log(`  ~ 跳过（文件不在）${file} [${id}]`);
      return;
    }
    let text = fs.readFileSync(full, 'utf8');
    const marker = `${MARK} ${id}`;
    if (text.includes(marker)) {
      console.log(`  = 已打过  ${file} [${id}]`);
      return;
    }
    let s = search;
    let r = replacement;
    if (text.includes('\r\n')) {
      s = s.replace(/\n/g, '\r\n');
      r = r.replace(/\n/g, '\r\n');
    }
    const count = text.split(s).length - 1;
    if (count !== 1) {
      console.log(`  ~ 跳过（锚点出现 ${count} 次，上游可能已改）${file} [${id}]`);
      return;
    }
    if (!r.includes(marker)) {
      console.log(`  ~ 跳过（替换文本缺 marker，补丁写错）${file} [${id}]`);
      return;
    }
    text = text.replace(s, r);
    if (!checkOnly) fs.writeFileSync(full, text);
    console.log(`  + 已打上  ${file} [${id}]${checkOnly ? '（仅检查）' : ''}`);
  }

  const appDts = 'src/typings/app.d.ts';
  soft({
    file: appDts,
    id: 'i18n login.common',
    search: '            userNamePlaceholder: string;\n            phonePlaceholder: string;\n',
    replacement:
      '            userNamePlaceholder: string;\n' +
      `            loginAccountPlaceholder: string; // ${MARK} i18n login.common\n` +
      '            phonePlaceholder: string;\n',
  });
  soft({
    file: appDts,
    id: 'i18n login.pwdLogin',
    search:
      '          pwdLogin: {\n            title: string;\n            forgetPassword: string;\n            register: string;\n' +
      '            superAdmin: string;\n            admin: string;\n            user: string;\n',
    replacement:
      '          pwdLogin: {\n            title: string;\n            forgetPassword: string;\n            register: string;\n' +
      '            superAdmin: string;\n            admin: string;\n            user: string;\n' +
      `            // ${MARK} i18n login.pwdLogin：选公司 / 建企业（语言包里已有）\n` +
      '            selectCompanyTitle: string;\n' +
      '            selectCompanyPlaceholder: string;\n' +
      '            selectCompanyRequired: string;\n' +
      '            selectCompanyHint: string;\n' +
      '            loginWithCompany: string;\n' +
      '            noCompanyAvailable: string;\n' +
      '            createCompanyTitle: string;\n' +
      '            createCompanySubtitle: string;\n' +
      '            createCompanyNamePlaceholder: string;\n' +
      '            createCompanyNameRequired: string;\n' +
      '            createCompanyNameInvalid: string;\n' +
      '            createCompanyNameTooLong: string;\n' +
      '            createAndLogin: string;\n' +
      '            createCompany: string;\n' +
      '            provisionNotReady: string;\n',
  });
  soft({
    file: appDts,
    id: 'i18n login.register',
    search:
      '          register: {\n            title: string;\n            agreement: string;\n            protocol: string;\n            policy: string;\n',
    replacement:
      '          register: {\n            title: string;\n            agreement: string;\n            protocol: string;\n            policy: string;\n' +
      `            successCreateEnterprise: string; // ${MARK} i18n login.register\n`,
  });
  soft({
    file: appDts,
    id: 'i18n form.loginAccount',
    search: '      form: {\n        required: string;\n        userName: FormMsg;\n',
    replacement:
      '      form: {\n        required: string;\n        userName: FormMsg;\n' +
      `        loginAccount: FormMsg; // ${MARK} i18n form.loginAccount\n`,
  });

  soft({
    file: 'src/views/form-designer/modules/runtime/dev-fixture.ts',
    id: 'dev-fixture values keys',
    search: '  values: Partial<Record<(typeof demoFieldIds)[keyof typeof demoFieldIds], unknown>> = {},\n',
    replacement: `  values: Partial<Record<keyof typeof demoFieldIds, unknown>> = {}, // ${MARK} dev-fixture values keys\n`,
  });
}
