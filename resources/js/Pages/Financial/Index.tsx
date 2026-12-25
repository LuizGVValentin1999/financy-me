import DangerButton from '@/Components/DangerButton';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import {
    ResponsiveCard,
    ResponsiveCardHeader,
    ResponsiveCardPill,
    ResponsiveCardPills,
} from '@/Components/responsive-table/ResponsiveCard';
import ResponsiveDataTable from '@/Components/ResponsiveDataTable';
import ResponsiveDateRangePicker from '@/Components/ResponsiveDateRangePicker';
import SectionCard from '@/Components/SectionCard';
import TableTextFilterDropdown from '@/Components/TableTextFilterDropdown';
import { useAntdApp } from '@/hooks/useAntdApp';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { relativeDayLabel, todayDateInputValue } from '@/lib/date';
import { formatCurrency, formatDate } from '@/lib/format';
import FinancialEntryModal from '@/Pages/Financial/components/FinancialEntryModal';
import type {
    EntryRow,
    EntryTableRecord,
    FinancialPageProps,
} from '@/Pages/Financial/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Button, Checkbox, Select, Space, Tag } from 'antd';
import type { ColumnsType, FilterDropdownProps } from 'antd/es/table/interface';
import dayjs from 'dayjs';
import { FormEvent, Key, useMemo, useState } from 'react';

type QuickFilter = 'all' | 'outflow' | 'inflow' | 'pending' | 'month';

const QUICK_FILTERS: Array<{ value: QuickFilter; label: string }> = [
    { value: 'all', label: 'Todos' },
    { value: 'month', label: 'Este mês' },
    { value: 'outflow', label: 'Saídas' },
    { value: 'inflow', label: 'Entradas' },
    { value: 'pending', label: 'A pagar/receber' },
];

function statusTag(record: {
    status: 'paid' | 'planned';
    moved_at: string | null;
    recurring_entry_id: number | null;
}) {
    if (record.status === 'planned') {
        const overdue = Boolean(
            record.moved_at && record.moved_at < todayDateInputValue(),
        );
        return (
            <Tag color={overdue ? 'red' : 'gold'}>
                {overdue ? 'Atrasado' : 'Previsto'}
                {record.recurring_entry_id ? ' · fixa' : ''}
            </Tag>
        );
    }

    if (record.moved_at && record.moved_at > todayDateInputValue()) {
        return <Tag color="blue">Futuro</Tag>;
    }

    return <Tag color="green">Realizado</Tag>;
}

