import { http } from '@pterodactyl/sdk';

export type Folder = 'plugins' | 'mods';
export type StepName = 'fetch' | 'check' | 'unpack' | 'stop' | 'backup' | 'world' | 'aside' | 'swap' | 'install' | 'along' | 'asideback' | 'alongback' | 'start' | 'watch';

/** A software in one version. Null where it is not known. */
export interface Thing {
    software: string | null;
    name: string | null;
    version: string | null;
    build: string | null;
}

export interface Change {
    id: number;
    kind: 'change' | 'back';
    status: 'running' | 'done' | 'failed' | 'cancelled';
    step: StepName;
    steps: StepName[];
    percent: number;
    note: string | null;
    from: Thing;
    to: Thing;
    by: string;
    /** The server had no file before. */
    first: boolean;
    at: string;
    finished: string | null;
    /** Where the world from before is kept, when the change moved it. */
    world: { action: 'carry' | 'keep' | 'fresh' | 'restore'; folder: string } | null;
    /** Not everything could be put back: here is the whole world from before, unless it is in its place. */
    whole: string | null;
    /** Put back, and this is what was played while the change was on. */
    played: string | null;
    /** What the console said when it did not start. Empty for whoever may not look at the console. */
    said: string[];
    /** Why a change that did not start was not taken back by itself. */
    stays: 'person' | 'settings' | 'files' | 'world' | 'up' | null;
    /** It is waited for what the node tells about what people did. */
    waits: boolean;
    /** The plugins and mods Market brought along, switched off, or could not bring. */
    along: { names: string[]; off: string[]; left: { name: string; why: string }[] } | null;
    along_left: boolean;
    /** The folder with what was put aside before the change. */
    away: string | null;
    backup: boolean;
    cancel: boolean;
    cancelling: boolean;
}

export interface Offer {
    id: string;
    name: string;
    kind: 'game' | 'proxy' | 'bedrock' | 'nukkit' | 'pocketmine';
    reachable: boolean;
}

export interface PageData {
    can_change: boolean;
    fits: boolean;
    software: Offer[];
    snapshots: boolean;
    /** Software the plan of this server does not allow. */
    barred: { id: string; name: string }[];
    /** False: the plan of this server allows finished versions and builds only. */
    experimental: boolean;
    backup: boolean;
    running: Change | null;
    back: Thing | null;
    history: Change[];
}

export interface Now extends Thing {
    state: 'known' | 'unknown' | 'none' | 'reading';
    jar: string | null;
    java: number | null;
}

export interface Versions {
    versions: { id: string; stable: boolean }[];
    suggest: string | null;
    old_since: string | null;
}

export interface Build {
    id: string;
    at: string | null;
    channel: 'stable' | 'beta' | 'alpha';
    changes: string[] | null;
}

export interface Plan {
    now: Now;
    to: Thing;
    running: boolean;
    worlds: 'fine' | 'newer' | 'older' | 'unknown';
    /** What happens to the world because the new software keeps it elsewhere. */
    world: 'carry' | 'keep' | 'apart' | 'restore' | null;
    /** There are worlds, but which one is played cannot be told: no copy is made. */
    unseen?: boolean;
    /** Room for the copy of the world, in bytes. size null: too large to count now; free null: no limit. */
    space: { size: number | null; need: number | null; free: number | null; short: boolean } | null;
    addons: { folder: Folder; count: number; keep: 'same' | 'maybe' | 'lost' }[];
    backup: { possible: boolean; why: 'right' | 'off' | 'full' | 'soon' | null };
    stops: string[];
    rights: string[];
    /** Only for a change, not for the way back. */
    channel?: Build['channel'];
    /** The person has to say yes to Mojang's licence before the download. */
    agree?: boolean;
    /** Null: Bedrock runs without Java. */
    java?: { needs: number; most: number | null; has: number | null; state: 'fine' | 'change' | 'missing' | 'new' | 'unknown'; image: string | null; label: string | null } | null;
    egg?: { id: number; name: string; needed: boolean; move: boolean } | null;
    reinstall?: boolean;
    script?: string | null;
    size?: number | null;
    world_name?: string | null;
    images?: { image: string; label: string; java: number | null; now: boolean }[];
    clean?: boolean;
    /** From Java to Bedrock or the other way round: nothing of the server before can be used. */
    other?: boolean;
    /** The makers publish no sum of this file. */
    unsigned?: boolean;
    /** Only for the way back: do the plugins and mods that came along go back too? */
    along?: 'back' | 'late' | null;
    away?: number;
}

