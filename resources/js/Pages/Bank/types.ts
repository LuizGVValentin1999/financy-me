export interface BankAccountRow {
    id: number;
    name: string;
    type: 'BANK' | 'CREDIT' | string;
    subtype: string | null;
    number: string | null;
    balance: number | null;
    credit_limit: number | null;
    available_credit_limit: number | null;
    minimum_payment: number | null;
    bill_close_date: string | null;
    bill_due_date: string | null;
    account_id: number | null;
    financy_balance: number | null;
}

export interface BankConnectionRow {
    id: number;
    item_id: string;
    name: string | null;
    status: string | null;
    sync_from: string | null;
    last_synced_at: string | null;
    last_error: string | null;
    accounts: BankAccountRow[];
}

export interface BankTransactionRow {
    id: number;
    status: 'pending' | 'imported' | 'ignored';
    direction: 'inflow' | 'outflow';
    amount: number;
    transacted_at: string | null;
    description: string | null;
    external_category: string | null;
    is_transfer: boolean;
    installment_number: number | null;
    total_installments: number | null;
    financial_entry_id: number | null;
    bank_account: {
        id: number;
        name: string;
        type: string;
        account_id: number | null;
    } | null;
}

export interface PendingTransactionRow extends BankTransactionRow {
    suggested_category_id: number | null;
    match: {
        id: number;
        description: string | null;
        origin: string;
        status: 'paid' | 'planned';
        moved_at: string | null;
    } | null;
    rule_id: number | null;
}

export interface BankRuleRow {
    id: number;
    pattern: string;
    direction: 'inflow' | 'outflow' | null;
    action: 'categorize' | 'import' | 'ignore';
    category: { id: number; name: string; color: string } | null;
}

export interface BankPageProps {
    configured: boolean;
    connections: BankConnectionRow[];
    accounts: Array<{ id: number; code: string; name: string }>;
    categories: Array<{ id: number; name: string; color: string }>;
    pending: PendingTransactionRow[];
    history: BankTransactionRow[];
    rules: BankRuleRow[];
}

export type PendingTableRecord = PendingTransactionRow & { key: string };
