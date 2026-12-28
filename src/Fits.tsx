import { useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Spinner, Switch, cn } from '@pterodactyl/sdk';
import { api, type FitFile, type Plan, type Wish } from './api';
import { useWords } from './words';

/** So many are seen at once: a pack brings hundreds. */
const FEW = 8;

const TONES: Record<FitFile['state'], string> = { fits: 'done', update: 'now', none: 'failed', lost: 'failed', unknown: 'later' };

interface Props {
    server: string;
    wish: Wish;
    plan: Plan;
    bring: boolean;
    quiet: boolean;
    onBring: (value: boolean) => void;
    onQuiet: (value: boolean) => void;
}

/** Every plugin and mod by name, and whether it fits the new version. The extension Market knows; without it there is only their number. */
export function Fits({ server, wish, plan, bring, quiet, onBring, onQuiet }: Props) {
    const { t, problem } = useWords();
    const [all, setAll] = useState(false);
    const fits = useQuery({
        queryKey: ['versions', server, 'fits', wish.software, wish.version],
        queryFn: () => api.fits(server, wish),
        staleTime: 60_000,
        retry: false,
        refetchOnWindowFocus: false,
    });
    const plain = plan.addons.map((one) => <p key={one.folder}>{t(`addons.${one.keep}`, { count: one.count, folder: one.folder, name: plan.to.name ?? '' })}</p>);

    if (fits.isPending) {
        return (
            <p role='status' className='versions:flex versions:items-center versions:gap-2'>
                <Spinner size='small' />
                {t('fits.looking')}
            </p>
        );
    }
    if (fits.error || fits.data.there !== 'yes') {
        const why = fits.error ? problem(fits.error) : t(`fits.${fits.data!.there}`);
        return (
            <>
                {plain}
                <Quiet>{why}</Quiet>
            </>
        );
    }
    const files = fits.data.files;
    if (files.length === 0) return <>{plain.length > 0 ? plain : t('fits.nothing')}</>;
    const count = (state: FitFile['state']) => files.filter((one) => one.state === state && !one.off).length;
    const [updates, none, unknown] = [count('update'), count('none'), count('unknown')];
    const shown = all ? files : files.slice(0, FEW);

    return (
        <div className='versions-fits'>
            <p>
                {(['fits', 'update', 'none', 'lost', 'unknown'] as const)
                    .filter((state) => count(state) > 0)
                    .map((state) => t(`fits.count.${state}`, { count: count(state), name: plan.to.name ?? '' }))
                    .join(' ')}
            </p>
            <ul className='versions-fits-list versions:mt-2 versions:divide-y versions:divide-border'>
                {shown.map((one) => (
                    <li key={one.path} className='versions:flex versions:flex-wrap versions:items-baseline versions:gap-x-3 versions:gap-y-0.5 versions:py-1.5'>
                        <span aria-hidden className={cn('versions-dot versions:size-2 versions:shrink-0 versions:rounded-full', `versions-dot-${TONES[one.state]}`)} />
                        <span className='versions:min-w-0 versions:flex-1 versions:basis-40 versions:break-words'>
                            <bdi className='versions:font-medium'>{one.name}</bdi> {one.number && <bdi className='versions:text-muted-foreground'>{one.number}</bdi>}
                        </span>
                        <span className='versions-fits-state versions:text-muted-foreground'>
                            {one.off ? t('fits.off') : one.state === 'update' && one.newest ? t('fits.update', { number: one.newest.number }) : t(`fits.state.${one.state}`)}
                        </span>
                    </li>
                ))}
            </ul>
            {files.length > FEW && (
                <button type='button' className='versions-link' onClick={() => setAll(!all)}>
                    {all ? t('history.less') : t('fits.all', { count: files.length })}
                </button>
            )}
            {unknown > 0 && <Quiet>{t('fits.unknown_why')}</Quiet>}
            {updates > 0 && fits.data.may && (
                <Switch className='versions-bring versions:mt-3' checked={bring} onChange={onBring} label={t('fits.bring', { count: updates })} description={t('fits.bring_about')} controlPosition='end' />
            )}
            {none > 0 && fits.data.may && (
                <Switch className='versions-quiet versions:mt-3' checked={quiet} onChange={onQuiet} label={t('fits.quiet', { count: none })} description={t('fits.quiet_about')} controlPosition='end' />
            )}
            {(updates > 0 || none > 0) && !fits.data.may && <Quiet>{t('fits.may')}</Quiet>}
        </div>
    );
}

