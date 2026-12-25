export interface InvestmentTax {
    exempt: boolean;
    label: string;
    rate?: number;
    next_rate: number | null;
    next_rate_date: string | null;
    days_to_next_rate: number | null;
    note?: string | null;
}

export interface InvestmentRow {
    id: number;
    name: string;
    type: string;
    type_label: string;
    subtype_label: string | null;
    issuer: string | null;
    institution: string | null;
    balance: number;
    gross: number;
    taxes: number;
    invested: number | null;
    result: number | null;
    result_percent: number | null;
    share: number;
    rate_label: string | null;
    twelve_months_rate: number | null;
    issue_date: string | null;
    due_date: string | null;
    days_to_due: number | null;
    grace_period_date: string | null;
    available: number | null;
    reference_date: string | null;
    tax: InvestmentTax | null;
    fgc: boolean;
}

export interface InvestmentAlert {
    level: 'warning' | 'info';
    title: string;
    description: string;
}

export interface InvestmentsPageProps {
    summary: {
        net: number;
        gross: number;
        taxes: number;
        invested: number | null;
        result: number | null;
        result_coverage: number;
        available: number;
        count: number;
        income_12m: number;
    };
    allocation: Array<{
        type: string;
        label: string;
        amount: number;
        percent: number;
        count: number;
    }>;
    maturities: Array<{
        id: number;
        name: string;
        due_date: string;
        days: number;
        amount: number;
    }>;
    income_by_month: Array<{
        month: string;
        interest: number;
        amortization: number;
    }>;
    alerts: InvestmentAlert[];
    investments: InvestmentRow[];
    net_worth: { accounts: number; investments: number; total: number };
    configured: boolean;
    connections: Array<{
        id: number;
        name: string;
        last_synced_at: string | null;
        last_error: string | null;
    }>;
}
