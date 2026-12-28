import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Card, Input, Label, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { api, stopOf, type Offer, type PageData, type Wish } from './api';
import { Trouble } from './Page';
import { ago, day, listed, useWords } from './words';

interface Props {
    data: PageData;
    server: string;
    current: string | null;
    onWish: (wish: Wish) => void;
}

/** Software, then its version, then the build. Each has a good answer already, so that one press can be enough. */
export function Choose({ data, server, current, onWish }: Props) {
    const { t, locale } = useWords();
    const open = data.software.filter((one) => one.reachable);
    const closed = data.software.filter((one) => !one.reachable);
    const [picked, setPicked] = useState<string | null>(null);
    const [filter, setFilter] = useState('');
    // Until somebody picks, the software that runs now: most people come for a newer version of it.
    const chosen = open.find((one) => one.id === picked) ?? open.find((one) => one.id === current) ?? open[0];
    const shown = open.filter((one) => one.id === chosen?.id || `${one.name} ${t(about(one.id))}`.toLowerCase().includes(filter.trim().toLowerCase()));

    // Named and greyed out, with the reason said once for all of them.
    const barred = data.barred.length > 0 && (
        <div className='versions-barred'>
            <p id='versions-barred-why' className='versions:mb-2 versions:text-sm versions:text-muted-foreground'>
                {t('barred')}
            </p>
            <ul aria-describedby='versions-barred-why' className='versions:flex versions:flex-wrap versions:gap-2'>
                {data.barred.map((one) => (
                    <li key={one.id} aria-disabled='true' className='versions-choice versions:rounded-lg versions:border versions:border-dashed versions:border-border versions:px-3 versions:py-1.5 versions:text-sm versions:text-muted-foreground'>
                        {one.name}
                    </li>
                ))}
            </ul>
        </div>
    );

    if (data.software.length === 0) {
        return (
            <Card className='versions-choose' title={t('barred_all_title')}>
                <p className='versions-none versions:mb-4 versions:max-w-prose versions:text-sm'>{t('barred_all')}</p>
                {barred}
            </Card>
        );
    }

    return (
        <Card className='versions-choose' title={t('choose.title')}>
            {open.length > 0 && (
                <fieldset id='versions-software' className='versions-software'>
                    <legend className='versions:sr-only'>{t('choose.software')}</legend>
                    {open.length > 9 && (
                        <Input type='search' className='versions-filter versions:mb-3 versions:sm:max-w-sm' value={filter} maxLength={40} onChange={(event) => setFilter(event.target.value)} placeholder={t('choose.filter')} aria-label={t('choose.filter')} />
                    )}
                    <div className='versions:grid versions:gap-2 versions:sm:grid-cols-2 versions:xl:grid-cols-3'>
                        {shown.map((one) => (
                            <label
                                key={one.id}
                                className='versions-choice versions:relative versions:block versions:cursor-pointer versions:rounded-lg versions:border versions:border-border versions:px-4 versions:py-3 versions:has-checked:border-primary versions:has-focus-visible:outline-2 versions:has-focus-visible:outline-offset-2 versions:has-focus-visible:outline-ring'
                            >
                                <input type='radio' name='versions-software' className='versions:sr-only' checked={one.id === chosen?.id} onChange={() => setPicked(one.id)} />
                                <span className='versions:flex versions:items-baseline versions:justify-between versions:gap-3'>
                                    <span className='versions:font-medium'>{one.name}</span>
                                    {one.id === current && <span className='versions:shrink-0 versions:text-xs versions:text-muted-foreground'>{t('choose.runs_now')}</span>}
                                </span>
                                <span className='versions:mt-0.5 versions:block versions:text-sm versions:text-muted-foreground'>{t(about(one.id))}</span>
                            </label>
                        ))}
                    </div>
                </fieldset>
            )}
            {barred && <div className='versions:mt-2'>{barred}</div>}
            {closed.length > 0 && <p className='versions-closed versions:mt-3 versions:text-sm versions:text-muted-foreground'>{t('choose.closed', { names: listed(closed.map((one) => one.name), locale) })}</p>}
            {chosen && <Pick key={chosen.id} software={chosen} server={server} data={data} onWish={onWish} />}
        </Card>
    );
}

