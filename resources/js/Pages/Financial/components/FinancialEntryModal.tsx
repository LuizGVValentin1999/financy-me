import LabeledInputField from '@/Components/form-fields/LabeledInputField';
import LabeledSelectField from '@/Components/form-fields/LabeledSelectField';
import FormEntityModal from '@/Components/FormEntityModal';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import SecondaryButton from '@/Components/SecondaryButton';
import { Segmented } from 'antd';
import { FormEvent } from 'react';

interface FinancialEntryModalProps {
    isOpen: boolean;
    onClose: () => void;
    onSubmit: (event: FormEvent<HTMLFormElement>) => void;
    processing: boolean;
    data: {
        account_id: string;
        category_id: string;
        direction: 'inflow' | 'outflow';
        amount: string;
        moved_at: string;
        description: string;
        status: 'paid' | 'planned';
    };
    errors: Record<string, string | undefined>;
    setData: (
        field:
            | 'account_id'
            | 'category_id'
            | 'direction'
            | 'amount'
            | 'moved_at'
            | 'description'
            | 'status',
        value: string,
    ) => void;
    title: string;
    sectionLabel: string;
    saveLabel: string;
    accountOptions: Array<{ value: string; label: string }>;
    categoryOptions: Array<{ value: string; label: string }>;
    directionOptions: Array<{ value: string; label: string }>;
    onDelete?: () => void;
    readOnly?: boolean;
    description?: string;
}

export default function FinancialEntryModal({
    isOpen,
    onClose,
    onSubmit,
    processing,
    data,
    errors,
    setData,
    title,
    sectionLabel,
    saveLabel,
    accountOptions,
    categoryOptions,
    directionOptions,
    onDelete,
    readOnly = false,
    description,
}: FinancialEntryModalProps) {
    return (
        <FormEntityModal
            isOpen={isOpen}
            onClose={onClose}
            onSubmit={onSubmit}
            processing={processing}
            sectionLabel={sectionLabel}
            title={title}
            description={description}
            saveLabel={saveLabel}
            onDelete={readOnly ? undefined : onDelete}
            actions={
                readOnly ? (
                    <div className="flex justify-end">
                        <SecondaryButton type="button" onClick={onClose}>
                            Fechar
                        </SecondaryButton>
                    </div>
                ) : undefined
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel htmlFor="direction" value="Tipo" />
                    <Segmented
                        id="direction"
                        block
                        size="large"
                        className="mt-2"
                        value={data.direction}
                        onChange={(value) =>
                            setData('direction', String(value))
                        }
                        options={directionOptions}
                        disabled={readOnly}
                    />
                    <InputError message={errors.direction} className="mt-2" />
                </div>
                <LabeledInputField
                    id="amount"
                    label="Valor"
                    type="money"
                    min="0.01"
                    step="0.01"
                    value={data.amount}
                    onChange={(value) => setData('amount', value)}
                    error={errors.amount}
                    disabled={readOnly}
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <LabeledSelectField
                    id="account_id"
                    label="Conta"
                    value={data.account_id}
                    onChange={(value) => setData('account_id', value)}
                    options={accountOptions}
                    error={errors.account_id}
                    disabled={readOnly}
                />
                <LabeledSelectField
                    id="category_id"
                    label="Categoria"
                    value={data.category_id}
                    onChange={(value) => setData('category_id', value)}
                    options={categoryOptions}
                    error={errors.category_id}
                    disabled={readOnly}
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <LabeledSelectField
                    id="status"
                    label="Situação"
                    value={data.status}
                    onChange={(value) => setData('status', value)}
                    options={[
                        {
                            value: 'paid',
                            label:
                                data.direction === 'inflow'
                                    ? 'Recebido'
                                    : 'Pago',
                        },
                        {
                            value: 'planned',
                            label: 'Previsto (a pagar/receber)',
                        },
                    ]}
                    error={errors.status}
                    disabled={readOnly}
                />
                <LabeledInputField
                    id="moved_at"
                    label={data.status === 'planned' ? 'Vencimento' : 'Data'}
                    type="date"
                    value={data.moved_at}
                    onChange={(value) => setData('moved_at', value)}
                    error={errors.moved_at}
                    disabled={readOnly}
                />
            </div>

            <div>
                <LabeledInputField
                    id="description"
                    label="Descrição"
                    value={data.description}
                    onChange={(value) => setData('description', value)}
                    error={errors.description}
                    disabled={readOnly}
                />
            </div>
        </FormEntityModal>
    );
}
