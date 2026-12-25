export default function StatCard({
    label,
    value,
    hint,
    tone = 'bg-[#f8f4ec]',
    className = '',
}: {
    label: string;
    value: string;
    hint: string;
    tone?: string;
    className?: string;
}) {
    return (
        <div
            className={`relative min-w-0 overflow-hidden rounded-[22px] border border-white/70 p-3.5 shadow-[0_10px_30px_-22px_rgba(15,23,42,0.55)] transition duration-200 hover:-translate-y-0.5 hover:shadow-[0_20px_40px_-28px_rgba(15,23,42,0.65)] sm:rounded-[28px] sm:p-5 ${tone} ${className}`}
        >
            <div className="pointer-events-none absolute inset-x-0 top-0 h-14 bg-gradient-to-b from-white/55 to-transparent" />
            <p className="relative text-[0.62rem] uppercase leading-4 tracking-[0.14em] text-slate-500 sm:text-xs sm:tracking-[0.24em]">
                {label}
            </p>
            <p className="relative mt-2 whitespace-nowrap text-lg font-semibold leading-tight tabular-nums text-slate-900 sm:mt-4 sm:text-2xl 2xl:text-[1.75rem]">
                {value}
            </p>
            <p className="relative mt-1.5 text-xs leading-5 text-slate-600 sm:mt-3 sm:text-sm sm:leading-6">
                {hint}
            </p>
        </div>
    );
}