/** Software of the owner has an id with a number and no sentence of ours. */
const about = (id: string) => (/\d$/.test(id) ? 'software.own' : `software.${id}`);

function Pick({ software, server, data, onWish }: { software: Offer; server: string; data: PageData; onWish: (wish: Wish) => void }) {
    const { t, locale, problem } = useWords();
    const [snapshots, setSnapshots] = useState(false);
    const [rough, setRough] = useState(false);
    const [version, setVersion] = useState<string | null>(null);
    const [build, setBuild] = useState<string | null>(null);

    const versions = useQuery({ queryKey: ['versions', server, 'list', software.id], queryFn: () => api.versions(server, software.id), staleTime: 300_000, retry: false });
    const theVersion = version ?? versions.data?.suggest ?? null;
    const builds = useQuery({
        queryKey: ['versions', server, 'list', software.id, theVersion],
        queryFn: () => api.builds(server, software.id, theVersion!),
        enabled: theVersion !== null,
        staleTime: 300_000,
        retry: false,
    });
    const list = builds.data?.builds;
    // The newest build that is ready, not simply the newest one.
    const theBuild = list?.find((one) => one.id === build) ?? list?.find((one) => one.channel === 'stable') ?? list?.[0];
    // Unfinished builds only when asked for, and where there is nothing else.
    const mixed = !!list?.some((one) => one.channel === 'stable') && list.some((one) => one.channel !== 'stable');
    const listedBuilds = (list ?? []).filter((one) => !mixed || rough || one.channel === 'stable' || one.id === theBuild?.id);
    const single = list?.length === 1 && theBuild?.id === theVersion;
    const more = useQuery({
        queryKey: ['versions', server, 'list', software.id, theVersion, theBuild?.id],
        queryFn: () => api.build(server, software.id, theVersion!, theBuild!.id),
        enabled: theBuild?.changes === null,
        staleTime: Infinity,
        retry: false,
    });
    const changes = theBuild?.changes ?? more.data?.changes;

    if (versions.error) {
        return (
            <div className='versions:mt-6'>
                <Trouble text={problem(versions.error)} again={() => void versions.refetch()} />
            </div>
        );
    }
    if (!versions.data) return <Spinner centered />;
    if (versions.data.versions.length === 0) return <p className='versions:mt-6'>{t('choose.no_versions')}</p>;

    const shown = versions.data.versions.filter((one) => snapshots || one.stable || one.id === theVersion);
    // An older one of Bedrock, which Mojang does not list any more but still gives out.
    if (theVersion && !shown.some((one) => one.id === theVersion)) shown.push({ id: theVersion, stable: true });
    const missing = software.id === 'bedrock' && stopOf(builds.error) === 'gone';
    const old = versions.data.old_since ?? builds.data?.old_since;

    return (
        <div className='versions-pick versions:mt-6 versions:border-t versions:border-border versions:pt-5'>
            {old && (
                <p role='status' className='versions-old versions:mb-4 versions:text-sm versions:text-muted-foreground'>
                    {t('choose.old', { name: software.name, when: ago(old, locale) })}
                </p>
            )}
            <div className='versions:grid versions:items-start versions:gap-4 versions:sm:grid-cols-2'>
                <div className='versions:min-w-0'>
                    <Label htmlFor='versions-version'>{t('choose.version')}</Label>
                    <Select
                        id='versions-version'
                        value={theVersion}
                        options={shown.map((one) => ({ value: one.id, label: one.id }))}
                        emptyMessage={t('choose.not_found')}
                        onChange={(value) => {
                            setVersion(String(value));
                            setBuild(null);
                        }}
                    />
                </div>
                {!single && !missing && (
                    <div className='versions:min-w-0'>
                        <Label htmlFor='versions-build'>{t(software.id === 'fabric' ? 'choose.loader' : 'choose.build')}</Label>
                        <Select
                            id='versions-build'
                            value={theBuild?.id ?? null}
                            disabled={!list?.length}
                            placeholder={builds.isPending ? t('choose.loading') : undefined}
                            emptyMessage={t('choose.not_found')}
                            options={listedBuilds.map((one) => ({
                                value: one.id,
                                label: listed([one.id, one.at ? day(one.at, locale) : '', one.channel !== 'stable' ? t(`channel.${one.channel}`) : ''].filter(Boolean), locale),
                            }))}
                            onChange={(value) => setBuild(String(value))}
                        />
                    </div>
                )}
            </div>
            {software.id === 'bedrock' && (
                <Other
                    missing={missing}
                    onPick={(value) => {
                        setVersion(value);
                        setBuild(null);
                    }}
                />
            )}
            {mixed && data.experimental && (
                <div className='versions:mt-4'>
                    <Switch checked={rough} onChange={setRough} label={t('choose.rough')} controlPosition='start' />
                </div>
            )}
            {data.snapshots && versions.data.versions.some((one) => !one.stable) && (
                <div className='versions:mt-4'>
                    <Switch checked={snapshots} onChange={setSnapshots} label={t('choose.snapshots')} controlPosition='start' />
                </div>
            )}
            {!data.experimental && <p className='versions-finished versions:mt-4 versions:text-sm versions:text-muted-foreground'>{t('unfinished_off')}</p>}
            {list?.length === 0 && <p className='versions-nobuild versions:mt-4 versions:text-sm versions:text-muted-foreground'>{t('choose.no_builds')}</p>}
            {builds.error && !missing ? (
                <div className='versions:mt-4'>
                    <Trouble text={problem(builds.error)} again={() => void builds.refetch()} />
                </div>
            ) : (
                theBuild &&
                changes &&
                changes.length > 0 && (
                    <div className='versions-changes versions:mt-5'>
                        <h3 className='versions:text-sm versions:font-medium'>{t('choose.changes', { build: theBuild.id })}</h3>
                        <ul className='versions:mt-1.5 versions:list-disc versions:space-y-1 versions:overflow-y-auto versions:ps-5 versions:text-start versions:text-sm versions:text-muted-foreground'>
                            {changes.map((line, index) => (
                                <li key={index} className='versions:break-words'>
                                    <bdi dir='ltr' lang='en'>
                                        {line}
                                    </bdi>
                                </li>
                            ))}
                        </ul>
                    </div>
                )
            )}
            <div className='versions:mt-6 versions:flex versions:sm:justify-end'>
                <Button className='versions-look versions:min-h-10 versions:max-sm:w-full' disabled={!theBuild || !theVersion} onClick={() => onWish({ software: software.id, version: theVersion!, build: theBuild!.id })}>
                    {t('choose.look', { name: `${software.name} ${theVersion ?? ''}`.trim() })}
                </Button>
            </div>
        </div>
    );
}