const Quiet = ({ children }: { children: ReactNode }) => <p className='versions:mt-1 versions:text-muted-foreground'>{children}</p>;

interface More {
    plan: Plan;
    image: string | null;
    clean: string[];
    fresh: boolean;
    onImage: (value: string | null) => void;
    onClean: (value: string[]) => void;
    onFresh: (value: boolean) => void;
}

/** What most people never need: another image, and a clean start. Closed until somebody opens it. */
export function More({ plan, image, clean, fresh, onImage, onClean, onFresh }: More) {
    const { t } = useWords();
    const [open, setOpen] = useState(false);
    const images = plan.images ?? [];
    const picked = images.find((one) => (image === null ? one.image === (plan.java?.image ?? images.find((some) => some.now)?.image) : one.image === image));
    const java = plan.java;
    const wrong = image !== null && java && picked ? (picked.java === null ? 'unknown' : picked.java < java.needs ? 'old' : java.most !== null && picked.java > java.most ? 'new' : null) : null;
    const turn = (what: string, on: boolean) => onClean(on ? [...clean, what] : clean.filter((one) => one !== what));
    const world = plan.world_name !== null && plan.world_name !== undefined;
    if (!open) {
        return (
            <button type='button' className='versions-more versions-link versions:self-start' aria-expanded={false} onClick={() => setOpen(true)}>
                {t('more.open')}
            </button>
        );
    }
    return (
        <div className='versions-more-open versions:flex versions:flex-col versions:gap-4 versions:border-t versions:border-border versions:pt-4'>
            {images.length > 1 && (
                <fieldset>
                    <legend className='versions:text-sm versions:font-medium'>{t('more.image')}</legend>
                    <div className='versions:mt-2 versions:flex versions:flex-wrap versions:gap-2' role='group'>
                        {images.map((one) => (
                            <Button key={one.image} size='small' className='versions-image versions:min-h-10' isSecondary={one !== picked} color={one === picked ? undefined : 'grey'} aria-pressed={one === picked} onClick={() => onImage(one.image)}>
                                <bdi>{one.label}</bdi>
                            </Button>
                        ))}
                    </div>
                    {wrong && (
                        <p role='alert' className='versions-image-wrong versions:mt-2 versions:text-sm'>
                            {t(`more.image_${wrong}`, { needs: java!.needs, most: java!.most ?? '' })}
                        </p>
                    )}
                </fieldset>
            )}
            {plan.clean && (
                <div className='versions:flex versions:flex-col versions:gap-3'>
                    <p className='versions:text-sm versions:font-medium'>{t('more.clean')}</p>
                    {world && plan.world !== 'apart' && <Switch checked={fresh} onChange={onFresh} label={t('more.world')} description={t('more.world_about')} controlPosition='end' />}
                    <Switch checked={clean.includes('addons')} onChange={(on) => turn('addons', on)} label={t('more.addons')} description={t('more.addons_about')} controlPosition='end' />
                    <Switch checked={clean.includes('settings')} onChange={(on) => turn('settings', on)} label={t('more.settings')} description={t('more.settings_about')} controlPosition='end' />
                    <p className='versions:text-sm versions:text-muted-foreground'>{t('more.kept')}</p>
                </div>
            )}
        </div>
    );
}
