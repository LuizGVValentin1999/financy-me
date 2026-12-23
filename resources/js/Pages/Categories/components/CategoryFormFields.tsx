import LabeledInputField from '@/Components/form-fields/LabeledInputField';
import LabeledTextAreaField from '@/Components/form-fields/LabeledTextAreaField';

type CategoryFormData = {
    code: string;
    name: string;
    color: string;
    // Opcional: a criação rápida de categoria nas compras não pede orçamento.
    monthly_budget?: string;
    description: string;
};

interface CategoryFormFieldsProps {
    data: CategoryFormData;
    errors: Record<string, string | undefined>;
    idPrefix?: string;
    onFieldChange: (field: keyof CategoryFormData, value: string) => void;
}

export default function CategoryFormFields({
    data,
    errors,
    idPrefix = '',
    onFieldChange,
}: CategoryFormFieldsProps) {
    const id = (field: keyof CategoryFormData) =>
        idPrefix ? `${idPrefix}_${field}` : field;

    return (
        <>
            <div className="grid gap-4 sm:grid-cols-[1fr,150px]">
                <LabeledInputField
                    id={id('name')}
                    label="Nome"
                    value={data.name}
                    onChange={(value) => onFieldChange('name', value)}
                    error={errors.name}
                />

                <LabeledInputField
                    id={id('code')}
                    label="Código"
                    value={data.code}
                    onChange={(value) => onFieldChange('code', value)}
                    error={errors.code}
                    className="mt-2 block w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 font-mono text-sm"
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <LabeledInputField
                    id={id('color')}
                    label="Cor"
                    type="color"
                    value={data.color}
                    onChange={(value) => onFieldChange('color', value)}
                    error={errors.color}
                    className="mt-2 block h-12 w-full cursor-pointer rounded-2xl border border-slate-200 bg-white"
                />

                {data.monthly_budget !== undefined && (
                    <LabeledInputField
                        id={id('monthly_budget')}
                        label="Orçamento mensal (opcional)"
                        type="number"
                        min="0.01"
                        step="0.01"
                        placeholder="Ex.: 1000"
                        value={data.monthly_budget}
                        onChange={(value) =>
                            onFieldChange('monthly_budget', value)
                        }
                        error={errors.monthly_budget}
                    />
                )}
            </div>

            <LabeledTextAreaField
                id={id('description')}
                label="Descrição"
                rows={5}
                value={data.description}
                onChange={(value) => onFieldChange('description', value)}
                error={errors.description}
            />
        </>
    );
}
