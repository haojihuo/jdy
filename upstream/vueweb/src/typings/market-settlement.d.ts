/**
 * 应用市场 · 伙伴结算（MF2）前端类型。后端 MH（billing-service）已交付，字段照
 * StatementService::present / SettlementService::presentItem、summary / DebtService::present / StatementService::presentOp / MarketRefundService::present。
 */
declare namespace Api {
  namespace MarketSettlement {
    type AnyRec = Record<string, any>;

    interface Summary {
      partner_subject_id: number;
      pending_cents: number;
      on_hold_cents: number;
      due_cents: number;
      disputed_cents: number;
      in_statement_unpaid_cents: number;
      retention_cents: number;
      /** F3：冷静期内还没出单的分销佣金代扣（≤ 0，已计入 unsettled_cents） */
      dist_deduct_waiting_cents?: number;
      unsettled_cents: number;
      debt_cents: number;
      overdue_debt_cents: number;
      net_receivable_cents: number;
      has_overdue_debt: boolean;
      [k: string]: any;
    }

    type ItemStatus = 'PENDING' | 'ON_HOLD' | 'DUE' | 'IN_STATEMENT' | 'DISPUTED' | 'SETTLED' | 'VOID' | string;

    interface Item {
      id: number;
      item_no: string;
      partner_subject_id: number;
      partner_company_id?: number | null;
      order_no?: string | null;
      market_order_no?: string | null;
      line_no?: number | null;
      product_id?: number | null;
      item_type: string;
      bundle_id?: number | null;
      milestone_no?: number | null;
      share_bp?: number | null;
      retention_flag?: boolean;
      discount_bearer?: string | null;
      basis_cents: number;
      commission_bp: number;
      commission_cents: number;
      amount_cents: number;
      status: ItemStatus;
      settle_due_at?: string | null;
      hold_ref?: string | null;
      statement_id?: number | null;
      parent_item_id?: number | null;
      reversal_no?: string | null;
      settle_mode?: string | null;
      note?: string | null;
      dispute_reason?: string | null;
      settled_at?: string | null;
      created_at?: string;
      [k: string]: any;
    }

    type StatementStatus =
      | 'GENERATED'
      | 'PARTIAL_DISPUTED'
      | 'AWAITING_INVOICE'
      | 'INVOICE_SUBMITTED'
      | 'INVOICE_VERIFIED'
      | 'PAY_PENDING_APPROVAL'
      | 'PAID'
      | 'CLOSED'
      | 'NETTED'
      | 'RECEIVABLE_ISSUED'
      | 'RECEIVABLE_RECEIVED'
      | string;

    interface Statement {
      id: number;
      statement_no: string;
      partner_subject_id: number;
      partner_company_id?: number | null;
      cycle_code: string;
      statement_kind: 'PURCHASE_PAYABLE' | 'COMMISSION_INVOICE' | 'RECEIVABLE' | string;
      direction: 'PAYABLE' | 'RECEIVABLE' | string;
      status: StatementStatus;
      items_cents: number;
      commission_cents: number;
      debt_offset_cents: number;
      payable_cents: number;
      wallet_offset_cents: number;
      paid_cents: number;
      left_cents: number;
      invoice_required_cents: number;
      min_payout_carried_cents: number;
      confirm_due_at?: string | null;
      confirmed_at?: string | null;
      auto_confirmed?: boolean;
      invoice?: { invoice_no?: string; amount_cents?: number; tax_code?: string; tax_rate_bp?: number; file_id?: string; url?: string } | null;
      invoice_reject_note?: string | null;
      invoice_verified_at?: string | null;
      pay_op_no?: string | null;
      bank_serial_no?: string | null;
      paid_at?: string | null;
      due_at?: string | null;
      debt_id?: number | null;
      created_at?: string;
      items?: Item[];
      [k: string]: any;
    }

    interface Debt {
      id: number;
      debt_no: string;
      partner_subject_id: number;
      partner_company_id?: number | null;
      source: string;
      amount_cents: number;
      recovered_cents: number;
      remaining_cents: number;
      stage: 'NETTING' | 'DEPOSIT_DUE' | 'RECEIVABLE_ISSUED' | 'OVERDUE' | 'CLEARED' | string;
      netting_cycles: number;
      deposit_attempted: boolean;
      deposit_deducted_cents: number;
      receivable_statement_id?: number | null;
      due_at?: string | null;
      overdue_at?: string | null;
      cleared_at?: string | null;
      created_at?: string;
      note?: string | null;
      [k: string]: any;
    }

    /** 双人操作单（付款、扣保证金、调账、确认收到应付平台款） */
    interface Op {
      id: number;
      op_no: string;
      kind: string;
      target_type: string;
      target_id: number;
      amount_cents: number;
      payload?: AnyRec | null;
      status: 'PENDING' | 'APPROVED' | 'REJECTED' | string;
      initiator_id: number;
      approver_id?: number | null;
      note?: string | null;
      review_note?: string | null;
      txn_no?: string | null;
      created_at?: string;
      reviewed_at?: string | null;
      [k: string]: any;
    }

    interface MarketRefund {
      refund_no: string;
      order_no: string;
      market_order_no?: string | null;
      company_id: number;
      amount_cents: number;
      status: string;
      to: { cash_cents: number; gift_cents: number; typed_cents: number; wallet_code?: string | null };
      lines: { line_no: number; amount_cents: number; [k: string]: any }[];
      reason?: string | null;
      reason_kind?: string | null;
      after_sale_no?: string | null;
      initiator_id: number;
      approver_id?: number | null;
      review_note?: string | null;
      reviewed_at?: string | null;
      created_at?: string;
      refunded_cents?: number;
      order_amount_cents?: number | null;
      [k: string]: any;
    }

    interface GenerateResult {
      date: string;
      dry_run: boolean;
      results: {
        partner_subject_id: number;
        statement_kind?: string;
        cycle_code?: string;
        items?: number;
        items_cents?: number;
        would_carry?: boolean;
        [k: string]: any;
      }[];
      [k: string]: any;
    }
  }
}
