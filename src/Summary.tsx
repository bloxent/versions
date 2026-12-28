import { useRef, useState, type ReactNode } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Checkbox, Dialog, Spinner, Switch, bytesToString } from '@pterodactyl/sdk';
import { api, stopOf, type FitAnswer, type Plan, type Wish } from './api';
import { Fits, More } from './Fits';
import { mark } from './mark';
import { Trouble } from './Page';
import { about, first, listed, named, useWords } from './words';

interface Props {
    wish: Wish | 'back';
    server: string;
    backup: boolean;
    onClose: () => void;
    onStarted: () => void;
}

/** Everything that will happen, before anything happens. */
export function Summary({ wish, server, backup, onClose, onStarted }: Props) {
    const { t, locale, dir, problem } = useWords();
    const [egg, setEgg] = useState(true);
    const [saved, setSaved] = useState(backup);
    const [older, setOlder] = useState(false);
    const [fresh, setFresh] = useState(false);
    const [agree, setAgree] = useState(false);
    const [bring, setBring] = useState(true);
    const [quiet, setQuiet] = useState(false);
    const [guard, setGuard] = useState(true);
    const [clean, setClean] = useState<string[]>([]);
    const [image, setImage] = useState<string | null>(null);
    // On a phone the question may lie further down: a press on the button brings it up instead of staying dead.
    const licence = useRef<HTMLDivElement>(null);
    const ask = () => {
        licence.current?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        licence.current?.querySelector<HTMLElement>('[role=checkbox], input')?.focus({ preventScroll: true });
    };
    const client = useQueryClient();
    const back = wish === 'back';
    const full = back ? wish : { ...wish, egg };
    const plan = useQuery({
        queryKey: ['versions', server, 'plan', full],
        queryFn: () => (full === 'back' ? api.planBack(server) : api.plan(server, full)),
        placeholderData: keepPreviousData,
        gcTime: 0,
        staleTime: 0,
        // The jar is still being read by the queue.
        retry: (count, error) => stopOf(error) === 'reading' && count < 200,
        retryDelay: 1500,
        refetchOnWindowFocus: false,
    });
    const start = useMutation({
        mutationFn: () => {
            const yes = { backup: saved && !!plan.data?.backup.possible, older, fresh: fresh && !!plan.data?.world_name, agree: agree && !!plan.data?.agree };
            if (full === 'back') return api.back(server, yes);
            // The list of plugins and mods may have said that there is nothing to bring, or nobody who knows.
            const fits = client.getQueryData<FitAnswer>(['versions', server, 'fits', full.software, full.version]);
            const can = (state: string) => !clean.includes('addons') && !!fits?.may && fits.files.some((one) => one.state === state && !one.off);
            return api.start(server, full, { ...yes, bring: bring && can('update'), quiet: quiet && can('none'), guard: guard && !!plan.data?.running, clean, image });
        },
        onSuccess: onStarted,
    });
    const data = plan.data;
    // An image somebody has chosen by hand and a new world are answers to what stood in the way.
    const stops = (data?.stops ?? []).filter((stop) => !(stop === 'java' && image !== null) && !(stop === 'space' && fresh));
    const blocked = !!data && (stops.length > 0 || data.rights.length > 0);
    const title = data ? about(t, back ? 'back.title' : 'plan.title', data.to) : t('plan.looking');

    return (
        <Dialog open onClose={start.isPending ? () => undefined : onClose} title={title}>
            <div ref={mark} dir={dir} className='versions-dialog'>
                {plan.error ? (
                    <Trouble text={problem(plan.error)} again={() => void plan.refetch()} />
                ) : !data ? (
                    <Spinner size='large' centered />
                ) : (
                    <div className='versions-plan versions:flex versions:flex-col versions:gap-4'>
                        {blocked && (
                            <div role='alert' className='versions-stops versions:rounded-lg versions:border versions:border-destructive versions:px-4 versions:py-3'>
                                <p className='versions:font-medium'>{t('plan.stopped')}</p>
                                <ul className='versions:mt-1 versions:space-y-1 versions:text-sm'>
                                    {stops.map((stop) => (
                                        <li key={stop}>{t(`stops.${stop}`, { java: data.java?.needs ?? '', size: data.size ? bytesToString(data.size) : '', need: bytesToString(data.space?.need ?? 0), free: bytesToString(data.space?.free ?? 0) })}</li>
                                    ))}
                                    {data.rights.length > 0 && <li>{t('plan.rights', { rights: listed(data.rights.map((right) => t(`rights.${right.replace('.', '_').replace('-', '_')}`)), locale) })}</li>}
                                </ul>
                            </div>
                        )}
                        <dl className='versions-facts versions:divide-y versions:divide-border'>
                            <Fact name={t('now.title')}>{data.now.state === 'known' ? named(t, data.now, true) : t(`now.${data.now.state}`)}</Fact>
                            <Fact name={t('plan.then')}>
                                {first(named(t, data.to, true))}
                                {data.channel && data.channel !== 'stable' && <Small>{t(`plan.${data.channel}`)}</Small>}
                                {data.script && <Small>{t('plan.script', { name: data.script })}</Small>}
                                {data.reinstall && <Small>{t('plan.reinstall')}</Small>}
                                {data.to.software === 'fabric' && !back && <Small>{t('plan.fabric')}</Small>}
                            </Fact>
                            {data.java && data.java.state !== 'missing' && (
                                <Fact name='Java'>{t(`java.${data.java.state}`, { needs: data.java.needs, has: data.java.has ?? '', label: data.java.label ?? '' })}</Fact>
                            )}
                            {data.egg && (
                                <Fact name={t('plan.egg')}>
                                    {data.egg.needed ? (
                                        t('plan.egg_needed', { name: data.egg.name })
                                    ) : (
                                        <Switch checked={egg}
                                            onChange={(on) => {
                                                setEgg(on);
                                                setImage(null);
                                            }} disabled={plan.isFetching} label={t('plan.egg_offer', { name: data.egg.name })} description={t('plan.egg_about')} controlPosition='end' />
                                    )}
                                </Fact>
                            )}
                            {(data.worlds !== 'fine' || (back && data.world !== 'restore')) && <Fact name={t('plan.worlds')}>{t(back && data.worlds === 'fine' ? 'worlds.back' : `worlds.${data.worlds}`)}</Fact>}
                            {data.worlds === 'older' && <Fact name={t('plan.configs')}>{t('worlds.configs')}</Fact>}
                            {data.world && (
                                <Fact name={t('plan.world')}>
                                    {t(`world.${data.world}`, { name: data.to.name ?? '' })}
                                    {data.space && !data.space.short && (
                                        <Small>{data.space.size === null ? t('world.space_unknown') : t('world.space', { size: bytesToString(data.space.size), need: bytesToString(data.space.need ?? 0) })}</Small>
                                    )}
                                    {data.world === 'apart' && !back && (
                                        <Switch checked={fresh} onChange={setFresh} label={t('world.fresh')} description={t('world.fresh_about')} controlPosition='end' />
                                    )}
                                </Fact>
                            )}
                            {data.unseen && <Fact name={t('plan.world')}>{t('world.unseen')}</Fact>}
                            {data.other && <Fact name={t('plan.other')}>{t(data.to.software === 'powernukkitx' ? 'plan.other_bedrock' : 'plan.other_java')}</Fact>}
                            {data.unsigned && !back && <Fact name={t('plan.unsigned')}>{t('plan.unsigned_text', { name: data.to.name ?? '' })}</Fact>}
                            {data.to.software === 'spigot' && !back && <Fact name='Spigot'>{t('plan.spigot')}</Fact>}
                            {data.to.software === 'bedrock' && data.now.state !== 'none' && <Fact name={t('plan.stays')}>{t('plan.stays_bedrock')}</Fact>}
                            {!back && data.addons.length > 0 && (
                                <Fact name={t('plan.addons')}>
                                    {clean.includes('addons') ? t('fits.aside') : <Fits server={server} wish={wish} plan={data} bring={bring} quiet={quiet} onBring={setBring} onQuiet={setQuiet} />}
                                </Fact>
                            )}
                            {back && (data.along || data.addons.length > 0) && (
                                <Fact name={t('plan.addons')}>
                                    {data.along ? t(`fits.go_${data.along}`) : data.addons.map((one) => <p key={one.folder}>{t(`addons.${one.keep}`, { count: one.count, folder: one.folder, name: data.to.name ?? '' })}</p>)}
                                </Fact>
                            )}
                            {back && !!data.away && <Fact name={t('plan.away')}>{t('plan.away_back')}</Fact>}
                            <Fact name={t('plan.server')}>{t(data.running ? 'plan.restarts' : 'plan.stays_off')}</Fact>
                        </dl>
                        <Backup plan={data} saved={saved} onChange={setSaved} />
                        {!back && data.running && (
                            <Switch className='versions-guard' checked={guard} onChange={setGuard} label={t('guard.title')} description={t('guard.about')} controlPosition='end' />
                        )}
                        {!back && !plan.isFetching && ((data.images?.length ?? 0) > 1 || data.clean) && (
                            <More plan={data} image={image} clean={clean} fresh={fresh} onImage={setImage} onClean={setClean} onFresh={setFresh} />
                        )}
                        {data.worlds === 'older' && !blocked && (
                            <label className='versions-older versions:flex versions:min-h-10 versions:cursor-pointer versions:items-start versions:gap-3'>
                                <Checkbox className='versions:mt-0.5' checked={older} onChange={setOlder} />
                                <span>{t('worlds.sure')}</span>
                            </label>
                        )}
                        {data.agree && !blocked && (
                            <div ref={licence} className='versions-agree versions:border-t versions:border-border versions:pt-4'>
                                <label className='versions:flex versions:min-h-10 versions:cursor-pointer versions:items-start versions:gap-3'>
                                    <Checkbox className='versions:mt-0.5' checked={agree} onChange={setAgree} />
                                    <span>
                                        {t('plan.agree')}
                                        <span className='versions:mt-0.5 versions:block versions:text-sm versions:text-muted-foreground'>{t('plan.agree_why')}</span>
                                    </span>
                                </label>
                                <p className='versions:mt-1.5 versions:flex versions:flex-wrap versions:gap-x-4 versions:gap-y-1 versions:ps-7 versions:text-sm'>
                                    <a className='versions-link' href='https://www.minecraft.net/eula' target='_blank' rel='noreferrer'>
                                        {t('plan.licence')}
                                    </a>
                                    <a className='versions-link' href='https://go.microsoft.com/fwlink/?LinkId=521839' target='_blank' rel='noreferrer'>
                                        {t('plan.privacy')}
                                    </a>
                                </p>
                            </div>
                        )}
                        {start.error && (
                            <p role='alert' className='versions-problem versions:text-sm'>
                                {problem(start.error)}
                            </p>
                        )}
                    </div>
                )}
            </div>
            <Dialog.Footer>
                <Button className='versions:min-h-10' isSecondary color='grey' disabled={start.isPending} onClick={onClose}>
                    {t('plan.cancel')}
                </Button>
                {data && !blocked && (
                    <Button className='versions-start versions:min-h-10' isLoading={start.isPending} disabled={plan.isFetching || (data.worlds === 'older' && !older)} onClick={() => (data.agree && !agree ? ask() : start.mutate())}>
                        {t(back ? 'back.start' : 'plan.start')}
                    </Button>
                )}
            </Dialog.Footer>
        </Dialog>
    );
}

function Backup({ plan, saved, onChange }: { plan: Plan; saved: boolean; onChange: (saved: boolean) => void }) {
    const { t } = useWords();
    // A switch nobody can press says too little: here is a sentence, and the reason for it.
    if (plan.backup.why) {
        return (
            <div className='versions-no-backup'>
                <p className='versions:font-medium'>{t('backup.none')}</p>
                <p className='versions:mt-0.5 versions:text-sm'>{t(`backup.${plan.backup.why}`)}</p>
            </div>
        );
    }
    return (
        <Switch
            className='versions-backup'
            checked={saved}
            onChange={onChange}
            label={t('backup.first')}
            description={t('backup.about')}
            controlPosition='end'
        />
    );
}

function Fact({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className='versions-fact versions:grid versions:gap-x-4 versions:gap-y-0.5 versions:py-2.5 versions:sm:grid-cols-[8rem_1fr]'>
            <dt className='versions:text-sm versions:text-muted-foreground'>{name}</dt>
            <dd className='versions:min-w-0 versions:text-sm versions:break-words'>{children}</dd>
        </div>
    );
}

const Small = ({ children }: { children: ReactNode }) => <p className='versions:mt-0.5 versions:text-muted-foreground'>{children}</p>;
