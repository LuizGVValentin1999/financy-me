import FormEntityModal from '@/Components/FormEntityModal';
import LabeledInputField from '@/Components/form-fields/LabeledInputField';
import { FormEventHandler } from 'react';

interface CreateHouseModalProps {
    isOpen: boolean;
    onClose: () => void;
    onSubmit: FormEventHandler;
    isLoading: boolean;
    data: {
        name: string;
        code: string;
        house_password: string;
        house_password_confirmation: string;
    };
    setData: (data: {
        name: string;
        code: string;
        house_password: string;
        house_password_confirmation: string;
    }) => void;
    errors: Record<string, string>;
}

export default function CreateHouseModal({
    isOpen,
    onClose,
    onSubmit,
    isLoading,
    data,
    setData,
    errors,
}: CreateHouseModalProps) {
    return (
        <FormEntityModal
            isOpen={isOpen}
            onClose={onClose}
            onSubmit={onSubmit}
            processing={isLoading}
            sectionLabel="Casas"
            title="Criar nova casa"
            description="Defina um nome, um código único e uma senha para a nova casa."
            saveLabel="Criar Casa"
            maxWidth="xl"
        >
            <LabeledInputField
                id="name"
                label="Nome da Casa"
                value={data.name}
                onChange={(value) =>
                    setData({
                        ...data,
                        name: value,
                    })
                }
                placeholder="Ex: Casa da Praia"
                error={errors.name}
            />

            <div>
                <LabeledInputField
                    id="code"
                    label="Código da Casa"
                    value={data.code}
                    onChange={(value) =>
                        setData({
                            ...data,
                            code: value,
                        })
                    }
                    placeholder="Ex: praia-2024"
                    error={errors.code}
                />
                <p className="mt-1 text-xs text-slate-500">
                    Código único para entrar nesta casa. Apenas letras, números,
                    hífen e underscore.
                </p>
            </div>

            <LabeledInputField
                id="house_password"
                label="Senha da Casa"
                type="password"
                value={data.house_password}
                onChange={(value) =>
                    setData({
                        ...data,
                        house_password: value,
                    })
                }
                placeholder="Mínimo 6 caracteres"
                error={errors.house_password}
            />

            <LabeledInputField
                id="house_password_confirmation"
                label="Confirmar Senha"
                type="password"
                value={data.house_password_confirmation}
                onChange={(value) =>
                    setData({
                        ...data,
                        house_password_confirmation: value,
                    })
                }
                placeholder="Confirme a senha"
                error={errors.house_password_confirmation}
            />
        </FormEntityModal>
    );
}
