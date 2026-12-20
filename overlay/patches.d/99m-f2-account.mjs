/**
 * 99m-f2-account.mjs —— FD8 修复批 F2（账号、组织与平台员工）对上游的小改动。报告 product/e2e/F2-修复.md。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。marker 一律带 `jdy2-f2:` 前缀，只插 / 定点替换，第二遍「已打过」（幂等）。
 * 逻辑都在 overlay 新文件里，这里只把入口接进上游：
 *
 * 动了上游哪里：
 *   newcube/services/users-service/app/Domain/Auth/CreateEnterpriseService.php
 *        1 处：建企业时联系人缺省 = 创建人姓名（App\Support\Jdy2\CreatorName；创建人不再一律叫「企业管理员」，E01 P2-2）
 *   newcube/services/users-service/tests/Feature/CreateEnterpriseTest.php
 *        3 处：上游测试里的企业名称上限 255 → 128（跟着上面的有意收紧走）
 *   vueweb/src/views/login/modules/company-name.ts
 *        1 处：企业名称上限 255 → 128（与租户库根部门名、users-service Jdy2IdentityGuard 一致；超长会开通失败，E01 P1-3）
 *   vueweb/src/views/org-permission/internal-org/dialog.vue
 *        1 处：导入弹窗说明初始密码 123456 和「重置密码」入口（G3 2026-12-19 按用户规矩：重置 = 恢复初始密码 + 强制改密）
 *   vueweb/src/views/org-permission/internal-org/memberContent.vue
 *        +2 处：成员行「重置密码」按钮（创建人行不显示）与对应 emit
 *   vueweb/src/views/org-permission/internal-org/index.vue
 *        +5 处：引入并挂上 overlay 的 components/jdy2-reset-password-dialog.vue；新增成员成功的提示里说明怎样给新账号初始密码
 *   vueweb/src/views/user-center/change-password/composables/useChangePassword.ts
 *        +2 处：新密码加弱口令校验（utils/jdy2-password-policy.ts，与后端 PasswordPolicy 同一套，E10 P1-5）
 *   vueweb/src/views/user-center/change-password/components/SecurityTipsCard.vue
 *        1 处：提示文案与新规则一致
 *   vueweb/src/views/user-center/personal-center/components/profile/ProfileHeader.vue
 *        +2 处：姓名旁「修改姓名」（overlay 的 jdy2-edit-name.vue，E01 P2-2）
 *
 * 前端几处属于体验修补：锚点不在（上游改过）时只打日志跳过，不让整次更新失败（softPatch / softReplace，同 70-frontend.mjs 的做法）；
 * users-service 那一处同样是体验修补（不改它只是创建人仍叫「企业管理员」），也走 soft。
 */
