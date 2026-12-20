/** 字段目录或数据源列表的加载状态。成功返回空列表也是 success。 */
export type DashboardCatalogStatus = 'idle' | 'loading' | 'success' | 'error';

export type FilterFieldChoice = {
  fieldId: string;
  fieldName: string;
  fieldType: string;
};

export type FilterFieldSyncAction = 'wait' | 'keep' | 'init' | 'remap' | 'invalid';

/** loading、success 不重复请求。error 允许下一次受控调用重试，调用方不能在失败回调里立刻再请求。 */
export function shouldRequestFieldCatalog(status: DashboardCatalogStatus | undefined): boolean {
  return status !== 'loading' && status !== 'success';
}

/** 关联数据源的列表和字段目录都成功后，才允许检查筛选字段。 */
export function filterCatalogsReady(input: {
  datasetIds: string[];
  datasetSourceTypes: Array<'form' | 'data_factory' | ''>;
  formCatalogStatus: DashboardCatalogStatus;
  dataFactoryCatalogStatus: DashboardCatalogStatus;
  listedFormIds: readonly string[];
  listedFactoryIds: readonly string[];
  fieldStatus: Record<string, DashboardCatalogStatus | undefined>;
}): boolean {
  if (!input.datasetIds.length) return false;
  return input.datasetIds.every((datasetId, index) => {
    if (!datasetId) return false;
    const sourceType = input.datasetSourceTypes[index] || '';
    const listed =
      sourceType === 'data_factory'
        ? input.dataFactoryCatalogStatus === 'success' && input.listedFactoryIds.includes(datasetId)
        : input.formCatalogStatus === 'success' && input.listedFormIds.includes(datasetId);
    return listed && input.fieldStatus[datasetId] === 'success';
  });
}

/**
 * 已有字段在目录未完成时一律等待。
 * 第一字段只用于确实还没配置字段的新建筛选器。
 */
export function resolveFilterFieldSync(input: {
  ready: boolean;
  /** 用户主动更换关联后为 true。仅查看已有配置时保持原字段编码。 */
  relink?: boolean;
  currentFieldId: string;
  currentFieldName: string;
  currentFieldType: string;
  commonFields: readonly FilterFieldChoice[];
}): { action: FilterFieldSyncAction; fieldId: string } {
  if (!input.ready) return { action: 'wait', fieldId: input.currentFieldId };
  const configured = Boolean(input.currentFieldId.trim() || input.currentFieldName.trim());
  if (!configured) {
    const first = input.commonFields[0];
    return first ? { action: 'init', fieldId: first.fieldId } : { action: 'keep', fieldId: '' };
  }
  const byId = input.commonFields.find((field) => field.fieldId === input.currentFieldId);
  if (byId) return { action: 'keep', fieldId: input.currentFieldId };
  const byName = input.currentFieldName
    ? input.commonFields.find(
        (field) =>
          field.fieldName === input.currentFieldName && field.fieldType === input.currentFieldType,
      )
    : undefined;
  if (!byName) return { action: 'invalid', fieldId: input.currentFieldId };
  if (input.relink) return { action: 'remap', fieldId: byName.fieldId };
  return { action: 'keep', fieldId: input.currentFieldId };
}
