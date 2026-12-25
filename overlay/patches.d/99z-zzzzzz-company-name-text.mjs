/**
 * 分文件补丁 · 建企业时名字太长的提示，字数改对：255 → 128（2026-12-23）
 *   vueweb/src/locales/langs/zh-cn.ts、en-us.ts
 * 页面实际按 128 拦（company-name.ts），提示却写 255。跑几遍结果一样。
 */
const OPS = [
  ['zh-cn.ts', "createCompanyNameTooLong: '企业名称长度不能超过 255 个字符',", "createCompanyNameTooLong: '企业名称最多 128 个字，请改短一点',"],
  ['en-us.ts', "createCompanyNameTooLong: 'Company name cannot exceed 255 characters',", "createCompanyNameTooLong: 'Company name cannot exceed 128 characters',"]
];

export default function companyNameText({ vueweb, path, patchReplaceAll }) {
  if (!vueweb) return;
  for (const [file, search, replacement] of OPS) {
    patchReplaceAll({ file: path.join(vueweb, 'src/locales/langs', file), marker: replacement, search, replacement, expect: 1 });
  }
}