export default function FinancialIndex({
    accounts,
    categories,
    entries,
}: FinancialPageProps) {
    const [isCreateModalOpen, setIsCreateModalOpen] = useState(false);
    const [editingEntry, setEditingEntry] = useState<EntryRow | null>(null);
    const [isViewingReadonlyEntry, setIsViewingReadonlyEntry] = useState(false);
    const [selectedRowKeys, setSelectedRowKeys] = useState<Key[]>([]);
    const [periodStartDate, setPeriodStartDate] = useState('');
    const [periodEndDate, setPeriodEndDate] = useState('');
    const [quickFilter, setQuickFilter] = useState<QuickFilter>('all');
    const { message, modal } = useAntdApp();

    const { data, setData, post, processing, errors, reset, clearErrors } =
        useForm({
            account_id: '',
            category_id: '',
            direction: 'outflow' as 'inflow' | 'outflow',
            amount: '',
            moved_at: todayDateInputValue(),
            description: '',
            status: 'paid' as 'paid' | 'planned',
        });

    const {
        data: editData,
        setData: setEditData,
        patch,
        processing: editProcessing,
        errors: editErrors,
        reset: resetEdit,
        clearErrors: clearEditErrors,
    } = useForm({
        account_id: '',
        category_id: '',
        direction: 'outflow' as 'inflow' | 'outflow',
        amount: '',
        moved_at: '',
        description: '',
        status: 'paid' as 'paid' | 'planned',
    });

    const closeCreateModal = () => {
        setIsCreateModalOpen(false);
        reset();
        clearErrors();
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        post(route('financial.store'), {
            preserveScroll: true,
            onSuccess: () => {
                message.success('Lançamento criado com sucesso!');
                reset();
                setIsCreateModalOpen(false);
            },
            onError: () => message.error('Erro ao criar lançamento'),
        });
    };

    const closeEditModal = () => {
        setEditingEntry(null);
        setIsViewingReadonlyEntry(false);
        resetEdit();
        clearEditErrors();
    };

    const openEditModal = (entry: EntryRow) => {
        setEditingEntry(entry);
        setIsViewingReadonlyEntry(entry.origin !== 'manual');
        setEditData({
            account_id: entry.account_id ? String(entry.account_id) : '',
            category_id: entry.category_id ? String(entry.category_id) : '',
            direction: entry.direction,
            amount: String(entry.amount),
            moved_at: entry.moved_at ?? todayDateInputValue(),
            description: entry.description ?? '',
            status: entry.status,
        });
        clearEditErrors();
    };

    const submitEdit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        if (!editingEntry) {
            return;
        }

        if (isViewingReadonlyEntry) {
            closeEditModal();
            return;
        }

        patch(route('financial.update', editingEntry.id), {
            preserveScroll: true,
            onSuccess: () => {
                message.success('Lançamento atualizado com sucesso!');
                closeEditModal();
            },
            onError: () => message.error('Erro ao atualizar lançamento'),
        });
    };

    const deleteEditingEntry = () => {
        if (!editingEntry) {
            return;
        }

        modal.confirm({
            title: 'Confirmar exclusão',
            content: 'Excluir este lançamento?',
            okText: 'Sim',
            cancelText: 'Não',
            onOk: () => {
                router.delete(route('financial.destroy', editingEntry.id), {
                    preserveScroll: true,
                    onSuccess: () => {
                        message.success('Lançamento excluído com sucesso!');
                        closeEditModal();
                    },
                    onError: () => message.error('Erro ao excluir lançamento'),
                });
            },
        });
    };

    const deleteSelectedEntries = () => {
        if (selectedRowKeys.length === 0) {
            return;
        }

        const total = selectedRowKeys.length;

        modal.confirm({
            title: 'Confirmar exclusão',
            content:
                total === 1
                    ? 'Excluir 1 lançamento manual selecionado?'
                    : `Excluir ${total} lançamentos manuais selecionados?`,
            okText: 'Sim',
            cancelText: 'Não',
            onOk: () => {
                router.delete(route('financial.destroy-many'), {
                    data: {
                        ids: selectedRowKeys.map((key) => Number(key)),
                    },
                    preserveScroll: true,
                    onSuccess: () => {
                        message.success(
                            `${selectedRowKeys.length} lançamentos excluídos com sucesso!`,
                        );
                        setSelectedRowKeys([]);
                    },
                    onError: () => message.error('Erro ao excluir lançamentos'),
                });
            },
        });
    };

    const manualIds = useMemo(
        () =>
            new Set(
                entries
                    .filter((entry) => entry.origin === 'manual')
                    .map((entry) => String(entry.id)),
            ),
        [entries],
    );

    const directionOptions = useMemo(
        () => [
            { value: 'inflow', label: 'Entrada' },
            { value: 'outflow', label: 'Saída' },
        ],
        [],
    );

    const accountOptions = useMemo(
        () => [
            { value: '', label: 'Sem conta' },
            ...accounts.map((account) => ({
                value: String(account.id),
                label: `${account.code} - ${account.name}`,
            })),
        ],
        [accounts],
    );

    const categoryOptions = useMemo(
        () => [
            { value: '', label: 'Sem categoria' },
            ...categories.map((category) => ({
                value: String(category.id),
                label: `${category.code} - ${category.name}`,
            })),
        ],
        [categories],
    );

    const getTextFilter = (
        dataIndex: keyof EntryRow,
        placeholder: string,
    ): ColumnsType<EntryTableRecord>[number] => ({
        filterDropdown: ({
            selectedKeys,
            setSelectedKeys,
            confirm,
            clearFilters,
        }: FilterDropdownProps) => (
            <TableTextFilterDropdown
                selectedKeys={selectedKeys}
                setSelectedKeys={setSelectedKeys}
                confirm={confirm}
                clearFilters={clearFilters}
                placeholder={placeholder}
            />
        ),
        onFilter: (value: Key | boolean, record: EntryTableRecord) =>
            String(record[dataIndex] ?? '')
                .toLowerCase()
                .includes(String(value).toLowerCase()),
    });

    const filteredEntries = useMemo(
        () =>
            entries.filter((entry) => {
                if (
                    quickFilter === 'outflow' &&
                    entry.direction !== 'outflow'
                ) {
                    return false;
                }
                if (quickFilter === 'inflow' && entry.direction !== 'inflow') {
                    return false;
                }
                if (quickFilter === 'pending' && entry.status !== 'planned') {
                    return false;
                }
                if (
                    quickFilter === 'month' &&
                    entry.moved_at?.slice(0, 7) !==
                        todayDateInputValue().slice(0, 7)
                ) {
                    return false;
                }

                if (!entry.moved_at) {
                    return !periodStartDate && !periodEndDate;
                }

                const movedAt = dayjs(entry.moved_at).format('YYYY-MM-DD');

                if (periodStartDate && movedAt < periodStartDate) {
                    return false;
                }

                if (periodEndDate && movedAt > periodEndDate) {
                    return false;
                }

                return true;
            }),
        [entries, periodEndDate, periodStartDate, quickFilter],
    );

    const dataSource: EntryTableRecord[] = filteredEntries.map((entry) => ({
        ...entry,
        key: String(entry.id),
    }));

    const columns: ColumnsType<EntryTableRecord> = [
        {
            title: 'Data',
            dataIndex: 'moved_at',
            key: 'moved_at',
            sorter: (a, b) =>
                String(a.moved_at ?? '').localeCompare(
                    String(b.moved_at ?? ''),
                ),
            render: (value: string | null) => formatDate(value),
        },
        {
            title: 'Tipo',
            dataIndex: 'direction',
            key: 'direction',
            render: (value: 'inflow' | 'outflow') => (
                <Tag color={value === 'inflow' ? 'green' : 'red'}>
                    {value === 'inflow' ? 'Entrada' : 'Saída'}
                </Tag>
            ),
        },
        {
            title: 'Valor',
            dataIndex: 'amount',
            key: 'amount',
            align: 'right',
            sorter: (a, b) => a.amount - b.amount,
            render: (_: number, record) => (
                <span
                    className={
                        record.direction === 'inflow'
                            ? 'font-semibold text-green-700'
                            : 'font-semibold text-red-700'
                    }
                >
                    {record.direction === 'inflow' ? '+' : '-'}{' '}
                    {formatCurrency(record.amount)}
                </span>
            ),
        },
        {
            title: 'Conta',
            dataIndex: 'account',
            key: 'account',
            render: (_: unknown, record) =>
                record.account
                    ? `${record.account.code} - ${record.account.name}`
                    : '--',
            filterDropdown: ({
                selectedKeys,
                setSelectedKeys,
                confirm,
                clearFilters,
            }: FilterDropdownProps) => (
                <div className="w-72 p-3">
                    <Select
                        mode="multiple"
                        value={selectedKeys.map(String)}
                        placeholder="Filtrar contas"
                        className="w-full"
                        onChange={(values: string[]) => setSelectedKeys(values)}
                        options={accounts.map((account) => ({
                            value: String(account.id),
                            label: `${account.code} - ${account.name}`,
                        }))}
                        allowClear
                        maxTagCount="responsive"
                    />
                    <Space className="mt-3">
                        <Button
                            type="primary"
                            size="small"
                            onClick={() => confirm()}
                        >
                            Aplicar
                        </Button>
                        <Button
                            size="small"
                            onClick={() => {
                                clearFilters?.();
                                confirm();
                            }}
                        >
                            Limpar
                        </Button>
                    </Space>
                </div>
            ),
            onFilter: (value: Key | boolean, record: EntryTableRecord) =>
                String(record.account?.id ?? '') === String(value),
        },
        {
            title: 'Categoria',
            dataIndex: 'category',
            key: 'category',
            render: (_: unknown, record) =>
                record.category ? (
                    <Tag color="cyan">{record.category.name}</Tag>
                ) : (
                    '--'
                ),
        },
        {
            title: 'Situação',
            dataIndex: 'status',
            key: 'status',
            filters: [
                { text: 'Realizado', value: 'paid' },
                { text: 'Previsto', value: 'planned' },
            ],
            onFilter: (value, record) => record.status === value,
            render: (_: unknown, record) => statusTag(record),
        },
        {
            title: 'Origem',
            dataIndex: 'origin',
            key: 'origin',
            render: (value: string) => {
                if (value === 'manual') return 'Manual';
                if (value === 'manual_purchase') return 'Compra manual';
                if (value === 'invoice_purchase') return 'Compra importada';
                if (value === 'bank_import') return 'Open Finance';
                if (value === 'invoice_discount') return 'Desconto de nota';
                return value;
            },
        },
        {
            title: 'Descrição',
            dataIndex: 'description',
            key: 'description',
            ellipsis: true,
            render: (value: string | null) => value || '--',
            ...getTextFilter('description', 'Filtrar por descrição'),
        },
    ];

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Financeiro
                        </p>
                        <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                            Entradas e saídas das contas.
                        </h1>
                    </div>
                    <PrimaryButton
                        type="button"
                        onClick={() => setIsCreateModalOpen(true)}
                        className="w-full justify-center sm:w-auto"
                    >
                        Novo lançamento
                    </PrimaryButton>
                </div>
            }
        >
            <Head title="Financeiro" />

            <SectionCard
                title="Lançamentos financeiros"
                description={`${filteredEntries.length} lançamentos no histórico${periodStartDate || periodEndDate ? ' no período filtrado' : ''}.`}
                actions={
                    <div className="flex w-full flex-col gap-3 lg:w-auto lg:flex-row lg:flex-wrap lg:items-end lg:justify-end">
                        <div className="w-full lg:w-auto">
                            <InputLabel value="Período" />
                            <ResponsiveDateRangePicker
                                value={[
                                    periodStartDate
                                        ? dayjs(periodStartDate)
                                        : null,
                                    periodEndDate ? dayjs(periodEndDate) : null,
                                ]}
                                onChange={([startDate, endDate]) => {
                                    setPeriodStartDate(
                                        startDate
                                            ? startDate.format('YYYY-MM-DD')
                                            : '',
                                    );
                                    setPeriodEndDate(
                                        endDate
                                            ? endDate.format('YYYY-MM-DD')
                                            : '',
                                    );
                                }}
                                className="mt-2 w-full min-w-0 lg:min-w-[336px]"
                                placeholder={['De', 'Até']}
                            />
                        </div>

                        {selectedRowKeys.length > 0 ? (
                            <DangerButton
                                type="button"
                                onClick={deleteSelectedEntries}
                            >
                                Excluir selecionados ({selectedRowKeys.length})
                            </DangerButton>
                        ) : null}
                    </div>
                }
            >
                <div
                    className="app-no-scrollbar -mx-1 mb-4 flex gap-2 overflow-x-auto px-1 pb-1"
                    role="group"
                    aria-label="Filtros rápidos"
                >
                    {QUICK_FILTERS.map((filter) => (
                        <button
                            key={filter.value}
                            type="button"
                            aria-pressed={quickFilter === filter.value}
                            onClick={() => setQuickFilter(filter.value)}
                            className={`shrink-0 rounded-full border px-4 py-1.5 text-sm font-semibold transition ${
                                quickFilter === filter.value
                                    ? 'border-slate-900 bg-slate-900 text-white'
                                    : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
                            }`}
                        >
                            {filter.label}
                        </button>
                    ))}
                </div>

                <ResponsiveDataTable<EntryTableRecord>
                    rowKey="key"
                    columns={columns}
                    dataSource={dataSource}
                    searchEnabled
                    searchPlaceholder="Buscar por descrição, conta ou categoria"
                    mobileGroupBy={(record) => record.moved_at ?? ''}
                    mobileGroupHeader={(day, records) => {
                        const total = records.reduce(
                            (sum, item) =>
                                sum +
                                (item.direction === 'inflow'
                                    ? item.amount
                                    : -item.amount),
                            0,
                        );
                        return (
                            <>
                                <span className="text-sm font-semibold text-slate-700">
                                    {relativeDayLabel(day || null)}
                                </span>
                                <span
                                    className={`text-sm font-semibold ${total < 0 ? 'text-red-600' : 'text-green-700'}`}
                                >
                                    {total < 0 ? '-' : '+'}{' '}
                                    {formatCurrency(Math.abs(total))}
                                </span>
                            </>
                        );
                    }}
                    searchFields={[
                        'description',
                        'account.name',
                        'account.code',
                        'category.name',
                        'moved_at',
                    ]}
                    rowSelection={{
                        selectedRowKeys,
                        onChange: (keys) =>
                            setSelectedRowKeys(
                                keys.filter((key) =>
                                    manualIds.has(String(key)),
                                ),
                            ),
                        getCheckboxProps: (record) => ({
                            disabled: record.origin !== 'manual',
                        }),
                    }}
                    pagination={{ pageSize: 12, showSizeChanger: true }}
                    size="middle"
                    scroll={{ x: 1200 }}
                    rowClassName={(record) =>
                        record.origin === 'manual'
                            ? 'cursor-pointer'
                            : 'cursor-pointer opacity-90'
                    }
                    onRow={(record) => ({
                        onClick: (event) => {
                            const target = event.target as HTMLElement;
                            if (
                                target.closest(
                                    'button, a, input, label, textarea, .ant-checkbox-wrapper, .ant-checkbox',
                                )
                            ) {
                                return;
                            }
                            openEditModal(record);
                        },
                    })}
                    mobileRenderCard={(record, mobileMeta) => {
                        const originLabel =
                            record.origin === 'manual'
                                ? 'Manual'
                                : record.origin === 'manual_purchase'
                                  ? 'Compra manual'
                                  : record.origin === 'invoice_purchase'
                                    ? 'Compra importada'
                                    : record.origin === 'invoice_discount'
                                      ? 'Desconto de nota'
                                      : record.origin;

                        return (
                            <ResponsiveCard key={record.key}>
                                <div className="flex items-start gap-3">
                                    <Checkbox
                                        checked={mobileMeta.isSelected}
                                        disabled={mobileMeta.selectionDisabled}
                                        onChange={(event) =>
                                            mobileMeta.toggleSelected(
                                                event.target.checked,
                                            )
                                        }
                                    />

                                    <button
                                        type="button"
                                        className="min-w-0 flex-1 text-left"
                                        onClick={() => openEditModal(record)}
                                    >
                                        <ResponsiveCardHeader
                                            title={
                                                record.description ||
                                                'Sem descrição'
                                            }
                                            subtitle={[
                                                record.account?.name ??
                                                    'Sem conta',
                                                record.category?.name,
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                            trailing={
                                                <span
                                                    className={`rounded-full px-3 py-1 text-sm font-semibold ${
                                                        record.direction ===
                                                        'inflow'
                                                            ? 'bg-green-100 text-green-700'
                                                            : 'bg-red-100 text-red-700'
                                                    }`}
                                                >
                                                    {record.direction ===
                                                    'inflow'
                                                        ? '+'
                                                        : '-'}{' '}
                                                    {formatCurrency(
                                                        record.amount,
                                                    )}
                                                </span>
                                            }
                                        />

                                        {record.status === 'planned' ||
                                        record.origin !== 'manual' ? (
                                            <ResponsiveCardPills>
                                                {record.status === 'planned'
                                                    ? statusTag(record)
                                                    : null}
                                                {record.origin !== 'manual' ? (
                                                    <ResponsiveCardPill>
                                                        {originLabel}
                                                    </ResponsiveCardPill>
                                                ) : null}
                                            </ResponsiveCardPills>
                                        ) : null}
                                    </button>
                                </div>
                            </ResponsiveCard>
                        );
                    }}
                />
            </SectionCard>

            <FinancialEntryModal
                isOpen={Boolean(editingEntry)}
                onClose={closeEditModal}
                onSubmit={submitEdit}
                processing={editProcessing}
                data={editData}
                errors={editErrors}
                setData={(field, value) =>
                    setEditData(field as keyof typeof editData, value as never)
                }
                title={
                    isViewingReadonlyEntry
                        ? 'Detalhes do lançamento'
                        : 'Editar lançamento'
                }
                sectionLabel="Financeiro"
                saveLabel="Salvar alterações"
                description={
                    isViewingReadonlyEntry
                        ? 'Este lançamento foi gerado automaticamente. Os campos ficam bloqueados para consulta.'
                        : 'Ajuste os dados do lançamento manual.'
                }
                accountOptions={accountOptions}
                categoryOptions={categoryOptions}
                directionOptions={directionOptions}
                onDelete={
                    isViewingReadonlyEntry ? undefined : deleteEditingEntry
                }
                readOnly={isViewingReadonlyEntry}
            />

            <FinancialEntryModal
                isOpen={isCreateModalOpen}
                onClose={closeCreateModal}
                onSubmit={submit}
                processing={processing}
                data={data}
                errors={errors}
                setData={(field, value) =>
                    setData(field as keyof typeof data, value as never)
                }
                title="Novo lançamento"
                sectionLabel="Financeiro"
                saveLabel="Criar lançamento"
                accountOptions={accountOptions}
                categoryOptions={categoryOptions}
                directionOptions={directionOptions}
            />
        </AuthenticatedLayout>
    );
}
