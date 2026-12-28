import { useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Checkbox, Dialog, Input, Label, PageContentBlock, PageHeading, Select, Spinner, Switch, http } from '@pterodactyl/sdk';
import { Trouble } from './Page';
import { useWords } from './words';
import { mark } from './mark';

interface Version {
    id: string;
    url: string;
    sum: string;
    java: number;
    early: boolean;
}

interface OwnSoftware {
    id?: number;
    name: string;
    kind: 'game' | 'proxy';
    loads: ('plugins' | 'mods')[];
    eula: boolean;
    offered: boolean;
    versions: Version[];
}

const base = '/api/admin/extensions/versions/own';
const empty: Version = { id: '', url: '', sum: '', java: 21, early: false };
const key = ['versions', 'own'];

/** For the owner of the panel: server software that is not in our list, with an address and a sum for every version. */
export default function Own() {
    const { t, silent, dir, problem } = useWords();
    const [open, setOpen] = useState<OwnSoftware | null>(null);
    const all = useQuery({ queryKey: key, queryFn: async () => (await http.get<{ own: OwnSoftware[]; most: number }>(base)).data });
    if (silent) return <PageContentBlock title=''><Spinner size='large' centered /></PageContentBlock>;

    return (
        <PageContentBlock title={t('title')}>
            <div dir={dir} className='versions-root versions-own'>
                <PageHeading title={t('own.title')} description={t('own.about')} />
                {all.error ? (
                    <Trouble text={problem(all.error)} again={() => void all.refetch()} />
                ) : !all.data ? (
                    <Spinner size='large' centered />
                ) : (
                    <Card>
                        {all.data.own.length === 0 ? (
                            <p className='versions:max-w-prose'>{t('own.none')}</p>
                        ) : (
                            <ul className='versions:flex versions:flex-col versions:gap-2'>
                                {all.data.own.map((one) => (
                                    <li key={one.id} className='versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-3 versions:rounded-lg versions:border versions:border-border versions:px-4 versions:py-3'>
                                        <div className='versions:min-w-0'>
                                            <p className='versions:font-medium versions:break-words'>{one.name}</p>
                                            <p className='versions:mt-0.5 versions:text-sm versions:text-muted-foreground'>
                                                {t('own.count', { count: one.versions.length, newest: one.versions[0]?.id })} {!one.offered && t('own.not_offered')}
                                            </p>
                                        </div>
                                        <Button isSecondary size='small' onClick={() => setOpen(one)}>
                                            {t('own.change')}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Button className='versions:mt-5 versions:min-h-10' onClick={() => setOpen({ name: '', kind: 'game', loads: ['plugins'], eula: true, offered: true, versions: [{ ...empty }] })}>
                            {t('own.add')}
                        </Button>
                    </Card>
                )}
            </div>
            {open && <Edit own={open} most={all.data?.most ?? 40} onClose={() => setOpen(null)} />}
        </PageContentBlock>
    );
}

function Edit({ own, most, onClose }: { own: OwnSoftware; most: number; onClose: () => void }) {
    const { t, dir, problem } = useWords();
    const client = useQueryClient();
    const [now, setNow] = useState(own);
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState(false);
    const [wrong, setWrong] = useState<Record<string, string>>({});
    const [failed, setFailed] = useState<string | null>(null);
    const set = (at: number, change: Partial<Version>) => setNow({ ...now, versions: now.versions.map((one, index) => (index === at ? { ...one, ...change } : one)) });
    const run = async (work: () => Promise<unknown>) => {
        setBusy(true);
        setWrong({});
        setFailed(null);
        try {
            await work();
            await client.invalidateQueries({ queryKey: key });
            onClose();
        } catch (error) {
            const said = (error as { response?: { data?: { errors?: { detail?: string; meta?: { source_field?: string } }[] } } }).response?.data?.errors ?? [];
            const fields = Object.fromEntries(said.filter((one) => one.meta?.source_field).map((one) => [one.meta!.source_field!, one.detail ?? '']));
            setWrong(fields);
            if (Object.keys(fields).length === 0) setFailed(problem(error));
            setBusy(false);
        }
    };

    return (
        <Dialog open onClose={onClose} preventExternalClose title={t(now.id ? 'own.change_title' : 'own.add')}>
            <form
                ref={mark}
                dir={dir}
                className='versions-own-form versions:flex versions:flex-col versions:gap-5'
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!busy) void run(() => (now.id ? http.put(`${base}/${now.id}`, now, { timeout: 90_000 }) : http.post(base, now, { timeout: 90_000 })));
                }}
            >
                <Field id='own-name' label={t('own.name')} wrong={wrong.name}>
                    <Input id='own-name' autoFocus required maxLength={40} value={now.name} onChange={(event) => setNow({ ...now, name: event.target.value })} />
                </Field>
                <Field id='own-kind' label={t('own.kind')}>
                    <Select id='own-kind' value={now.kind} options={(['game', 'proxy'] as const).map((value) => ({ value, label: t(`own.kinds.${value}`) }))} onChange={(value) => setNow({ ...now, kind: value as 'game' | 'proxy', eula: value === 'game' })} />
                </Field>
                <fieldset className='versions:flex versions:flex-wrap versions:gap-x-6 versions:gap-y-2'>
                    <legend className='versions:mb-2 versions:text-sm versions:font-medium'>{t('own.loads')}</legend>
                    {(['plugins', 'mods'] as const).map((one) => (
                        <label key={one} className='versions:flex versions:min-h-8 versions:cursor-pointer versions:items-center versions:gap-2'>
                            <Checkbox checked={now.loads.includes(one)} onChange={(on) => setNow({ ...now, loads: on ? [...now.loads, one] : now.loads.filter((x) => x !== one) })} />
                            <span>{t(`own.load.${one}`)}</span>
                        </label>
                    ))}
                </fieldset>
                {now.kind === 'game' && <Switch checked={now.eula} onChange={(eula) => setNow({ ...now, eula })} label={t('own.eula')} controlPosition='end' />}
                <Switch checked={now.offered} onChange={(offered) => setNow({ ...now, offered })} label={t('own.offered')} controlPosition='end' />
                <div>
                    <p className='versions:text-sm versions:font-medium'>{t('own.versions')}</p>
                    <p className='versions:mt-1 versions:text-sm versions:text-muted-foreground'>{t('own.versions_about')}</p>
                    <ul className='versions:mt-3 versions:flex versions:flex-col versions:gap-3'>
                        {now.versions.map((one, at) => (
                            <li key={at} className='versions:grid versions:gap-3 versions:rounded-lg versions:border versions:border-border versions:p-4 versions:sm:grid-cols-[1fr_6rem]'>
                                <Field id={`own-id-${at}`} label={t('choose.version')} wrong={wrong[`versions.${at}.id`]}>
                                    <Input id={`own-id-${at}`} dir='ltr' required maxLength={60} value={one.id} onChange={(event) => set(at, { id: event.target.value.trim() })} />
                                </Field>
                                <Field id={`own-java-${at}`} label='Java' wrong={wrong[`versions.${at}.java`]}>
                                    <Input id={`own-java-${at}`} dir='ltr' type='number' required min={8} max={99} value={one.java || ''} onChange={(event) => set(at, { java: Number(event.target.value) })} />
                                </Field>
                                <div className='versions:sm:col-span-2'>
                                    <Field id={`own-url-${at}`} label={t('own.url')} wrong={wrong[`versions.${at}.url`]}>
                                        <Input id={`own-url-${at}`} dir='ltr' type='url' required maxLength={1000} placeholder='https://' value={one.url} onChange={(event) => set(at, { url: event.target.value.trim() })} />
                                    </Field>
                                </div>
                                <div className='versions:sm:col-span-2'>
                                    <Field id={`own-sum-${at}`} label='SHA-256' wrong={wrong[`versions.${at}.sum`]}>
                                        <Input id={`own-sum-${at}`} dir='ltr' required maxLength={64} spellCheck={false} value={one.sum} onChange={(event) => set(at, { sum: event.target.value.trim() })} />
                                    </Field>
                                </div>
                                <div className='versions:flex versions:flex-wrap versions:items-center versions:justify-between versions:gap-3 versions:sm:col-span-2'>
                                    <label className='versions:flex versions:min-h-8 versions:cursor-pointer versions:items-center versions:gap-2'>
                                        <Checkbox checked={one.early} onChange={(early) => set(at, { early })} />
                                        <span>{t('own.early')}</span>
                                    </label>
                                    {now.versions.length > 1 && (
                                        <button type='button' className='versions-link versions:text-sm' onClick={() => setNow({ ...now, versions: now.versions.filter((_, index) => index !== at) })}>
                                            {t('own.version_gone')}
                                        </button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                    {now.versions.length < most && (
                        <Button type='button' isSecondary size='small' className='versions:mt-3' onClick={() => setNow({ ...now, versions: [{ ...empty, java: now.versions[0]?.java ?? 21 }, ...now.versions] })}>
                            {t('own.version_more')}
                        </Button>
                    )}
                </div>
                {removing && <p role='alert'>{t('own.delete_ask')}</p>}
                {failed && (
                    <p role='alert' className='versions-problem'>
                        {failed}
                    </p>
                )}
                <Dialog.Footer>
                    {now.id && (
                        <Button.Danger type='button' disabled={busy} onClick={() => (removing ? void run(() => http.delete(`${base}/${now.id}`)) : setRemoving(true))}>
                            {t(removing ? 'own.delete_sure' : 'own.delete')}
                        </Button.Danger>
                    )}
                    <Button.Text type='button' onClick={onClose}>
                        {t('own.cancel')}
                    </Button.Text>
                    <Button type='submit' isLoading={busy}>
                        {t('own.save')}
                    </Button>
                </Dialog.Footer>
            </form>
        </Dialog>
    );
}

function Field({ id, label, wrong, children }: { id: string; label: string; wrong?: string; children: ReactNode }) {
    return (
        <div className='versions:min-w-0'>
            <Label htmlFor={id}>{label}</Label>
            {children}
            {wrong && (
                <p role='alert' className='versions-problem versions:mt-1 versions:text-sm'>
                    {wrong}
                </p>
            )}
        </div>
    );
}
