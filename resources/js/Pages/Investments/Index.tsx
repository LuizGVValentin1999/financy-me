import Notice from '@/Components/Notice';
import SectionCard from '@/Components/SectionCard';
import StatCard from '@/Components/StatCard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency, formatDate } from '@/lib/format';
import type {
    InvestmentAlert,
    InvestmentRow,
    InvestmentsPageProps,
} from '@/Pages/Investments/types';
import { Head, Link, router } from '@inertiajs/react';
import { Button, Empty, Tag } from 'antd';
import { RefreshCw } from 'lucide-react';
import { useState } from 'react';

// Uma cor por classe de ativo, na mesma ordem em todo lugar da tela.
const TYPE_COLORS: Record<string, string> = {
    FIXED_INCOME: '#1e7a8a',
    MUTUAL_FUND: '#5b7891',
    EQUITY: '#e07a5f',
    ETF: '#d9a441',
    SECURITY: '#7c6bb0',
    COE: '#8a9a5b',
    OTHER: '#94a3b8',
};

const monthShort = new Intl.DateTimeFormat('pt-BR', { month: 'short' });

function monthLabel(month: string) {
    const [year, monthNumber] = month.split('-').map(Number);
    return monthShort
        .format(new Date(year, monthNumber - 1, 1))
        .replace('.', '');
}

function percent(value: number) {
    return `${value.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`;
}

function daysLabel(days: number) {
    if (days === 0) return 'hoje';
    if (days === 1) return 'amanhã';
    if (days < 60) return `em ${days} dias`;
    const months = Math.round(days / 30);
    return `em ${months} ${months === 1 ? 'mês' : 'meses'}`;
}

