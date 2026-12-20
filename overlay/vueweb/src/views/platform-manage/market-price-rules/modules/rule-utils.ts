/** 作用域摘要（列表也用） */
export function scopeSummary(scope: Record<string, any> | null | undefined, categories: { id: number; name: string }[] = []): string {
  if (!scope || !Object.keys(scope).length) return '全部';
  const parts: string[] = [];
  const s = scope as Record<string, any>;
  const cat = (ids: any[]) => ids.map((id) => categories.find((c) => c.id === Number(id))?.name ?? `#${id}`).join('、');
  if (s.category_ids?.length) parts.push(`类目：${cat(s.category_ids)}`);
  if (s.product_types?.length) parts.push(`类型：${s.product_types.join('、')}`);
  if (s.template_subtypes?.length) parts.push(`模板：${s.template_subtypes.join('、')}`);
  if (s.bundle_kind) parts.push(`组合：${s.bundle_kind}`);
  if (s.partner_role_types?.length) parts.push(`角色：${s.partner_role_types.join('、')}`);
  if (s.partner_plan_ids?.length) parts.push(`套餐：${s.partner_plan_ids.join('、')}`);
  if (s.partner_levels?.length) parts.push(`等级：${s.partner_levels.join('、')}`);
  if (s.score_bands?.length) parts.push(`评分档：${s.score_bands.join('、')}`);
  if (s.region_codes?.length) parts.push(`地区：${s.region_codes.join('、')}`);
  if (s.industry_codes?.length) parts.push(`行业：${s.industry_codes.join('、')}`);
  if (s.partner_id) parts.push(`伙伴 #${s.partner_id}`);
  if (s.product_id) parts.push(`商品 #${s.product_id}`);
  return parts.join('；') || '全部';
}
