import { CircleAlert, Info, TrendingUp } from 'lucide-react';

const NOTICE_TONES = {
    positive: {
        box: 'border-emerald-200 bg-emerald-50',
        icon: 'text-emerald-600',
        Icon: TrendingUp,
    },
    warning: {
        box: 'border-amber-200 bg-amber-50',
        icon: 'text-amber-600',
        Icon: CircleAlert,
    },
    info: { box: 'border-sky-200 bg-sky-50', icon: 'text-sky-600', Icon: Info },
} as const;

export type NoticeTone = keyof typeof NOTICE_TONES;

/** Aviso curto em lista (<ul>), com cor por tom. */
export default function Notice({
    tone,
    title,
    description,
}: {
    tone: NoticeTone;
    title: string;
    description: string;
}) {
    const { box, icon, Icon } = NOTICE_TONES[tone];

    return (
        <li className={`flex gap-3 rounded-2xl border px-4 py-3 ${box}`}>
            <Icon className={`mt-0.5 h-4 w-4 shrink-0 ${icon}`} />
            <div className="min-w-0">
                <p className="text-sm font-semibold text-slate-900">{title}</p>
                <p className="mt-0.5 text-sm leading-5 text-slate-600">
                    {description}
                </p>
            </div>
        </li>
    );
}
