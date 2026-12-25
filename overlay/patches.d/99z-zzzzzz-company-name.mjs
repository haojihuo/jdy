/**
 * 分文件补丁 · 企业名最多 128 个字（2026-12-23）
 *   services/company-service/app/Http/Controllers/CompaniesController.php   2 处：建企业、改名
 *   services/company-service/app/Http/Controllers/CompanyCertController.php 1 处：企业认证（通过后会用执照上的名字改名）
 * 规则和提示在 app/Support/Jdy2/CompanyNameLimit.php（overlay 直接复制）。跑几遍结果一样。
 */
const COMPANIES = 'services/company-service/app/Http/Controllers/CompaniesController.php';
const CERT = 'services/company-service/app/Http/Controllers/CompanyCertController.php';
const L = '\\App\\Support\\Jdy2\\CompanyNameLimit';
const OPS = [
  [
    COMPANIES,
    "            'name' => 'required|string|max:255',",
    `            'name' => ['required', 'string', ${L}::rule()], // jdy2-xq: name limit`
  ],
  [
    COMPANIES,
    "            'creator_user_id' => 'sometimes|nullable|integer|min:1',\n        ], $this->wechatConfigRules()));",
    `            'creator_user_id' => 'sometimes|nullable|integer|min:1',\n        ], $this->wechatConfigRules()), ${L}::MESSAGES);`
  ],
  [
    COMPANIES,
    "            'name' => 'sometimes|string|max:255',",
    `            'name' => ['sometimes', 'string', ${L}::rule($request->input('name'), $company)], // jdy2-xq: name limit`
  ],
  [
    COMPANIES,
    "            'address' => 'sometimes|nullable|string|max:512',\n        ], $this->wechatConfigRules()));\n\n        $company = $this->companies->update($company, $data);",
    `            'address' => 'sometimes|nullable|string|max:512',\n        ], $this->wechatConfigRules()), ${L}::MESSAGES);\n\n        $company = $this->companies->update($company, $data);`
  ],
  [
    CERT,
    "            'company_name' => 'required|string|max:255',",
    `            'company_name' => ['required', 'string', ${L}::rule($request->input('company_name'), \\App\\Models\\Company::query()->find($companyId))], // jdy2-xq: name limit`
  ],
  [
    CERT,
    "        ], [\n            'credit_code.max' => '营业执照编号最多18位',",
    `        ], [\n            ...${L}::MESSAGES,\n            'credit_code.max' => '营业执照编号最多18位',`
  ]
];

export default function companyName({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const [file, search, replacement] of OPS) {
    patchReplaceAll({ file: path.join(newcube, file), marker: replacement, search, replacement, expect: 1 });
  }
}
