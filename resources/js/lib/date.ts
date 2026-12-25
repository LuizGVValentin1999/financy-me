import dayjs from 'dayjs';

export function todayDateInputValue() {
    return dayjs().format('YYYY-MM-DD');
}

export function parseDatePreservingLocalDay(value: string) {
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        const [year, month, day] = value.split('-').map(Number);
        return new Date(year, month - 1, day);
    }

    const normalizedValue = value.includes('T')
        ? value
        : value.includes(' ')
          ? value.replace(' ', 'T')
          : `${value}T00:00:00`;

    return new Date(normalizedValue);
}

const weekdayFormatter = new Intl.DateTimeFormat('pt-BR', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
});
const weekdayYearFormatter = new Intl.DateTimeFormat('pt-BR', {
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    year: 'numeric',
});

/** "Hoje", "Ontem", "Amanhã" ou "sex., 19 de dez." (com ano se não for o atual). */
export function relativeDayLabel(value?: string | null) {
    if (!value) return 'Sem data';

    const day = dayjs(value.slice(0, 10));
    const today = dayjs(todayDateInputValue());
    const diff = day.diff(today, 'day');

    if (diff === 0) return 'Hoje';
    if (diff === -1) return 'Ontem';
    if (diff === 1) return 'Amanhã';

    const formatter =
        day.year() === today.year() ? weekdayFormatter : weekdayYearFormatter;
    const label = formatter.format(day.toDate());
    return label.charAt(0).toUpperCase() + label.slice(1);
}
