export interface FormulaTarget {
  id: string;
  label: string;
  type?: string;
}

export interface FormulaColumnSource {
  id: string;
  name: string;
}

export interface FormulaFieldOption {
  id: string;
  label: string;
  type?: string;
  typeLabel?: string;
}

export interface OpenFormulaInput {
  target: FormulaTarget;
  initialFormulaText?: string;
  initialFormulaMode?: string;
  getColumnSources: () => FormulaColumnSource[];
  getFieldsForSource: (sourceId: string, targetId: string) => FormulaFieldOption[];
}

export interface ApplyFormulaPayload {
  targetFieldId: string;
  formulaText: string;
  formulaMode: string;
}
