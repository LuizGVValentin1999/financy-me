export interface MonthEntry {
    id: number;
    description: string | null;
    direction: 'inflow' | 'outflow';
    amount: number;
    moved_at: string | null;
    status: 'paid' | 'planned';
    origin: string;
    is_overdue: boolean;
    recurring_entry_id: number | null;
    account: { id: number; name: string } | null;
    category: { id: number; name: string; color: string } | null;
}

export interface MonthBudget {
    category: { id: number; name: string; color: string };
    budget: number;
    spent: number;
    planned: number;
    percent: number;
}

export interface MonthCard {
    id: number;
    name: string;
    bill_amount: number | null;
    bill_due_date: string | null;
    bill_close_date: string | null;
    minimum_payment: number | null;
    credit_limit: number | null;
    available_credit_limit: number | null;
}

export interface MonthSummary {
    month: string;
    today: string;
    is_past: boolean;
    balance_today: number;
    projected_end_balance: number | null;
    inflow: { realized: number; pending: number };
    outflow: { realized: number; pending: number };
    overdue: MonthEntry[];
    upcoming: MonthEntry[];
    budgets: MonthBudget[];
    cards: MonthCard[];
    accounts: Array<{ id: number; name: string; balance: number }>;
    pending_bank_transactions: number;
}

export interface MonthPageProps {
    summary: MonthSummary;
    accounts: Array<{ id: number; code: string; name: string }>;
    categories: Array<{
        id: number;
        code: string;
        name: string;
        color: string;
    }>;
    maxMonth: string;
}
