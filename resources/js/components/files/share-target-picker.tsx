import { SearchablePicker, type PickerOption } from '@/components/searchable-picker';
import { useTranslation } from '@/hooks/use-translation';

interface Named {
    id: number;
    name: string;
}

interface ShareTargetPickerProps {
    clients: Named[];
    groups: Named[];
    /** `client:12`, `group:3`, or '' for nothing chosen. */
    value: string;
    onChange: (value: string) => void;
}

/**
 * Picks the client or group to share a file or a folder with.
 *
 * Searchable rather than a `<Select>`: an installation can have hundreds of
 * clients, and scrolling to one of them was the only way to reach it.
 */
export function ShareTargetPicker({ clients, groups, value, onChange }: ShareTargetPickerProps) {
    const { t } = useTranslation();

    const options: PickerOption<string>[] = [
        ...clients.map((client) => ({ id: `client:${client.id}`, label: client.name })),
        ...groups.map((group) => ({ id: `group:${group.id}`, label: `${t('Group')}: ${group.name}` })),
    ];

    return (
        <SearchablePicker
            // A recipient leaves the list once shared with. Starting over
            // then clears the search that found them, which would otherwise
            // go on filtering a list they are no longer in.
            key={options.length}
            options={options}
            value={value === '' ? null : value}
            onChange={(id) => onChange(id ?? '')}
            searchPlaceholder={t('Search by client or group')}
            emptyLabel={(search) => (search === '' ? t('There is nobody left to share with.') : t('Nothing matches ":search".', { search }))}
            className="min-w-0 flex-1"
        />
    );
}
