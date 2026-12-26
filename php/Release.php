<?php

declare(strict_types=1);

namespace Versions;

/**
 * Exchanges the files of a whole release. Nothing is written over and nothing is deleted: what goes out is put into one folder, what comes in is taken
 * from another, and the same two folders lead back. Every move can be asked for again: it does only what is still missing.
 */
final readonly class Release
{
    /** The archive lies in the folder it is unpacked into. */
    public const string ARCHIVE = 'release.zip';

    /** @param list<string> $units see Bedrock::inspect() */
    public function __construct(private ServerFiles $files, private array $units, private string $out, private string $in) {}

    /**
     * What of a release is exchanged on this server.
     *
     * @param  list<string>  $new
     * @param  list<string>  $old  what the release before had brought, as far as we know it: what is gone from the new one goes too
     * @return list<string>
     */
    public static function units(ServerFiles $files, array $new, array $old): array
    {
        $own = array_intersect(Bedrock::OWN, array_map(strval(...), array_keys($files->in('/'))));
        $stays = array_intersect(Bedrock::LISTS, $own) === [] ? $own : [...$own, ...Bedrock::LISTS];

        return array_values(array_diff(array_unique([...$new, ...$old]), $stays));
    }

    public function putAside(): void
    {
        $this->shift('', $this->out);
    }

    public function bringIn(): void
    {
        $this->shift($this->in, '');
    }

    /** The first half of the way back: only what came in goes out again, a thing that is still waiting outside has not come in. Not after the second half. */
    public function takeOut(): void
    {
        $this->shift('', $this->in);
    }

    public function putBack(): void
    {
        $this->shift($this->out, '');
    }

    private function shift(string $from, string $to): void
    {
        [$here, $there] = [$this->present($from), $this->present($to)];
        $moves = [];
        foreach ($this->units as $unit) {
            if (isset($here[$unit]) && ! isset($there[$unit])) {
                $moves[] = ['from' => ltrim("$from/$unit", '/'), 'to' => ltrim("$to/$unit", '/')];
            }
        }
        if ($moves === []) {
            return;
        }
        $this->folders($to);
        $this->files->moveAll($moves);
        $after = $this->present($from);
        foreach ($moves as $move) {
            $unit = $from === '' ? $move['from'] : substr($move['from'], strlen($from) + 1);
            throw_if(isset($after[$unit]), Refused::class, 'swap');
        }
    }

    /** @return array<string, true> the units that lie in this folder */
    private function present(string $folder): array
    {
        $found = array_fill_keys(array_map(strval(...), array_keys($this->files->in("/$folder"))), true);
        foreach (Bedrock::SHARED as $shared) {
            foreach (isset($found[$shared]) ? array_keys($this->files->in(ltrim("$folder/$shared", '/'))) : [] as $name) {
                $found["$shared/$name"] = true;
            }
        }

        return array_intersect_key($found, array_flip($this->units));
    }

    private function folders(string $folder): void
    {
        foreach (['', ...Bedrock::SHARED] as $part) {
            $path = trim("$folder/$part", '/');
            if ($path !== '' && ! $this->files->has($path)) {
                $this->files->folder($path);
            }
        }
    }
}