export default function f2AccountPatches(ctx) {
  const { newcube, vueweb, path, fs, patch, patchReplaceAll } = ctx;

  const softPatch = (opts) => {
    if (!fs.existsSync(opts.file)) return;
    const text = fs.readFileSync(opts.file, 'utf8').replace(/\r\n/g, '\n');
    if (!text.includes(opts.marker) && !text.includes(opts.anchor)) {
      console.log(`  ~ ${opts.file} 里找不到 ${opts.marker} 的锚点，上游改过这一段，跳过（非关键）`);
      return;
    }
    patch(opts);
  };
  const softReplace = (opts) => {
    if (!fs.existsSync(opts.file)) return;
    const text = fs.readFileSync(opts.file, 'utf8').replace(/\r\n/g, '\n');
    if (!text.includes(opts.marker) && !text.includes(opts.search)) {
      console.log(`  ~ ${opts.file} 里找不到 ${opts.marker} 的原文，上游改过这一段，跳过（非关键）`);
      return;
    }
    patchReplaceAll(opts);
  };

  if (newcube) {
    softReplace({
      file: path.join(newcube, 'services', 'users-service', 'app/Domain/Auth/CreateEnterpriseService.php'),
      marker: 'jdy2-f2: creator display name',
      search: "            'contact' => $companyInput['contact'] ?? null,\n",
      replacement:
        "            'contact' => \\App\\Support\\Jdy2\\CreatorName::contact($companyInput['contact'] ?? null, $user), // jdy2-f2: creator display name\n",
      expect: 1,
    });
  }

  if (newcube) {
    // 上游测试按 255 写的上限，跟着改成 128（行为是有意收紧的，见 users Jdy2IdentityGuard::COMPANY_NAME_MAX）
    const ceTest = path.join(newcube, 'services', 'users-service', 'tests/Feature/CreateEnterpriseTest.php');
    softReplace({
      file: ceTest,
      marker: 'jdy2-f2: name max 128 (accept)',
      search: "            'max characters' => [str_repeat('企', 255), str_repeat('企', 255)],\n",
      replacement: "            'max characters' => [str_repeat('企', 128), str_repeat('企', 128)], // jdy2-f2: name max 128 (accept)\n",
      expect: 1,
    });
    softReplace({
      file: ceTest,
      marker: 'jdy2-f2: name max 128 (reject)',
      search: "        $tooLong = '企业名称长度不能超过 255 个字符';\n",
      replacement: "        $tooLong = '企业名称长度不能超过 128 个字符'; // jdy2-f2: name max 128 (reject)\n",
      expect: 1,
    });
    softReplace({
      file: ceTest,
      marker: 'jdy2-f2: name max 128 (129)',
      search: "            'too long' => [str_repeat('企', 256), $tooLong],\n",
      replacement: "            'too long' => [str_repeat('企', 129), $tooLong], // jdy2-f2: name max 128 (129)\n",
      expect: 1,
    });
  }

  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  // ---- 企业名称上限 ----
  softReplace({
    file: src('views/login/modules/company-name.ts'),
    marker: 'jdy2-f2: company name max',
    search: 'export const COMPANY_NAME_MAX_LENGTH = 255;',
    replacement:
      'export const COMPANY_NAME_MAX_LENGTH = 128; // jdy2-f2: company name max（租户库根部门名 varchar(128)；后端 users Jdy2IdentityGuard 同值）',
    expect: 1,
  });

  // ---- 导入弹窗文案 ----
  softReplace({
    file: src('views/org-permission/internal-org/dialog.vue'),
    marker: 'jdy2-f2: import password hint',
    search: '        title="支持 .csv / .xlsx；手机号不存在将自动开户（默认密码 123456，首次登录须改密）。',
    replacement:
      '        data-jdy2="jdy2-f2: import password hint"\n' +
      '        title="支持 .csv / .xlsx；手机号不存在将自动开户（初始密码 123456，首次登录须改密；忘了密码可在成员行点「重置密码」恢复成初始密码）。',
    expect: 1,
  });

  // ---- 成员行「重置密码」 ----
  const memberContent = src('views/org-permission/internal-org/memberContent.vue');
  softPatch({
    file: memberContent,
    marker: 'jdy2-f2: reset password emit',
    anchor: '  bindWechat: [row: MemberItem];\n',
    insert: '  resetPassword: [row: MemberItem]; // jdy2-f2: reset password emit\n',
  });
  softPatch({
    file: memberContent,
    marker: 'jdy2-f2: reset password button',
    anchor: '<ElButton type="primary" link @click="emit(\'editMember\', row)">编辑</ElButton>\n',
    insert:
      '                <ElButton\n' +
      '                  v-if="!row.isCreator"\n' +
      '                  type="primary"\n' +
      '                  link\n' +
      '                  data-jdy2="jdy2-f2: reset password button"\n' +
      '                  @click="emit(\'resetPassword\', row)"\n' +
      '                >\n' +
      '                  重置密码\n' +
      '                </ElButton>\n',
  });

  const orgIndex = src('views/org-permission/internal-org/index.vue');
  softPatch({
    file: orgIndex,
    marker: 'jdy2-f2: reset password import',
    anchor: "import MemberWechatBindDialog from './components/MemberWechatBindDialog.vue';",
    insert:
      "\nimport Jdy2ResetPasswordDialog from './components/jdy2-reset-password-dialog.vue'; // jdy2-f2: reset password import",
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-f2: reset password ref',
    anchor: 'function openCreateMemberDialog() {\n',
    before: true,
    insert:
      '// jdy2-f2: reset password ref\n' +
      'const jdy2ResetDialog = ref<InstanceType<typeof Jdy2ResetPasswordDialog> | null>(null);\n' +
      'function jdy2OpenResetPassword(row: { id: string; name: string }) {\n' +
      '  jdy2ResetDialog.value?.open({ id: row.id, name: row.name });\n' +
      '}\n\n',
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-f2: reset password listener',
    anchor: '      @bind-wechat="handleBindWechat"\n',
    insert: '      @reset-password="jdy2OpenResetPassword" data-jdy2="jdy2-f2: reset password listener"\n',
  });
  softPatch({
    file: orgIndex,
    marker: 'jdy2-f2: reset password dialog',
    anchor: '    <MemberWechatBindDialog\n      v-if="wechatBindTarget"',
    before: true,
    insert: '    <Jdy2ResetPasswordDialog ref="jdy2ResetDialog" data-jdy2="jdy2-f2: reset password dialog" />\n\n',
  });
  softReplace({
    file: orgIndex,
    marker: 'jdy2-f2: created hint',
    search: "      ElMessage.success('新增成员成功');\n",
    replacement:
      "      ElMessage.success({ message: '新增成员成功。新开的账号用手机号和初始密码 123456 登录，首次登录须改密', duration: 6000 }); // jdy2-f2: created hint\n",
    expect: 1,
  });

  // ---- 改密：弱口令 ----
  const changePwd = src('views/user-center/change-password/composables/useChangePassword.ts');
  softPatch({
    file: changePwd,
    marker: 'jdy2-f2: weak password import',
    anchor: "import { $t } from '@/locales';\n",
    insert:
      "import { jdy2PasswordProblem } from '@/utils/jdy2-password-policy'; // jdy2-f2: weak password import\n" +
      'const jdy2PasswordPolicyRule = {\n' +
      "  trigger: 'blur' as const,\n" +
      '  validator: (_rule: unknown, value: unknown, callback: (error?: Error) => void) => {\n' +
      "    const problem = value ? jdy2PasswordProblem(String(value)) : null;\n" +
      '    if (problem) callback(new Error(problem));\n' +
      '    else callback();\n' +
      '  },\n' +
      '};\n',
  });
  softReplace({
    file: changePwd,
    marker: 'jdy2-f2: weak password rule',
    search: '      password: formRules.pwd,\n',
    replacement: '      password: [...formRules.pwd, jdy2PasswordPolicyRule], // jdy2-f2: weak password rule\n',
    expect: 1,
  });
  softReplace({
    file: src('views/user-center/change-password/components/SecurityTipsCard.vue'),
    marker: 'jdy2-f2: tips',
    search: "    text: '不要使用简单密码（如 123456、password 等）',\n",
    replacement: "    text: '必须同时包含字母和数字，不能用 123456、abc123、password 这类简单密码', // jdy2-f2: tips\n",
    expect: 1,
  });

  // ---- 个人中心：修改姓名 ----
  const profileHeader = src('views/user-center/personal-center/components/profile/ProfileHeader.vue');
  softPatch({
    file: profileHeader,
    marker: 'jdy2-f2: edit name import',
    anchor: "import { CircleCheckFilled, Edit } from '@element-plus/icons-vue';\n",
    insert: "import Jdy2EditName from './jdy2-edit-name.vue'; // jdy2-f2: edit name import\n",
  });
  softPatch({
    file: profileHeader,
    marker: 'jdy2-f2: edit name button',
    anchor: '            <span class="profile-hero__tag">{{ role }}</span>\n',
    insert: '            <Jdy2EditName :name="name" data-jdy2="jdy2-f2: edit name button" />\n',
  });
}