export default function InvestmentsIndex({
    summary,
    allocation,
    maturities,
    income_by_month,
    alerts,
    investments,
    net_worth,
    configured,
    connections,
}: InvestmentsPageProps) {
    const [syncing, setSyncing] = useState(false);

    // As visitas do Inertia se cancelam se rodarem juntas: sincroniza um banco por vez.
    const syncAll = (index = 0) => {
        const connection = connections[index];
        if (!connection) {
            setSyncing(false);
            return;
        }

        setSyncing(true);
        router.post(
            route('bank.connections.sync', connection.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => syncAll(index + 1),
            },
        );
    };

    const lastSync = connections
        .map((connection) => connection.last_synced_at)
        .filter((value): value is string => Boolean(value))
        .sort()
        .at(-1);

    const maxIncome = Math.max(
        ...income_by_month.map((month) => month.interest + month.amortization),
        1,
    );
    const hasIncome = income_by_month.some(
        (month) => month.interest + month.amortization > 0,
    );

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Investimentos
                        </p>
                        <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                            Seu dinheiro investido.
                        </h1>
                        <p className="mt-2 max-w-2xl text-sm leading-6 text-slate-500">
                            {lastSync
                                ? `Dados do seu banco pelo Open Finance, atualizados em ${formatDate(lastSync)}.`
                                : 'Dados do seu banco pelo Open Finance.'}
                        </p>
                    </div>
                    {connections.length > 0 && (
                        <Button
                            size="large"
                            icon={<RefreshCw className="h-4 w-4" />}
                            loading={syncing}
                            onClick={() => syncAll()}
                        >
                            Atualizar agora
                        </Button>
                    )}
                </div>
            }
        >
            <Head title="Investimentos" />

            {connections.length === 0 ? (
                <SectionCard
                    title="Conecte seu banco"
                    description="Os investimentos chegam junto com as contas quando você conecta um banco ou corretora pelo Open Finance."
                >
                    <Link
                        href={route('bank.index')}
                        className="inline-flex rounded-full bg-[#0f172a] px-5 py-3 text-sm font-semibold text-white"
                    >
                        {configured
                            ? 'Conectar banco'
                            : 'Configurar Open Finance'}
                    </Link>
                </SectionCard>
            ) : investments.length === 0 ? (
                <SectionCard
                    title="Nenhum investimento encontrado"
                    description="Seus bancos conectados não informaram investimentos. Confira no Meu Pluggy se o consentimento inclui investimentos e se a corretora está conectada, depois toque em Atualizar agora."
                >
                    <Empty description="Sem investimentos por enquanto." />
                </SectionCard>
            ) : (
                <div className="space-y-6">
                    <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                        <StatCard
                            label="Total investido"
                            value={formatCurrency(summary.net)}
                            hint={`Líquido. Bruto ${formatCurrency(summary.gross)}${summary.taxes > 0 ? ` · IR e taxas ${formatCurrency(summary.taxes)}` : ''}`}
                            tone="bg-[#eef7f7]"
                        />
                        <StatCard
                            label="Patrimônio"
                            value={formatCurrency(net_worth.total)}
                            hint={`Contas ${formatCurrency(net_worth.accounts)} + investimentos`}
                            tone="bg-[#edf3ff]"
                        />
                        <StatCard
                            label="Disponível para resgate"
                            value={formatCurrency(summary.available)}
                            hint="O que o banco libera hoje, sem carência."
                        />
                        <StatCard
                            label="Proventos em 12 meses"
                            value={formatCurrency(summary.income_12m)}
                            hint="Dividendos, JCP, rendimentos de FII e cupons."
                            tone="bg-[#fff1ec]"
                        />
                    </div>

                    {(summary.result !== null || alerts.length > 0) && (
                        <ul className="space-y-2.5">
                            {summary.result !== null && (
                                <Notice
                                    tone={
                                        summary.result >= 0
                                            ? 'positive'
                                            : 'warning'
                                    }
                                    title={`Resultado estimado: ${summary.result >= 0 ? '+' : ''}${formatCurrency(summary.result)} sobre ${formatCurrency(summary.invested ?? 0)} aplicados`}
                                    description={
                                        summary.result_coverage < 100
                                            ? `Conta só os investimentos em que o banco informa o valor aplicado (${summary.result_coverage}% da carteira).`
                                            : 'Saldo líquido de hoje menos o valor aplicado.'
                                    }
                                />
                            )}
                            {alerts.map((alert: InvestmentAlert, index) => (
                                <Notice
                                    key={index}
                                    tone={
                                        alert.level === 'warning'
                                            ? 'warning'
                                            : 'info'
                                    }
                                    title={alert.title}
                                    description={alert.description}
                                />
                            ))}
                        </ul>
                    )}

                    <div className="grid gap-6 xl:grid-cols-2">
                        <SectionCard
                            title="Onde está o dinheiro"
                            description="Distribuição por tipo de investimento."
                        >
                            <div className="flex h-3 overflow-hidden rounded-full bg-slate-100">
                                {allocation.map((slice) => (
                                    <div
                                        key={slice.type}
                                        style={{
                                            width: `${slice.percent}%`,
                                            backgroundColor:
                                                TYPE_COLORS[slice.type] ??
                                                TYPE_COLORS.OTHER,
                                        }}
                                        title={`${slice.label}: ${percent(slice.percent)}`}
                                    />
                                ))}
                            </div>
                            <ul className="mt-4 space-y-2.5">
                                {allocation.map((slice) => (
                                    <li
                                        key={slice.type}
                                        className="flex items-center justify-between gap-3 text-sm"
                                    >
                                        <span className="flex min-w-0 items-center gap-2 text-slate-700">
                                            <span
                                                className="h-2.5 w-2.5 shrink-0 rounded-full"
                                                style={{
                                                    backgroundColor:
                                                        TYPE_COLORS[
                                                            slice.type
                                                        ] ?? TYPE_COLORS.OTHER,
                                                }}
                                            />
                                            <span className="truncate font-medium">
                                                {slice.label}
                                            </span>
                                            <span className="shrink-0 text-xs text-slate-400">
                                                {slice.count}{' '}
                                                {slice.count === 1
                                                    ? 'ativo'
                                                    : 'ativos'}
                                            </span>
                                        </span>
                                        <span className="shrink-0 tabular-nums text-slate-600">
                                            {formatCurrency(slice.amount)}{' '}
                                            <span className="font-semibold text-slate-900">
                                                {percent(slice.percent)}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>

                        <SectionCard
                            title="Vencimentos"
                            description="O que vence nos próximos 12 meses e volta para a conta."
                        >
                            {maturities.length === 0 ? (
                                <p className="text-sm text-slate-500">
                                    Nada vence nos próximos 12 meses.
                                </p>
                            ) : (
                                <ul className="divide-y divide-slate-100">
                                    {maturities.map((item) => (
                                        <li
                                            key={item.id}
                                            className="flex items-center justify-between gap-3 py-2.5 text-sm"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-slate-900">
                                                    {item.name}
                                                </p>
                                                <p
                                                    className={`text-xs ${item.days <= 30 ? 'font-semibold text-amber-700' : 'text-slate-500'}`}
                                                >
                                                    {formatDate(item.due_date)}{' '}
                                                    · {daysLabel(item.days)}
                                                </p>
                                            </div>
                                            <span className="shrink-0 font-semibold tabular-nums text-slate-900">
                                                {formatCurrency(item.amount)}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </SectionCard>
                    </div>

                    <SectionCard
                        title="Proventos por mês"
                        description="Dividendos, JCP, rendimentos de FII e cupons recebidos (e amortizações, em tom claro)."
                    >
                        {hasIncome ? (
                            <div className="flex h-40 items-end gap-1.5 sm:gap-3">
                                {income_by_month.map((month) => {
                                    const total =
                                        month.interest + month.amortization;
                                    return (
                                        <div
                                            key={month.month}
                                            className="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1"
                                            title={`${monthLabel(month.month)}: ${formatCurrency(total)}`}
                                        >
                                            <div
                                                className="flex w-full flex-col justify-end overflow-hidden rounded-t-md"
                                                style={{
                                                    height: `${Math.max((total / maxIncome) * 100, total > 0 ? 4 : 0)}%`,
                                                }}
                                            >
                                                <div
                                                    className="w-full bg-[#1e7a8a]/30"
                                                    style={{
                                                        flexGrow:
                                                            month.amortization,
                                                    }}
                                                />
                                                <div
                                                    className="w-full bg-[#1e7a8a]"
                                                    style={{
                                                        flexGrow:
                                                            month.interest,
                                                    }}
                                                />
                                            </div>
                                            <span className="text-[10px] uppercase text-slate-400">
                                                {monthLabel(month.month)}
                                            </span>
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <p className="text-sm text-slate-500">
                                Nenhum provento nos últimos 12 meses.
                            </p>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Seus investimentos"
                        description={`${investments.length} ${investments.length === 1 ? 'investimento' : 'investimentos'}, do maior para o menor.`}
                    >
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
                            {investments.map((item) => (
                                <InvestmentCard key={item.id} item={item} />
                            ))}
                        </div>
                    </SectionCard>

                    <p className="px-1 text-xs leading-5 text-slate-500">
                        Pelo Open Finance os bancos informam saldo, taxa
                        contratada e datas, mas não a rentabilidade. Por isso o
                        resultado só aparece quando o banco informa o valor
                        aplicado. A faixa de IR usa a data da aplicação e a
                        tabela regressiva da renda fixa (22,5% até 180 dias, 20%
                        até 360, 17,5% até 720 e 15% depois). Isto é informação,
                        não recomendação de investimento.
                    </p>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

function InvestmentCard({ item }: { item: InvestmentRow }) {
    const color = TYPE_COLORS[item.type] ?? TYPE_COLORS.OTHER;

    return (
        <article
            className="rounded-[22px] border border-slate-100 bg-white p-4"
            style={{ borderLeft: `4px solid ${color}` }}
        >
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="line-clamp-2 font-semibold leading-tight text-slate-900">
                        {item.name}
                    </p>
                    <p className="mt-1 truncate text-xs text-slate-500">
                        {[
                            item.subtype_label ?? item.type_label,
                            item.issuer,
                            item.institution,
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
                <div className="shrink-0 text-right">
                    <p className="font-semibold tabular-nums text-slate-900">
                        {formatCurrency(item.balance)}
                    </p>
                    <p className="text-xs text-slate-400">
                        {percent(item.share)} da carteira
                    </p>
                </div>
            </div>

            <div className="mt-3 flex flex-wrap gap-1.5">
                {item.rate_label && <Tag color="cyan">{item.rate_label}</Tag>}
                {item.tax && (
                    <Tag color={item.tax.exempt ? 'green' : 'default'}>
                        {item.tax.label}
                    </Tag>
                )}
                {item.fgc && <Tag>Garantia FGC</Tag>}
                {item.twelve_months_rate !== null && (
                    <Tag color="blue">
                        {percent(item.twelve_months_rate)} em 12 meses
                    </Tag>
                )}
            </div>

            <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
                {item.invested !== null && (
                    <div>
                        <dt className="text-slate-400">Aplicado</dt>
                        <dd className="font-medium tabular-nums text-slate-700">
                            {formatCurrency(item.invested)}
                        </dd>
                    </div>
                )}
                {item.result !== null && (
                    <div>
                        <dt className="text-slate-400">Resultado</dt>
                        <dd
                            className={`font-semibold tabular-nums ${item.result >= 0 ? 'text-emerald-700' : 'text-rose-600'}`}
                        >
                            {item.result >= 0 ? '+' : ''}
                            {formatCurrency(item.result)}
                            {item.result_percent !== null
                                ? ` (${percent(item.result_percent)})`
                                : ''}
                        </dd>
                    </div>
                )}
                {item.taxes > 0 && (
                    <div>
                        <dt className="text-slate-400">
                            IR e taxas no resgate
                        </dt>
                        <dd className="font-medium tabular-nums text-slate-700">
                            {formatCurrency(item.taxes)}
                        </dd>
                    </div>
                )}
                {item.due_date && (
                    <div>
                        <dt className="text-slate-400">Vencimento</dt>
                        <dd className="font-medium text-slate-700">
                            {formatDate(item.due_date)}
                            {item.days_to_due !== null && item.days_to_due >= 0
                                ? ` · ${daysLabel(item.days_to_due)}`
                                : ''}
                        </dd>
                    </div>
                )}
                {item.grace_period_date && (
                    <div>
                        <dt className="text-slate-400">Carência até</dt>
                        <dd className="font-medium text-amber-700">
                            {formatDate(item.grace_period_date)}
                        </dd>
                    </div>
                )}
                {item.available !== null && (
                    <div>
                        <dt className="text-slate-400">Resgatável</dt>
                        <dd className="font-medium tabular-nums text-slate-700">
                            {formatCurrency(item.available)}
                        </dd>
                    </div>
                )}
            </dl>

            {item.tax && !item.tax.exempt && item.tax.next_rate !== null && (
                <p className="mt-3 rounded-xl bg-slate-50 px-3 py-2 text-xs leading-5 text-slate-600">
                    O IR cai para {percent(item.tax.next_rate)} em{' '}
                    {formatDate(item.tax.next_rate_date)} (
                    {daysLabel(item.tax.days_to_next_rate ?? 0)}).
                </p>
            )}
            {item.tax?.note && (
                <p className="mt-2 text-xs text-slate-500">{item.tax.note}</p>
            )}
        </article>
    );
}
