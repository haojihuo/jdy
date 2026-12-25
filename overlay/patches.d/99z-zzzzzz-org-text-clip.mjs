/**
 * 分文件补丁 · 企业名、联系人名太长时也能建成企业库（2026-12-25）
 *   services/company-service/app/Domain/Org/OrgProvisionService.php   3 处：根部门名截到 128，企业改名后同步根部门名也用截过的，创建人姓名截到 64
 *   services/users-service/app/Http/Controllers/AuthController.php    2 处：注册建企业的上限和提示改成 128（原来写 255，和页面、Jdy2IdentityGuard 不一致）
 * 只截写进部门表、成员表的那一份，企业资料里的全名不动。截字规则在 app/Support/Jdy2/TextClip.php（overlay 直接复制）。跑几遍结果一样。
 */
const ORG = 'services/company-service/app/Domain/Org/OrgProvisionService.php';
const AUTH = 'services/users-service/app/Http/Controllers/AuthController.php';
const C = '\\App\\Support\\Jdy2\\TextClip::to';
const OPS = [
  [
    ORG,
    "        $companyName = trim((string) $company->name);\n        if ($companyName === '') {",
    `        $companyName = ${C}((string) $company->name, 128); // jdy2: org_dept.name 最长 128\n        if ($companyName === '') {`
  ],
  [
    ORG,
    "        $oldName = trim($oldName);\n        $newName = trim($newName);\n",
    `        $oldName = ${C}($oldName, 128); // jdy2: 根部门名就是截过的，比对和改名都用截过的\n        $newName = ${C}($newName, 128);\n`
  ],
  [
    ORG,
    "        $contact = trim((string) ($company->contact ?? ''));\n        if ($contact !== '') {",
    `        $contact = ${C}((string) ($company->contact ?? ''), 64); // jdy2: iam_user.display_name 最长 64\n        if ($contact !== '') {`
  ],
  [AUTH, "['bail', 'required', 'string', 'max:255', new CompanyNameSafeRule()]", "['bail', 'required', 'string', 'max:128', new CompanyNameSafeRule()]"],
  [AUTH, "'name.max' => '企业名称长度不能超过 255 个字符',", "'name.max' => '企业名称最多 128 个字，请改短一点',"]
];

export default function orgTextClip({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const [file, search, replacement] of OPS) {
    patchReplaceAll({ file: path.join(newcube, file), marker: replacement, search, replacement, expect: 1 });
  }
}
