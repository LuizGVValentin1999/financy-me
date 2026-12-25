import PrimaryButton from '@/Components/PrimaryButton';
import {
    ResponsiveCard,
    ResponsiveCardField,
    ResponsiveCardFields,
    ResponsiveCardHeader,
} from '@/Components/responsive-table/ResponsiveCard';
import ResponsiveDataTable from '@/Components/ResponsiveDataTable';
import SectionCard from '@/Components/SectionCard';
import { useAntdApp } from '@/hooks/useAntdApp';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency, formatDate } from '@/lib/format';
import type {
    BankAccountRow,
    BankConnectionRow,
    BankPageProps,
    BankRuleRow,
    BankTransactionRow,
    PendingTableRecord,
    PendingTransactionRow,
} from '@/Pages/Bank/types';
import { PageProps } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Alert, Button, Checkbox, Input, Modal, Select, Tag } from 'antd';
import type { ColumnsType } from 'antd/es/table/interface';
import { FormEvent, Key, useMemo, useState } from 'react';

const CREATE_ACCOUNT = 'create';

type RowChoice = { category_id: number | null; link: boolean };

function firstDayOfMonth() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`;
}

function originLabel(origin: string) {
    if (origin === 'manual') return 'Lançamento manual';
    if (origin === 'manual_purchase') return 'Compra manual';
    if (origin === 'invoice_purchase') return 'Compra da NFC-e';
    if (origin === 'invoice_discount') return 'Desconto da NFC-e';
    return origin;
}

function accountTypeLabel(account: Pick<BankAccountRow, 'type'>) {
    return account.type === 'CREDIT' ? 'Cartão' : 'Conta';
}

function signedAmount(row: Pick<BankTransactionRow, 'direction' | 'amount'>) {
    const value = formatCurrency(row.amount);
    return row.direction === 'outflow' ? `- ${value}` : `+ ${value}`;
}

function successMessage(page: { props: unknown }, fallback: string) {
    return (page.props as PageProps).flash?.success ?? fallback;
}

type RuleDraft = {
    pattern: string;
    direction: '' | 'inflow' | 'outflow';
    category_id: number | null;
    action: 'categorize' | 'import' | 'ignore';
};

const emptyRule = (): RuleDraft => ({
    pattern: '',
    direction: '',
    category_id: null,
    action: 'import',
});

function ruleActionLabel(action: RuleDraft['action']) {
    if (action === 'import') return 'Importar sozinho';
    if (action === 'ignore') return 'Ignorar sozinho';
    return 'Só sugerir categoria';
}

// Mesma ideia do backend: números (datas, códigos, parcelas) não entram no padrão.
function patternFrom(description: string | null) {
    return (description ?? '')
        .replace(/[0-9]+/g, ' ')
        .replace(/[/*-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .slice(0, 60);
}

export default function BankIndex({
    configured,
    connections,
    accounts,
    categories,
    pending,
    history,
    rules,
}: BankPageProps) {
    const { message, modal } = useAntdApp();
    const [isConnectOpen, setIsConnectOpen] = useState(false);
    const [choices, setChoices] = useState<Record<number, Partial<RowChoice>>>(
        {},
    );
    const [selectedRowKeys, setSelectedRowKeys] = useState<Key[]>([]);
    const [busy, setBusy] = useState(false);
    const [ruleDraft, setRuleDraft] = useState<RuleDraft | null>(null);

    const connectForm = useForm({ item_id: '', sync_from: firstDayOfMonth() });

    const categoryOptions = categories.map((category) => ({
        value: category.id,
        label: (
            <span className="flex items-center gap-2">
                <span
                    className="h-2.5 w-2.5 rounded-full"
                    style={{ backgroundColor: category.color }}
                />
                {category.name}
            </span>
        ),
        searchLabel: category.name,
    }));

    const choiceFor = (row: PendingTransactionRow): RowChoice => ({
        category_id:
            choices[row.id]?.category_id !== undefined
                ? choices[row.id].category_id!
                : row.suggested_category_id,
        link: choices[row.id]?.link ?? Boolean(row.match),
    });

    const setChoice = (id: number, patch: Partial<RowChoice>) =>
        setChoices((current) => ({
            ...current,
            [id]: { ...current[id], ...patch },
        }));

    const unlinkedAccounts = connections
        .flatMap((connection) => connection.accounts)
        .filter((a) => !a.account_id);

    const requestOptions = (fallback: string, onDone?: () => void) => ({
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onSuccess: (page: { props: unknown }) => {
            const props = page.props as PageProps;
            if (!props.flash?.error) {
                message.success(successMessage(page, fallback));
            }
            onDone?.();
        },
        onError: (errors: Record<string, string>) =>
            message.error(
                Object.values(errors)[0] ?? 'Não foi possível concluir a ação.',
            ),
    });

    const submitConnect = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        connectForm.post(route('bank.connections.store'), {
            preserveScroll: true,
            onSuccess: (page) => {
                if (!(page.props as PageProps).flash?.error) {
                    message.success(successMessage(page, 'Banco conectado.'));
                }
                connectForm.reset();
                setIsConnectOpen(false);
            },
        });
    };

    const syncConnection = (connection: BankConnectionRow) =>
        router.post(
            route('bank.connections.sync', connection.id),
            {},
            requestOptions('Sincronização concluída.'),
        );

    const removeConnection = (connection: BankConnectionRow) =>
        modal.confirm({
            title: 'Remover conexão',
            content:
                'A fila de transações deste banco será apagada. Os lançamentos já importados continuam no financeiro.',
            okText: 'Remover',
            cancelText: 'Cancelar',
            okButtonProps: { danger: true },
            onOk: () =>
                router.delete(
                    route('bank.connections.destroy', connection.id),
                    requestOptions('Conexão removida.'),
                ),
        });

    const linkAccount = (
        bankAccount: BankAccountRow,
        value: number | string | null,
    ) =>
        router.patch(
            route('bank.accounts.link', bankAccount.id),
            value === CREATE_ACCOUNT
                ? { create_account: true }
                : { account_id: value },
            requestOptions('Conta vinculada.'),
        );

    const importRows = (rows: PendingTransactionRow[]) => {
        const items = rows.map((row) => {
            const choice = choiceFor(row);
            return {
                id: row.id,
                category_id: choice.category_id,
                match_entry_id: choice.link && row.match ? row.match.id : null,
            };
        });

        router.post(
            route('bank.transactions.import'),
            { items },
            requestOptions('Transações conciliadas.', () =>
                setSelectedRowKeys([]),
            ),
        );
    };

    const ignoreRows = (ids: number[]) =>
        router.post(
            route('bank.transactions.ignore'),
            { ids },
            requestOptions('Transações ignoradas.', () =>
                setSelectedRowKeys([]),
            ),
        );

    const openRuleFromRow = (row: PendingTransactionRow) =>
        setRuleDraft({
            pattern: patternFrom(row.description),
            direction: row.direction,
            category_id: choiceFor(row).category_id,
            action: 'import',
        });

    const submitRule = () => {
        if (!ruleDraft) return;
        router.post(
            route('bank.rules.store'),
            { ...ruleDraft, direction: ruleDraft.direction || null },
            requestOptions('Regra criada.', () => setRuleDraft(null)),
        );
    };

    const removeRule = (rule: BankRuleRow) =>
        router.delete(
            route('bank.rules.destroy', rule.id),
            requestOptions('Regra removida.'),
        );

    const applyRules = () =>
        router.post(
            route('bank.rules.apply'),
            {},
            requestOptions('Regras aplicadas.'),
        );

    const undo = (row: BankTransactionRow) =>
        router.post(
            route('bank.transactions.undo', row.id),
            {},
            requestOptions('Transação voltou para a fila.'),
        );

    const selectedRows = pending.filter((row) =>
        selectedRowKeys.includes(String(row.id)),
    );

    const totals = useMemo(
        () =>
            pending.reduce(
                (acc, row) => {
                    if (row.direction === 'inflow') acc.inflow += row.amount;
                    else acc.outflow += row.amount;
                    return acc;
                },
                { inflow: 0, outflow: 0 },
            ),
        [pending],
    );

    const categorySelect = (row: PendingTransactionRow) => {
        const choice = choiceFor(row);
        const linkedToPurchase =
            choice.link && row.match && row.match.origin !== 'manual';

        return (
            <Select
                allowClear
                showSearch
                className="w-full min-w-[160px]"
                placeholder={
                    linkedToPurchase ? 'Mantém a da compra' : 'Sem categoria'
                }
                disabled={Boolean(linkedToPurchase)}
                value={
                    linkedToPurchase
                        ? undefined
                        : (choice.category_id ?? undefined)
                }
                options={categoryOptions}
                optionFilterProp="searchLabel"
                onChange={(value) =>
                    setChoice(row.id, { category_id: value ?? null })
                }
            />
        );
    };

    const matchCell = (row: PendingTransactionRow) => {
        if (!row.match) {
            return (
                <span className="text-sm text-slate-400">
                    Cria lançamento novo
                </span>
            );
        }

        const choice = choiceFor(row);

        return (
            <Checkbox
                checked={choice.link}
                onChange={(event) =>
                    setChoice(row.id, { link: event.target.checked })
                }
            >
                <span className="text-sm">
                    {row.match.status === 'planned'
                        ? 'Dar baixa na conta prevista '
                        : 'Vincular a '}
                    <strong>
                        {row.match.description || originLabel(row.match.origin)}
                    </strong>
                    <span className="block text-xs text-slate-500">
                        {row.match.status === 'planned'
                            ? 'Conta prevista'
                            : originLabel(row.match.origin)}{' '}
                        · {formatDate(row.match.moved_at)}
                    </span>
                </span>
            </Checkbox>
        );
    };

    const description = (row: BankTransactionRow) => (
        <div>
            <p className="font-semibold text-slate-900">
                {row.description || 'Sem descrição'}
            </p>
            <div className="mt-1 flex flex-wrap gap-1">
                {row.total_installments && row.total_installments > 1 ? (
                    <Tag>
                        Parcela {row.installment_number}/
                        {row.total_installments}
                    </Tag>
                ) : null}
                {row.external_category ? (
                    <Tag color="default">{row.external_category}</Tag>
                ) : null}
                {row.is_transfer ? (
                    <Tag
                        color="blue"
                        title="Conta no saldo, mas não como gasto ou receita"
                    >
                        Transferência
                    </Tag>
                ) : null}
            </div>
        </div>
    );

    const amountCell = (row: BankTransactionRow) => (
        <span
            className={`font-semibold ${row.direction === 'outflow' ? 'text-rose-600' : 'text-emerald-600'}`}
        >
            {signedAmount(row)}
        </span>
    );

    const rowActions = (row: PendingTransactionRow) => (
        <div className="flex flex-wrap gap-2">
            <Button
                type="primary"
                size="small"
                disabled={busy}
                onClick={() => importRows([row])}
            >
                {choiceFor(row).link && row.match ? 'Vincular' : 'Importar'}
            </Button>
            <Button
                size="small"
                disabled={busy}
                onClick={() => ignoreRows([row.id])}
            >
                Ignorar
            </Button>
            <Button
                size="small"
                type="link"
                disabled={busy}
                onClick={() => openRuleFromRow(row)}
            >
                Criar regra
            </Button>
        </div>
    );

    const columns: ColumnsType<PendingTableRecord> = [
        {
            title: 'Data',
            dataIndex: 'transacted_at',
            key: 'transacted_at',
            width: 120,
            sorter: (a, b) =>
                String(a.transacted_at).localeCompare(String(b.transacted_at)),
            render: (value: string) => formatDate(value),
        },
        {
            title: 'Descrição',
            key: 'description',
            render: (_: unknown, row) => description(row),
        },
        {
            title: 'Conta',
            key: 'bank_account',
            width: 160,
            render: (_: unknown, row) => row.bank_account?.name ?? '--',
        },
        {
            title: 'Valor',
            key: 'amount',
            align: 'right',
            width: 140,
            sorter: (a, b) => a.amount - b.amount,
            render: (_: unknown, row) => amountCell(row),
        },
        {
            title: 'Categoria',
            key: 'category',
            width: 200,
            render: (_: unknown, row) => categorySelect(row),
        },
        {
            title: 'Já lançado?',
            key: 'match',
            width: 260,
            render: (_: unknown, row) => matchCell(row),
        },
        {
            title: '',
            key: 'actions',
            width: 170,
            render: (_: unknown, row) => rowActions(row),
        },
    ];

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Open Finance
                        </p>
                        <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                            Traga o extrato do banco e concilie com seus
                            lançamentos.
                        </h1>
                    </div>
                    <PrimaryButton
                        type="button"
                        onClick={() => setIsConnectOpen(true)}
                        disabled={!configured}
                        className="w-full justify-center sm:w-auto"
                    >
                        Conectar banco
                    </PrimaryButton>
                </div>
            }
        >
            <Head title="Open Finance" />

            <div className="space-y-6">
                {!configured && (
                    <Alert
                        type="warning"
                        showIcon
                        title="Integração com o Meu Pluggy ainda não configurada"
                        description={
                            <ol className="ml-4 list-decimal space-y-1">
                                <li>
                                    Acesse{' '}
                                    <a
                                        href="https://passport.pluggy.ai/en/acesso-api"
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        passport.pluggy.ai/en/acesso-api
                                    </a>
                                    , conecte seus bancos e crie um acesso à API
                                    (gratuito para uso pessoal).
                                </li>
                                <li>
                                    Coloque o Client ID e o Client Secret no{' '}
                                    <code>.env</code> como{' '}
                                    <code>PLUGGY_CLIENT_ID</code> e{' '}
                                    <code>PLUGGY_CLIENT_SECRET</code>.
                                </li>
                                <li>
                                    Reinicie o app e volte aqui para conectar
                                    cada banco pelo item ID.
                                </li>
                            </ol>
                        }
                    />
                )}

                {unlinkedAccounts.length > 0 && (
                    <Alert
                        type="info"
                        showIcon
                        title="Vincule as contas do banco"
                        description={`${unlinkedAccounts.length} conta(s) do banco ainda não têm uma conta do Financy Me. As transações delas só podem ser importadas depois do vínculo.`}
                    />
                )}

                <SectionCard
                    title="Bancos conectados"
                    description="O Meu Pluggy atualiza os bancos uma vez por dia. O Financy Me busca as novidades às 7h e às 19h, ou quando você clicar em sincronizar."
                >
                    {connections.length === 0 ? (
                        <p className="text-sm text-slate-500">
                            Nenhum banco conectado ainda.
                        </p>
                    ) : (
                        <div className="space-y-4">
                            {connections.map((connection) => (
                                <ConnectionCard
                                    key={connection.id}
                                    connection={connection}
                                    accounts={accounts}
                                    busy={busy}
                                    onSync={() => syncConnection(connection)}
                                    onRemove={() =>
                                        removeConnection(connection)
                                    }
                                    onLink={linkAccount}
                                />
                            ))}
                        </div>
                    )}
                </SectionCard>

                <SectionCard
                    title={`Para conciliar (${pending.length})`}
                    description={
                        pending.length > 0
                            ? `Entradas ${formatCurrency(totals.inflow)} · Saídas ${formatCurrency(totals.outflow)}. Quando o valor bate com um lançamento seu (até 3 dias de diferença), sugerimos vincular em vez de duplicar.`
                            : 'Tudo conciliado.'
                    }
                    actions={
                        selectedRows.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="primary"
                                    disabled={busy}
                                    onClick={() => importRows(selectedRows)}
                                >
                                    Importar selecionadas ({selectedRows.length}
                                    )
                                </Button>
                                <Button
                                    disabled={busy}
                                    onClick={() =>
                                        ignoreRows(
                                            selectedRows.map((row) => row.id),
                                        )
                                    }
                                >
                                    Ignorar selecionadas
                                </Button>
                            </div>
                        ) : null
                    }
                >
                    <ResponsiveDataTable<PendingTableRecord>
                        rowKey="key"
                        columns={columns}
                        dataSource={pending.map((row) => ({
                            ...row,
                            key: String(row.id),
                        }))}
                        searchEnabled
                        searchPlaceholder="Buscar por descrição"
                        searchFields={['description', 'external_category']}
                        rowSelection={{
                            selectedRowKeys,
                            onChange: (keys) => setSelectedRowKeys(keys),
                            preserveSelectedRowKeys: true,
                        }}
                        pagination={{
                            pageSize: 20,
                            showSizeChanger: true,
                            pageSizeOptions: [20, 50, 100],
                            showTotal: (total, range) =>
                                `${range[0]}-${range[1]} de ${total} transações`,
                        }}
                        size="middle"
                        scroll={{ x: 1200 }}
                        locale={{
                            emptyText:
                                'Nenhuma transação esperando conciliação.',
                        }}
                        mobileRenderCard={(row, meta) => (
                            <ResponsiveCard key={row.key}>
                                <div className="flex items-start gap-3">
                                    <Checkbox
                                        checked={meta.isSelected}
                                        onChange={(event) =>
                                            meta.toggleSelected(
                                                event.target.checked,
                                            )
                                        }
                                    />
                                    <div className="min-w-0 flex-1 space-y-3">
                                        <ResponsiveCardHeader
                                            eyebrow={`${formatDate(row.transacted_at)} · ${row.bank_account?.name ?? ''}`}
                                            title={
                                                row.description ||
                                                'Sem descrição'
                                            }
                                            trailing={amountCell(row)}
                                        />
                                        <ResponsiveCardFields>
                                            <ResponsiveCardField
                                                label="Categoria:"
                                                value={categorySelect(row)}
                                            />
                                        </ResponsiveCardFields>
                                        {matchCell(row)}
                                        {rowActions(row)}
                                    </div>
                                </div>
                            </ResponsiveCard>
                        )}
                    />
                </SectionCard>

                <SectionCard
                    title="Regras automáticas"
                    description="Quando a descrição contém o texto, a regra sugere a categoria, importa sozinha ou ignora. As regras rodam a cada sincronização."
                    actions={
                        <div className="flex flex-wrap gap-2">
                            {rules.length > 0 && (
                                <Button disabled={busy} onClick={applyRules}>
                                    Aplicar na fila agora
                                </Button>
                            )}
                            <Button
                                type="primary"
                                disabled={busy}
                                onClick={() => setRuleDraft(emptyRule())}
                            >
                                Nova regra
                            </Button>
                        </div>
                    }
                >
                    {rules.length === 0 ? (
                        <p className="text-sm text-slate-500">
                            Nenhuma regra ainda. Use "Criar regra" em uma
                            transação da fila para começar.
                        </p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {rules.map((rule) => (
                                <li
                                    key={rule.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3"
                                >
                                    <div className="min-w-0 text-sm">
                                        Contém <strong>"{rule.pattern}"</strong>
                                        {rule.direction
                                            ? rule.direction === 'outflow'
                                                ? ' (saídas)'
                                                : ' (entradas)'
                                            : ''}{' '}
                                        →{' '}
                                        <Tag
                                            color={
                                                rule.action === 'import'
                                                    ? 'green'
                                                    : rule.action === 'ignore'
                                                      ? 'default'
                                                      : 'blue'
                                            }
                                        >
                                            {ruleActionLabel(rule.action)}
                                        </Tag>
                                        {rule.category && (
                                            <span className="inline-flex items-center gap-1">
                                                <span
                                                    className="h-2 w-2 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            rule.category.color,
                                                    }}
                                                />
                                                {rule.category.name}
                                            </span>
                                        )}
                                    </div>
                                    <Button
                                        size="small"
                                        danger
                                        disabled={busy}
                                        onClick={() => removeRule(rule)}
                                    >
                                        Remover
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>

                {history.length > 0 && (
                    <SectionCard
                        title="Conciliadas recentemente"
                        description="Últimas 50. Desfazer devolve a transação para a fila."
                    >
                        <ul className="divide-y divide-slate-100">
                            {history.map((row) => (
                                <li
                                    key={row.id}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-medium text-slate-900">
                                            {row.description || 'Sem descrição'}
                                        </p>
                                        <p className="text-xs text-slate-500">
                                            {formatDate(row.transacted_at)} ·{' '}
                                            {row.bank_account?.name}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        {amountCell(row)}
                                        <Tag
                                            color={
                                                row.status === 'imported'
                                                    ? 'green'
                                                    : 'default'
                                            }
                                        >
                                            {row.status === 'imported'
                                                ? 'Importada'
                                                : 'Ignorada'}
                                        </Tag>
                                        <Button
                                            size="small"
                                            disabled={busy}
                                            onClick={() => undo(row)}
                                        >
                                            Desfazer
                                        </Button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </SectionCard>
                )}
            </div>

            <Modal
                open={Boolean(ruleDraft)}
                title="Regra automática"
                onCancel={() => setRuleDraft(null)}
                onOk={submitRule}
                okText="Salvar e aplicar"
                cancelText="Cancelar"
                confirmLoading={busy}
                destroyOnHidden
            >
                {ruleDraft && (
                    <div className="space-y-4">
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-slate-700">
                                Quando a descrição contém
                            </span>
                            <Input
                                value={ruleDraft.pattern}
                                onChange={(event) =>
                                    setRuleDraft({
                                        ...ruleDraft,
                                        pattern: event.target.value,
                                    })
                                }
                                placeholder="Ex.: uber, ifood, netflix"
                            />
                            <span className="mt-1 block text-xs text-slate-500">
                                Sem diferença entre maiúsculas, acentos e
                                números.
                            </span>
                        </label>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="block text-sm">
                                <span className="mb-1 block font-medium text-slate-700">
                                    Fazer
                                </span>
                                <Select
                                    className="w-full"
                                    value={ruleDraft.action}
                                    onChange={(value) =>
                                        setRuleDraft({
                                            ...ruleDraft,
                                            action: value,
                                        })
                                    }
                                    options={(
                                        [
                                            'import',
                                            'categorize',
                                            'ignore',
                                        ] as const
                                    ).map((action) => ({
                                        value: action,
                                        label: ruleActionLabel(action),
                                    }))}
                                />
                            </label>
                            <label className="block text-sm">
                                <span className="mb-1 block font-medium text-slate-700">
                                    Só em
                                </span>
                                <Select
                                    className="w-full"
                                    value={ruleDraft.direction}
                                    onChange={(value) =>
                                        setRuleDraft({
                                            ...ruleDraft,
                                            direction: value,
                                        })
                                    }
                                    options={[
                                        {
                                            value: '',
                                            label: 'Entradas e saídas',
                                        },
                                        { value: 'outflow', label: 'Saídas' },
                                        { value: 'inflow', label: 'Entradas' },
                                    ]}
                                />
                            </label>
                        </div>
                        {ruleDraft.action !== 'ignore' && (
                            <label className="block text-sm">
                                <span className="mb-1 block font-medium text-slate-700">
                                    Categoria
                                </span>
                                <Select
                                    className="w-full"
                                    showSearch
                                    optionFilterProp="searchLabel"
                                    value={ruleDraft.category_id ?? undefined}
                                    placeholder="Escolha a categoria"
                                    onChange={(value) =>
                                        setRuleDraft({
                                            ...ruleDraft,
                                            category_id: value ?? null,
                                        })
                                    }
                                    options={categoryOptions}
                                />
                            </label>
                        )}
                        <p className="text-xs text-slate-500">
                            "Importar sozinho" só age em contas já vinculadas.
                            Se já existir o lançamento (ou uma conta prevista),
                            ele é vinculado em vez de duplicado.
                        </p>
                    </div>
                )}
            </Modal>

            <Modal
                open={isConnectOpen}
                title="Conectar banco (Meu Pluggy)"
                onCancel={() => setIsConnectOpen(false)}
                footer={null}
                destroyOnHidden
            >
                <form onSubmit={submitConnect} className="space-y-4">
                    <p className="text-sm text-slate-600">
                        Em{' '}
                        <a
                            href="https://passport.pluggy.ai/en/acesso-api"
                            target="_blank"
                            rel="noreferrer"
                        >
                            passport.pluggy.ai
                        </a>
                        , copie o <strong>item ID</strong> do banco em
                        "Disponível na API". Conecte um banco por vez.
                    </p>
                    <div>
                        <label
                            htmlFor="item_id"
                            className="mb-1 block text-sm font-medium text-slate-700"
                        >
                            Item ID
                        </label>
                        <Input
                            id="item_id"
                            value={connectForm.data.item_id}
                            onChange={(event) =>
                                connectForm.setData(
                                    'item_id',
                                    event.target.value.trim(),
                                )
                            }
                            placeholder="3fa85f64-5717-4562-b3fc-2c963f66afa6"
                            status={
                                connectForm.errors.item_id ? 'error' : undefined
                            }
                        />
                        {connectForm.errors.item_id && (
                            <p className="mt-1 text-sm text-rose-600">
                                {connectForm.errors.item_id}
                            </p>
                        )}
                    </div>
                    <div>
                        <label
                            htmlFor="sync_from"
                            className="mb-1 block text-sm font-medium text-slate-700"
                        >
                            Importar a partir de
                        </label>
                        <Input
                            id="sync_from"
                            type="date"
                            value={connectForm.data.sync_from}
                            onChange={(event) =>
                                connectForm.setData(
                                    'sync_from',
                                    event.target.value,
                                )
                            }
                            status={
                                connectForm.errors.sync_from
                                    ? 'error'
                                    : undefined
                            }
                        />
                        <p className="mt-1 text-xs text-slate-500">
                            Use a data a partir da qual você ainda não lançou
                            nada à mão, para evitar duplicidade.
                        </p>
                        {connectForm.errors.sync_from && (
                            <p className="mt-1 text-sm text-rose-600">
                                {connectForm.errors.sync_from}
                            </p>
                        )}
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button onClick={() => setIsConnectOpen(false)}>
                            Cancelar
                        </Button>
                        <Button
                            type="primary"
                            htmlType="submit"
                            loading={connectForm.processing}
                        >
                            Conectar e sincronizar
                        </Button>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}

function ConnectionCard({
    connection,
    accounts,
    busy,
    onSync,
    onRemove,
    onLink,
}: {
    connection: BankConnectionRow;
    accounts: BankPageProps['accounts'];
    busy: boolean;
    onSync: () => void;
    onRemove: () => void;
    onLink: (
        bankAccount: BankAccountRow,
        value: number | string | null,
    ) => void;
}) {
    const accountOptions = [
        ...accounts.map((account) => ({
            value: account.id,
            label: `${account.code} · ${account.name}`,
        })),
        { value: CREATE_ACCOUNT, label: '+ Criar conta nova com este nome' },
    ];

    return (
        <div className="rounded-3xl border border-slate-100 bg-slate-50/60 p-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <p className="text-lg font-semibold text-slate-900">
                        {connection.name ?? 'Banco'}
                    </p>
                    <p className="text-xs text-slate-500">
                        Última sincronização:{' '}
                        {connection.last_synced_at
                            ? new Date(
                                  connection.last_synced_at,
                              ).toLocaleString('pt-BR')
                            : 'nunca'}{' '}
                        · Importando desde {formatDate(connection.sync_from)}
                    </p>
                </div>
                <div className="flex gap-2">
                    <Button disabled={busy} onClick={onSync}>
                        Sincronizar
                    </Button>
                    <Button danger disabled={busy} onClick={onRemove}>
                        Remover
                    </Button>
                </div>
            </div>

            {connection.last_error && (
                <Alert
                    className="mt-3"
                    type="error"
                    showIcon
                    title={connection.last_error}
                />
            )}

            {!connection.last_error &&
                connection.status &&
                connection.status !== 'UPDATED' &&
                connection.status !== 'UPDATING' && (
                    <Alert
                        className="mt-3"
                        type="warning"
                        showIcon
                        title="O banco não terminou de atualizar (login vencido ou pedido de confirmação)."
                        description="Abra o Meu Pluggy e reconecte este banco. As transações do período que faltou entram na próxima sincronização."
                    />
                )}

            {connection.accounts.length > 0 && (
                <div className="mt-4 grid gap-3 md:grid-cols-2">
                    {connection.accounts.map((bankAccount) => {
                        const difference =
                            bankAccount.balance !== null &&
                            bankAccount.financy_balance !== null &&
                            bankAccount.type !== 'CREDIT'
                                ? Math.round(
                                      (bankAccount.balance -
                                          bankAccount.financy_balance) *
                                          100,
                                  ) / 100
                                : null;

                        return (
                            <div
                                key={bankAccount.id}
                                className="rounded-2xl bg-white p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <p className="font-semibold text-slate-900">
                                            {bankAccount.name}
                                        </p>
                                        <p className="text-xs text-slate-500">
                                            {accountTypeLabel(bankAccount)}
                                            {bankAccount.number
                                                ? ` · ${bankAccount.number}`
                                                : ''}
                                        </p>
                                    </div>
                                    <Tag
                                        color={
                                            bankAccount.type === 'CREDIT'
                                                ? 'purple'
                                                : 'blue'
                                        }
                                    >
                                        {accountTypeLabel(bankAccount)}
                                    </Tag>
                                </div>

                                <div className="mt-3 grid grid-cols-2 gap-2 text-sm">
                                    <div>
                                        <p className="text-xs text-slate-500">
                                            {bankAccount.type === 'CREDIT'
                                                ? 'Fatura no banco'
                                                : 'Saldo no banco'}
                                        </p>
                                        <p className="font-semibold">
                                            {bankAccount.balance !== null
                                                ? formatCurrency(
                                                      bankAccount.balance,
                                                  )
                                                : '--'}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-slate-500">
                                            Saldo no Financy Me
                                        </p>
                                        <p className="font-semibold">
                                            {bankAccount.financy_balance !==
                                            null
                                                ? formatCurrency(
                                                      bankAccount.financy_balance,
                                                  )
                                                : '--'}
                                        </p>
                                    </div>
                                </div>

                                {bankAccount.type === 'CREDIT' &&
                                    (bankAccount.bill_due_date ||
                                        bankAccount.credit_limit !== null) && (
                                        <div className="mt-2 space-y-1 text-xs text-slate-600">
                                            {bankAccount.bill_due_date && (
                                                <p>
                                                    Fecha{' '}
                                                    {formatDate(
                                                        bankAccount.bill_close_date,
                                                    )}{' '}
                                                    · vence{' '}
                                                    {formatDate(
                                                        bankAccount.bill_due_date,
                                                    )}
                                                    {bankAccount.minimum_payment !==
                                                    null
                                                        ? ` · mínimo ${formatCurrency(bankAccount.minimum_payment)}`
                                                        : ''}
                                                </p>
                                            )}
                                            {bankAccount.credit_limit !==
                                                null && (
                                                <p>
                                                    Limite livre{' '}
                                                    {formatCurrency(
                                                        bankAccount.available_credit_limit ??
                                                            0,
                                                    )}{' '}
                                                    de{' '}
                                                    {formatCurrency(
                                                        bankAccount.credit_limit,
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                    )}

                                {difference !== null && difference !== 0 && (
                                    <p className="mt-2 text-xs text-amber-700">
                                        Diferença de{' '}
                                        {formatCurrency(Math.abs(difference))}:
                                        falta conciliar algo ou ajustar o saldo
                                        inicial da conta.
                                    </p>
                                )}

                                <Select
                                    className="mt-3 w-full"
                                    placeholder="Vincular a uma conta do Financy Me"
                                    value={bankAccount.account_id ?? undefined}
                                    options={accountOptions}
                                    disabled={busy}
                                    showSearch
                                    optionFilterProp="label"
                                    onChange={(value) =>
                                        onLink(bankAccount, value)
                                    }
                                />
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
