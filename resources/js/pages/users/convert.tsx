import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { FilterField, ListToolbar } from '@/components/list-toolbar';
import { Pagination, PaginationMeta } from '@/components/pagination';
import { TableShell } from '@/components/table-shell';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useListQuery } from '@/hooks/use-list-query';
import { useTranslation } from '@/hooks/use-translation';
import AppLayout from '@/layouts/app-layout';

type Direction = 'to_client' | 'to_staff';

interface Consequences {
    api_tokens: number;
    assigned_clients: number;
    managed_by: number;
    group_memberships: number;
    files_shared_with_them: number;
    content: { files: number; folders: number };
}

interface AccountRow {
    id: number;
    name: string;
    email: string;
    role: string | null;
    active: boolean;
    account_requested: boolean;
    is_self: boolean;
    is_last_administrator: boolean;
    requires_new_password: boolean;
    keeps_sign_in_source: boolean;
    auth_source: string;
    consequences: Consequences;
}

/** What the last batch did; flashed once by the bulk endpoint. */
interface ConversionReport {
    direction: Direction;
    converted: { id: number; name: string; role: string | null }[];
    skipped: { id: number; name: string; reason: string }[];
    missing: number;
}

interface RoleOption {
    id: number;
    name: string;
    is_system: boolean;
    client_scoped: boolean;
}

interface ConvertProps {
    direction: Direction;
    filters: { search: string | null };
    accounts: AccountRow[];
    pagination: PaginationMeta;
    roles: RoleOption[];
    clients: { id: number; name: string }[];
    report: ConversionReport | null;
}

/**
 * Singular/plural chosen here rather than left as ":count items" with a 1
 * in it. Elsewhere the app tolerates that (":count downloads" in a row
 * subtitle), but this screen's numbers are the entire safety story of a
 * destructive action and get read closely.
 */
function plural(t: Translate, count: number, one: string, many: string) {
    return count === 1 ? t(one) : t(many, { count });
}