/** One plugin or mod, and what it is for the new version. */
export interface FitFile {
    path: string;
    name: string;
    kind: string;
    off: boolean;
    state: 'fits' | 'update' | 'none' | 'lost' | 'unknown';
    number: string;
    newest: { id: string; number: string } | null;
    link: string | null;
}

export interface FitAnswer {
    there: 'yes' | 'old' | 'none' | 'right';
    files: FitFile[];
    may: boolean;
}

/** A world that was put aside. needed: the way back brings it. */
export interface KeptWorld {
    name: string;
    /** Plugins, mods and settings rather than a world. */
    files: boolean;
    why: 'before' | 'after';
    size: number | null;
    needed: boolean;
}

export interface Wish {
    software: string;
    version: string;
    build: string;
    egg?: boolean;
}

export interface Yes {
    backup: boolean;
    older: boolean;
    /** Start with a new world, where the old one cannot come along whole. */
    fresh?: boolean;
    agree?: boolean;
    /** Bring the plugins and mods that have a fitting version, and switch off those that have none. */
    bring?: boolean;
    quiet?: boolean;
    /** Take it back by itself when the server does not start with it. */
    guard?: boolean;
    /** What is put aside before. */
    clean?: string[];
    image?: string | null;
}

const at = (server: string, path = '') => `/api/client/servers/${server}/extensions/versions${path}`;
const part = encodeURIComponent;

export const api = {
    page: async (server: string) => (await http.get<PageData>(at(server))).data,
    now: async (server: string) => (await http.get<Now>(at(server, '/now'), { timeout: 60_000 })).data,
    newer: async (server: string) => (await http.get<{ build: string | null; version: string | null; of: string | null }>(at(server, '/newer'), { timeout: 60_000 })).data,
    versions: async (server: string, software: string) => (await http.get<Versions>(at(server, `/software/${software}`), { timeout: 60_000 })).data,
    builds: async (server: string, software: string, version: string) =>
        (await http.get<{ builds: Build[]; old_since: string | null }>(at(server, `/software/${software}/${part(version)}`), { timeout: 60_000 })).data,
    build: async (server: string, software: string, version: string, build: string) =>
        (await http.get<Build>(at(server, `/software/${software}/${part(version)}/${part(build)}`), { timeout: 60_000 })).data,
    plan: async (server: string, wish: Wish) => (await http.post<Plan>(at(server, '/plan'), wish, { timeout: 60_000 })).data,
    start: async (server: string, wish: Wish, yes: Yes) => (await http.post<{ running: Change }>(at(server, '/changes'), { ...wish, ...yes }, { timeout: 60_000 })).data,
    fits: async (server: string, wish: Wish) => (await http.post<FitAnswer>(at(server, '/fits'), wish, { timeout: 90_000 })).data,
    planBack: async (server: string) => (await http.get<Plan>(at(server, '/back'), { timeout: 60_000 })).data,
    back: async (server: string, yes: Yes) => (await http.post<{ running: Change }>(at(server, '/back'), yes, { timeout: 60_000 })).data,
    kept: async (server: string) => (await http.get<{ kept: KeptWorld[]; may: boolean }>(at(server, '/kept'), { timeout: 60_000 })).data,
    deleteKept: async (server: string, name: string) => (await http.delete(at(server, '/kept'), { data: { name }, timeout: 60_000 })).data,
    cancel: async (server: string) => (await http.post(at(server, '/cancel'))).data,
};

/** The word our own answers carry when something cannot be done; the languages have a sentence for each. */
export function stopOf(error: unknown): string | null {
    const stop = (error as { response?: { data?: { stop?: unknown } } } | null)?.response?.data?.stop;
    return typeof stop === 'string' ? stop : null;
}
