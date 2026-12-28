<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Daemon\FilesClient;
use RuntimeException;

/** The files of one server, through its node. */
final class ServerFiles
{
    private readonly FilesClient $files;

    public function __construct(private readonly Server $server)
    {
        $this->files = Daemon::server($server)->files();
    }

    /** @return array<string, array{size: int, changed: string, link: bool}> name => facts; empty when the folder is not there */
    public function in(string $folder): array
    {
        Turn::beat();
        // Whether a folder is there, the folder above says: asked for a missing one, the node writes an error into its log.
        $path = trim($folder, '/');
        if ($path !== '' && ! $this->has($path)) {
            return [];
        }
        $all = [];
        Listing::each($this->server, '/'.$path, function (array $file) use (&$all): void {
            $all[$file['name']] = ['size' => (int) ($file['size'] ?? 0), 'changed' => (string) ($file['modified'] ?? ''), 'link' => (bool) ($file['symlink'] ?? false)];
        });

        return $all;
    }

    public function has(string $path): bool
    {
        return array_key_exists(basename($path), $this->in(str_replace('\\', '/', dirname('/'.$path))));
    }

    public function text(string $path): string
    {
        return $this->files->getContent($path, 1_000_000);
    }

    public function write(string $path, string $content): void
    {
        $this->files->putContent($path, $content);
    }

    /** Any file of a moderate size, as it is. */
    public function copy(string $from, string $to): void
    {
        $this->files->putContent($to, $this->files->getContent($from, 8_000_000));
    }

    public function folder(string $path): void
    {
        $this->files->createDirectory(basename($path), dirname('/'.$path));
    }

    public function move(string $from, string $to): void
    {
        $this->files->renameFiles('/', [['from' => $from, 'to' => $to]]);
    }

    /** @param list<array{from: string, to: string}> $moves */
    public function moveAll(array $moves): void
    {
        $this->files->renameFiles('/', $moves);
    }

    public function runnable(string $path): void
    {
        $this->files->chmodFiles('/', [['file' => $path, 'mode' => '0755']]);
    }

    /** @return string the name of the archive, made in the folder it packs from. The node answers when it is done. */
    public function compress(string $name, string $in = '/'): string
    {
        return Turn::node(fn (): string => (string) $this->files->compressFiles($in, [$name])['name']);
    }

    public function decompress(string $archive, string $in = '/'): void
    {
        Turn::node(fn () => $this->files->decompressFile($in, $archive));
    }

    public function remove(string ...$paths): void
    {
        $this->files->deleteFiles('/', array_values($paths));
    }

    /** The node fetches a file by itself and answers at once, with a name for the download. */
    public function pull(string $url, string $folder, string $name): ?string
    {
        return $this->files->pull($url, $folder, ['filename' => $name, 'foreground' => false])->json('identifier');
    }

    public function stopPull(string $download): void
    {
        $this->node()->request('DELETE', "/api/servers/{$this->server->uuid}/files/pull/".rawurlencode($download));
    }

    /**
     * Brings a file here, gives it to $look and throws it away. A jar is too large for the memory.
     *
     * @template T
     *
     * @param  callable(string): T  $look
     * @return T
     */
    public function borrow(string $path, callable $look): mixed
    {
        $here = Scratch::make();
        try {
            $this->node()->request('GET', "/api/servers/{$this->server->uuid}/files/contents", [
                'query' => ['file' => $path], 'sink' => $here, 'timeout' => 240, 'progress' => static fn () => Turn::beat(),
            ]);

            return $look($here);
        } finally {
            @unlink($here);
        }
    }

    /** Hands a file that lies here to the node, piece by piece: it is too large for the memory. */
    public function send(string $here, string $path): void
    {
        $handle = fopen($here, 'rb');
        throw_if($handle === false, RuntimeException::class, 'The file is gone.');
        try {
            $this->node()->request('POST', "/api/servers/{$this->server->uuid}/files/write", [
                'query' => ['file' => $path], 'body' => $handle, 'headers' => ['Content-Length' => (string) filesize($here)], 'timeout' => 900, 'progress' => static fn () => Turn::beat(),
            ]);
        } finally {
            is_resource($handle) && fclose($handle);
        }
    }

    private function node(): DaemonConnection
    {
        return DaemonConnection::forNode($this->server->node);
    }
}