export default function ConvertAccounts({ direction, filters, accounts, pagination, roles, clients, report }: ConvertProps) {
    const { t } = useTranslation();
    const [target, setTarget] = useState<AccountRow | null>(null);
    const [selected, setSelected] = useState<number[]>([]);
    const [bulkOpen, setBulkOpen] = useState(false);

    // A selection is of the rows on screen. Another page, another search
    // or the other direction is a different list, and ids carried over
    // from the last one would be converted without ever being looked at.
    const pageKey = accounts.map((row) => row.id).join(',');
    useEffect(() => {
        setSelected([]);
    }, [pageKey, direction]);

    const { values, set } = useListQuery('users.convert', { direction, search: filters.search ?? '' }, { direction: 'to_client', search: '' });

    const breadcrumbs: BreadcrumbItem[] = [{ title: t('Convert accounts'), href: '/users/convert' }];

    const toClient = direction === 'to_client';

    // Mirrors the server's guards, so a row that cannot be converted says
    // why before the request is ever made — the same approach users/index
    // takes with is_last_administrator.
    const blockedReason = (row: AccountRow): string | null => {
        if (row.is_self) return t('You cannot convert your own account.');
        if (toClient && row.is_last_administrator) return t('This is the last active administrator account.');
        if (!toClient && row.account_requested) return t('Approve or deny this account request before converting it.');
        return null;
    };

    const selectable = accounts.filter((row) => blockedReason(row) === null);
    const selectedRows = selectable.filter((row) => selected.includes(row.id));
    const allSelected = selectable.length > 0 && selectedRows.length === selectable.length;

    const toggle = (id: number, checked: boolean) =>
        setSelected((current) => (checked ? [...current.filter((other) => other !== id), id] : current.filter((other) => other !== id)));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('Convert accounts')} />

            <div className="px-4 py-6">
                <Heading
                    title={t('Convert accounts')}
                    description={t('Move an account between staff and clients. Files they uploaded are always kept.')}
                />

                {report !== null && <ReportPanel report={report} />}

                <nav className="mb-6 flex gap-1 border-b">
                    {(['to_client', 'to_staff'] as Direction[]).map((key) => (
                        <button
                            type="button"
                            key={key}
                            onClick={() => set('direction', key)}
                            className={`border-b-2 px-3 py-2 text-sm ${direction === key ? 'border-primary text-foreground font-medium' : 'text-muted-foreground border-transparent'}`}
                        >
                            {key === 'to_client' ? t('Staff → client') : t('Client → staff')}
                        </button>
                    ))}
                </nav>

                <ListToolbar showClear={values.search !== ''} onClear={() => set('search', '')}>
                    <FilterField label={t('Search')} htmlFor="convert-search">
                        <Input
                            id="convert-search"
                            type="search"
                            placeholder={t('Name or email address')}
                            className="w-64"
                            value={values.search}
                            onChange={(e) => set('search', e.target.value, true)}
                        />
                    </FilterField>
                </ListToolbar>

                <div className="bg-muted/40 mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-2">
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={allSelected}
                            disabled={selectable.length === 0}
                            onCheckedChange={(checked) => setSelected(checked === true ? selectable.map((row) => row.id) : [])}
                        />
                        {t('Select all on this page')}
                    </label>
                    <div className="flex items-center gap-3">
                        <p className="text-muted-foreground text-sm" aria-live="polite">
                            {t(':count selected', { count: selectedRows.length })}
                        </p>
                        <Button variant="outline" size="sm" disabled={selectedRows.length === 0} onClick={() => setBulkOpen(true)}>
                            {toClient ? t('Convert selected to clients') : t('Convert selected to staff')}
                        </Button>
                    </div>
                </div>

                <TableShell
                    columns={[
                        { label: t('Select'), srOnly: true },
                        t('Name'),
                        t('Email address'),
                        toClient ? t('Role') : t('Status'),
                        ...(toClient ? [] : [t('Signs in with')]),
                        t('Will be revoked'),
                        null,
                    ]}
                    isEmpty={accounts.length === 0}
                    emptyMessage={<>{t('No accounts match these filters.')}</>}
                >
                    {accounts.map((row) => {
                        const blocked = blockedReason(row);
                        const revoked = toClient ? row.consequences.api_tokens + row.consequences.assigned_clients : row.consequences.managed_by;

                        return (
                            <tr key={row.id} className="border-b last:border-0">
                                <td className="w-8 py-2.5 pl-4">
                                    <Checkbox
                                        aria-label={t('Select :name', { name: row.name })}
                                        checked={blocked === null && selected.includes(row.id)}
                                        disabled={blocked !== null}
                                        onCheckedChange={(checked) => toggle(row.id, checked === true)}
                                    />
                                </td>
                                <td className="px-4 py-2.5 font-medium">{row.name}</td>
                                <td className="text-muted-foreground px-4 py-2.5">{row.email}</td>
                                <td className="px-4 py-2.5">
                                    {toClient ? (
                                        (row.role ?? '—')
                                    ) : (
                                        <Badge variant={row.active ? 'secondary' : 'destructive'}>
                                            {row.account_requested ? t('Pending approval') : row.active ? t('Active') : t('Inactive')}
                                        </Badge>
                                    )}
                                </td>
                                {!toClient && <td className="text-muted-foreground px-4 py-2.5">{signInLabel(t, row.auth_source)}</td>}
                                <td className="text-muted-foreground px-4 py-2.5">
                                    {revoked === 0 ? t('Nothing') : plural(t, revoked, '1 item', ':count items')}
                                </td>
                                <td className="px-4 py-2.5 text-right">
                                    {blocked !== null ? (
                                        <Button variant="ghost" size="sm" className="text-muted-foreground" disabled title={blocked}>
                                            {t('Convert')}
                                        </Button>
                                    ) : (
                                        <Button variant="outline" size="sm" onClick={() => setTarget(row)}>
                                            {t('Convert')}
                                        </Button>
                                    )}
                                </td>
                            </tr>
                        );
                    })}
                </TableShell>

                <Pagination meta={pagination} />
            </div>

            {target !== null && (
                <ConvertDialog account={target} direction={direction} roles={roles} clients={clients} onClose={() => setTarget(null)} />
            )}

            {bulkOpen && selectedRows.length > 0 && (
                <BulkConvertDialog
                    accounts={selectedRows}
                    direction={direction}
                    roles={roles}
                    clients={clients}
                    onClose={() => setBulkOpen(false)}
                    onDone={() => {
                        setBulkOpen(false);
                        setSelected([]);
                    }}
                />
            )}
        </AppLayout>
    );
}

type Translate = (key: string, replacements?: Record<string, string | number>) => string;

function signInLabel(t: Translate, source: string): string {
    if (source === 'ldap') return t('Directory');
    if (source === 'social') return t('Connected provider');
    return t('Password');
}