/** Mojang lists the newest release and the newest preview only. Every other one is found by its number. */
function Other({ missing, onPick }: { missing: boolean; onPick: (version: string) => void }) {
    const { t } = useWords();
    const [text, setText] = useState('');
    const number = text.trim();
    const whole = /^\d{1,3}(\.\d{1,4}){3}$/.test(number);
    return (
        <form
            className='versions-other versions:mt-4'
            onSubmit={(event) => {
                event.preventDefault();
                if (whole) onPick(number);
            }}
        >
            <Label htmlFor='versions-other'>{t('choose.other')}</Label>
            <div className='versions:flex versions:gap-2 versions:sm:max-w-sm'>
                <Input
                    id='versions-other'
                    dir='ltr'
                    inputMode='decimal'
                    autoComplete='off'
                    maxLength={20}
                    value={text}
                    aria-invalid={missing}
                    aria-describedby='versions-other-help'
                    className='versions:min-w-0 versions:flex-1 versions:rtl:text-right'
                    onChange={(event) => setText(event.target.value)}
                />
                <Button type='submit' isSecondary className='versions:min-h-10 versions:shrink-0' disabled={!whole}>
                    {t('choose.other_use')}
                </Button>
            </div>
            <p id='versions-other-help' role={missing ? 'alert' : undefined} className={missing ? 'versions-problem versions:mt-1.5 versions:text-sm' : 'versions:mt-1.5 versions:text-sm versions:text-muted-foreground'}>
                {t(missing ? 'choose.other_none' : 'choose.other_help')}
            </p>
        </form>
    );
}
