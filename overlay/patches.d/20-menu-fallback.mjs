/**
 * jdy2：菜单模板表空着（没初始化、被清空、全部停用）时，上游会给所有人一份写死的完整菜单，里面没有任何权限规则；
 * 数据工厂、认证材料、二维码这几处守卫是按「有没有这个菜单」放行的，等于对普通员工全放开。
 * 改成：备用菜单只给企业超管（好让他们还能进来处理），其他人没有菜单。模板表正常时一个字不变。
 */
export default function menuFallbackPatches({ newcube, path, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'backend/app/Domain/Menus/MenuAssemblyService.php'),
    marker: 'jdy2: menu fallback closed',
    anchor: "            Log::warning('menu_assembly.empty_template_fallback');\n",
    insert:
      '            // jdy2: menu fallback closed —— 备用菜单不带权限规则，只给企业超管\n' +
      '            if (! $this->isCurrentCompanySuperAdmin($companyId, (int) $platformUserId)) {\n' +
      '                return [];\n' +
      '            }\n',
  });
}