/**
 * What the last batch did. The accounts that were left out come first and
 * each with its reason: they are the part somebody has to act on.
 */
function ReportPanel({ report }: { report: ConversionReport }) {
    const { t } = useTranslation();
    const left = report.skipped.length + report.missing;

    return (
        <Alert variant={left > 0 ? 'warning' : 'success'} className="mb-6">
            <AlertTitle>
                {plural(t, report.converted.length, '1 account converted.', ':count accounts converted.')}
                {left > 0 && <> {plural(t, left, '1 account was not converted.', ':count accounts were not converted.')}</>}
            </AlertTitle>
            <AlertDescription>
                {report.skipped.length > 0 && (
                    <ul className="mt-2 list-inside list-disc">
                        {report.skipped.map((row) => (
                            <li key={row.id}>
                                <span className="font-medium">{row.name}</span>: {row.reason}
                            </li>
                        ))}
                    </ul>
                )}
                {report.missing > 0 && (
                    <p className="mt-2">
                        {plural(
                            t,
                            report.missing,
                            '1 selected account could not be found. It may have been converted or deleted already.',
                            ':count selected accounts could not be found. They may have been converted or deleted already.',
                        )}
                    </p>
                )}
                {report.direction === 'to_staff' && report.converted.length > 0 && (
                    <p className="mt-2">{report.converted.map((row) => `${row.name} (${row.role ?? '—'})`).join(', ')}</p>
                )}
            </AlertDescription>
        </Alert>
    );
}

/**
 * Many accounts, one confirmation. Each is converted by the same rules as
 * from its own row; this dialog only gathers the choices.
 *
 * Roles are allocated here per account: the role at the top is the one
 * everybody gets, and any row can be given a different one.
 */
