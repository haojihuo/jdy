export type ContractFormMode = 'add' | 'edit' | 'view';

export type ContractStatus = 'active' | 'draft' | 'expired';
export type PaymentStatus = 'paid' | 'unpaid' | 'partial';

export interface CompanyContractFormModel {
  id: number | null;
  company_name: string;
  plan_name: string;
  contract_no: string;
  status: ContractStatus;
  payment_status: PaymentStatus;
  contract_amount: number | null;
  plan_changed_at: string | null;
  started_at: string | null;
  expires_at: string | null;
  signed_at: string | null;
  planned_payment_at: string | null;
  contract_file_id: number | null;
  contract_file_url: string | null;
  payment_method: string | null;
  payment_date: string | null;
  payment_amount: number | null;
  payment_voucher_file_id: number | null;
  payment_voucher_url: string | null;
  remark: string;
}