function BulkConvertDialog({
    accounts,
    direction,
    roles,
    clients,
    onClose,
    onDone,
}: {
    accounts: AccountRow[];
    direction: Direction;
    roles: RoleOption[];
    clients: { id: number; name: string }[];
    onClose: () => void;
    onDone: () => void;
}) {
    const { t } = useTranslation();
    const toClient = direction === 'to_client';

    // A batch never sets passwords, so an account that needs one is left
    // for its own row. Said here, before anything is sent, rather than
    // only in the report afterwards.
    const needPassword = toClient ? [] : accounts.filter((row) => row.requires_new_password);
    const eligible = toClient ? accounts : accounts.filter((row) => !row.requires_new_password);
    const eligibleIds = eligible.map((row) => row.id);

    const { data, setData, post, processing, errors, transform } = useForm<{
        direction: Direction;
        ids: number[];
        role_id: string;
        roles: Record<string, string>;
        assigned_clients: number[];
    }>({
        direction,
        ids: eligibleIds,
        role_id: roles[0] ? String(roles[0].id) : '',
        roles: {},
        assigned_clients: [],
    });

    const roleOf = (row: AccountRow) => data.roles[String(row.id)] ?? data.role_id;
    const anyScoped = eligible.some((row) => roles.find((role) => String(role.id) === roleOf(row))?.client_scoped);

    const setRole = (row: AccountRow, value: string) => {
        const next = { ...data.roles };

        // The same as the role for everybody is not an exception worth
        // sending, and keeping it would pin this row when that role changes.
        if (value === data.role_id) {
            delete next[String(row.id)];
        } else {
            next[String(row.id)] = value;
        }

        setData('roles', next);
    };

    const submit = () => {
        // The first branch is all a demotion needs; roles mean nothing there.
        transform((form) => (toClient ? { direction: form.direction, ids: form.ids } : form));
        post(route('users.convert.bulk'), { preserveScroll: true, onSuccess: onDone });
    };

    const total = (pick: (c: Consequences) => number) => eligible.reduce((sum, row) => sum + pick(row.consequences), 0);
    const tokens = total((c) => c.api_tokens);
    const assigned = total((c) => c.assigned_clients);
    const managedBy = total((c) => c.managed_by);
    const fromDirectory = eligible.filter((row) => row.auth_source !== 'local').length;

    const revoked = toClient
        ? [
              tokens > 0 && plural(t, tokens, '1 API token', ':count API tokens'),
              assigned > 0 && plural(t, assigned, '1 assigned client', ':count assigned clients'),
          ]
        : [managedBy > 0 && plural(t, managedBy, 'Managed by 1 staff member', 'Managed by :count staff members')];

    const formErrors = errors as Partial<Record<string, string>>;

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-2xl">
                <DialogTitle>
                    {toClient
                        ? plural(t, eligible.length, 'Convert 1 account to a client', 'Convert :count accounts to clients')
                        : plural(t, eligible.length, 'Convert 1 account to staff', 'Convert :count accounts to staff')}
                </DialogTitle>
                <DialogDescription>
                    {toClient
                        ? t('They lose access to every staff screen immediately.')
                        : t('They gain access to the staff screens their role allows.')}
                </DialogDescription>

                {!toClient && eligible.length > 0 && (
                    <div className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="bulk-role">{t('Role for everyone')}</Label>
                            <Select value={data.role_id} onValueChange={(value) => setData('role_id', value)}>
                                <SelectTrigger id="bulk-role" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {roles.map((role) => (
                                        <SelectItem key={role.id} value={String(role.id)}>
                                            {role.is_system ? t(role.name) : role.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <p className="text-muted-foreground text-sm">{t('Give any account a different role in the list below.')}</p>
                            <InputError message={errors.role_id} />
                        </div>

                        <div className="grid gap-2">
                            <Label>{t('Role for each account')}</Label>
                            <div className="max-h-64 divide-y overflow-y-auto rounded border">
                                {eligible.map((row) => (
                                    <div key={row.id} className="flex items-center justify-between gap-3 px-3 py-2">
                                        <div className="min-w-0 text-sm">
                                            <p className="truncate font-medium">{row.name}</p>
                                            <p className="text-muted-foreground truncate">
                                                {row.email} · {signInLabel(t, row.auth_source)}
                                            </p>
                                        </div>
                                        <Select value={roleOf(row)} onValueChange={(value) => setRole(row, value)}>
                                            <SelectTrigger className="w-48 shrink-0" aria-label={t('Role for :name', { name: row.name })}>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {roles.map((role) => (
                                                    <SelectItem key={role.id} value={String(role.id)}>
                                                        {role.is_system ? t(role.name) : role.name}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                ))}
                            </div>
                            <InputError message={Object.entries(formErrors).find(([key]) => key.startsWith('roles'))?.[1]} />
                        </div>

                        {anyScoped && (
                            <div className="grid gap-2">
                                <Label>{t('Assigned clients')}</Label>
                                <div className="max-h-40 space-y-1 overflow-y-auto rounded border p-2">
                                    {clients
                                        .filter((client) => !accounts.some((row) => row.id === client.id))
                                        .map((client) => (
                                            <label key={client.id} className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    checked={data.assigned_clients.includes(client.id)}
                                                    onCheckedChange={(checked) =>
                                                        setData(
                                                            'assigned_clients',
                                                            checked === true
                                                                ? [...data.assigned_clients, client.id]
                                                                : data.assigned_clients.filter((id) => id !== client.id),
                                                        )
                                                    }
                                                />
                                                {client.name}
                                            </label>
                                        ))}
                                </div>
                                <p className="text-muted-foreground text-sm">
                                    {t('Given to every account in this batch whose role is limited to assigned clients.')}
                                </p>
                                <InputError message={Object.entries(formErrors).find(([key]) => key.startsWith('assigned_clients'))?.[1]} />
                            </div>
                        )}

                        {fromDirectory > 0 && (
                            <p className="text-muted-foreground text-sm">
                                {plural(
                                    t,
                                    fromDirectory,
                                    '1 account signs in through your directory or a provider and will go on doing so. No password is set.',
                                    ':count accounts sign in through your directory or a provider and will go on doing so. No password is set.',
                                )}
                            </p>
                        )}
                    </div>
                )}

                {needPassword.length > 0 && (
                    <Alert variant="warning">
                        <AlertTitle>
                            {plural(t, needPassword.length, '1 account is left out of this batch', ':count accounts are left out of this batch')}
                        </AlertTitle>
                        <AlertDescription>
                            <p>{t('They need a password to sign in as staff. Convert each one from its own row to set it.')}</p>
                            <p className="mt-1">{needPassword.map((row) => row.name).join(', ')}</p>
                        </AlertDescription>
                    </Alert>
                )}

                {eligible.length > 0 && (
                    <div className="space-y-3 text-sm">
                        {toClient && (
                            <div>
                                <p className="font-medium">{t('Accounts')}</p>
                                <p className="text-muted-foreground">{eligible.map((row) => row.name).join(', ')}</p>
                            </div>
                        )}
                        <div>
                            <p className="font-medium">{t('Will be revoked and cannot be undone')}</p>
                            <ul className="text-muted-foreground list-inside list-disc">
                                {revoked.filter(Boolean).length === 0 ? (
                                    <li>{t('Nothing')}</li>
                                ) : (
                                    revoked.filter(Boolean).map((line) => <li key={String(line)}>{line}</li>)
                                )}
                            </ul>
                        </div>
                        <p className="text-muted-foreground">
                            {t(
                                'Files, group memberships and files shared with them are kept. An account that cannot be converted is skipped and listed afterwards.',
                            )}
                        </p>
                    </div>
                )}

                <InputError message={formErrors.ids ?? formErrors.user} />

                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button variant="destructive" onClick={submit} disabled={processing || eligible.length === 0}>
                        {plural(t, eligible.length, 'Convert 1 account', 'Convert :count accounts')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * The confirmation. Its three lists are the entire safety story of this
 * feature, so they name real numbers rather than warning vaguely — and
 * they say what survives as plainly as what does not, because "converting
 * back restores the account" is only trustworthy if you can see it.
 */
function ConvertDialog({
    account,
    direction,
    roles,
    clients,
    onClose,
}: {
    account: AccountRow;
    direction: Direction;
    roles: RoleOption[];
    clients: { id: number; name: string }[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const toClient = direction === 'to_client';
    const c = account.consequences;

    const { data, setData, post, processing, errors } = useForm<{
        direction: Direction;
        role_id: string;
        assigned_clients: number[];
        password: string;
    }>({
        direction,
        role_id: roles[0] ? String(roles[0].id) : '',
        assigned_clients: [],
        password: '',
    });

    const chosenRole = roles.find((role) => String(role.id) === data.role_id);

    // Offered only where the account can go on signing in the way it does
    // today. Keeping is the default there: the person already has a
    // password, in the directory or at the provider, and a second one set
    // here is the one they would not know to type.
    const canKeep = !toClient && account.keeps_sign_in_source;
    const [setsPassword, setSetsPassword] = useState(!canKeep);

    const submit = () => {
        post(route('users.convert.store', account.id), {
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    const revoked = toClient
        ? [
              c.api_tokens > 0 && plural(t, c.api_tokens, '1 API token', ':count API tokens'),
              c.assigned_clients > 0 && plural(t, c.assigned_clients, '1 assigned client', ':count assigned clients'),
          ]
        : [c.managed_by > 0 && plural(t, c.managed_by, 'Managed by 1 staff member', 'Managed by :count staff members')];

    const kept = [
        (c.content.files > 0 || c.content.folders > 0) &&
            t(':files files and :folders folders they uploaded', {
                files: c.content.files,
                folders: c.content.folders,
            }),
        c.group_memberships > 0 && plural(t, c.group_memberships, '1 group membership', ':count group memberships'),
        c.files_shared_with_them > 0 && plural(t, c.files_shared_with_them, '1 file shared with them', ':count files shared with them'),
    ];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[85vh] overflow-y-auto">
                <DialogTitle>
                    {toClient ? t('Convert :name to a client', { name: account.name }) : t('Convert :name to staff', { name: account.name })}
                </DialogTitle>
                <DialogDescription>
                    {toClient
                        ? t('They lose access to every staff screen immediately.')
                        : t('They gain access to the staff screens their role allows.')}
                </DialogDescription>

                {!toClient && (
                    <div className="space-y-4">
                        <div className="grid gap-2">
                            <Label htmlFor="convert-role">{t('Role')}</Label>
                            <Select value={data.role_id} onValueChange={(value) => setData('role_id', value)}>
                                <SelectTrigger id="convert-role" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {roles.map((role) => (
                                        <SelectItem key={role.id} value={String(role.id)}>
                                            {role.is_system ? t(role.name) : role.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.role_id} />
                        </div>

                        {chosenRole?.client_scoped && (
                            <div className="grid gap-2">
                                <Label>{t('Assigned clients')}</Label>
                                <div className="max-h-40 space-y-1 overflow-y-auto rounded border p-2">
                                    {clients
                                        .filter((client) => client.id !== account.id)
                                        .map((client) => (
                                            <label key={client.id} className="flex items-center gap-2 text-sm">
                                                <Checkbox
                                                    checked={data.assigned_clients.includes(client.id)}
                                                    onCheckedChange={(checked) =>
                                                        setData(
                                                            'assigned_clients',
                                                            checked === true
                                                                ? [...data.assigned_clients, client.id]
                                                                : data.assigned_clients.filter((id) => id !== client.id),
                                                        )
                                                    }
                                                />
                                                {client.name}
                                            </label>
                                        ))}
                                </div>
                            </div>
                        )}

                        {canKeep && (
                            <fieldset className="grid gap-2">
                                <legend className="mb-2 text-sm font-medium">{t('How they sign in')}</legend>
                                <label className="flex items-start gap-2 text-sm">
                                    <input
                                        type="radio"
                                        name="convert-sign-in"
                                        className="mt-1"
                                        checked={!setsPassword}
                                        onChange={() => {
                                            setSetsPassword(false);
                                            setData('password', '');
                                        }}
                                    />
                                    <span>
                                        <span className="font-medium">
                                            {account.auth_source === 'ldap'
                                                ? t('Keep signing in through your directory')
                                                : t('Keep signing in through their connected provider')}
                                        </span>
                                        <span className="text-muted-foreground block">
                                            {account.auth_source === 'ldap'
                                                ? t(
                                                      'They go on using the password they already have. Nothing is stored here, and switching them off in the directory stops their next sign-in.',
                                                  )
                                                : t('They go on using the provider they already use. No password is stored here.')}
                                        </span>
                                    </span>
                                </label>
                                <label className="flex items-start gap-2 text-sm">
                                    <input
                                        type="radio"
                                        name="convert-sign-in"
                                        className="mt-1"
                                        checked={setsPassword}
                                        onChange={() => setSetsPassword(true)}
                                    />
                                    <span>
                                        <span className="font-medium">{t('Set a password here instead')}</span>
                                        <span className="text-muted-foreground block">
                                            {account.auth_source === 'ldap'
                                                ? t(
                                                      'Their directory password stops working for this account. You will have to give them the new one.',
                                                  )
                                                : t(
                                                      'They sign in with this password. Their connected providers are disconnected and can be connected again.',
                                                  )}
                                        </span>
                                    </span>
                                </label>
                            </fieldset>
                        )}

                        {setsPassword && (
                            <div className="grid gap-2">
                                <Label htmlFor="convert-password">
                                    {account.requires_new_password || canKeep ? t('New password') : t('New password (optional)')}
                                </Label>
                                <Input
                                    id="convert-password"
                                    type="password"
                                    required={account.requires_new_password || canKeep}
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                />
                                {!canKeep && (
                                    <p className="text-muted-foreground text-sm">
                                        {!account.requires_new_password
                                            ? t('Leave blank to keep their current password.')
                                            : account.auth_source === 'ldap'
                                              ? t(
                                                    'This account signs in through your directory, and staff cannot do that on this installation. It needs a password here or they will not be able to sign in at all. To let promoted staff keep the directory, switch that on in the LDAP settings.',
                                                )
                                              : t(
                                                    'This account has never had a password of its own, and it has no connected provider that staff can sign in with. It needs a password here.',
                                                )}
                                    </p>
                                )}
                                <InputError message={errors.password} />
                            </div>
                        )}
                    </div>
                )}

                <div className="space-y-3 text-sm">
                    <div>
                        <p className="font-medium">{t('Will be revoked and cannot be undone')}</p>
                        <ul className="text-muted-foreground list-inside list-disc">
                            {revoked.filter(Boolean).length === 0 ? (
                                <li>{t('Nothing')}</li>
                            ) : (
                                revoked.filter(Boolean).map((line) => <li key={String(line)}>{line}</li>)
                            )}
                        </ul>
                    </div>

                    <div>
                        <p className="font-medium">{t('Will be kept')}</p>
                        <ul className="text-muted-foreground list-inside list-disc">
                            {kept.filter(Boolean).length === 0 ? (
                                <li>{t('Nothing to keep')}</li>
                            ) : (
                                kept.filter(Boolean).map((line) => <li key={String(line)}>{line}</li>)
                            )}
                        </ul>
                        <p className="text-muted-foreground mt-1">
                            {t('Converting back restores everything under "Will be kept". It does not restore what was revoked.')}
                        </p>
                    </div>
                </div>

                <InputError message={(errors as Partial<Record<string, string>>).user} />

                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button variant="destructive" onClick={submit} disabled={processing || (canKeep && setsPassword && data.password === '')}>
                        {toClient ? t('Convert to client') : t('Convert to staff')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
