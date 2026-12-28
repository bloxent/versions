<?php

declare(strict_types=1);

namespace Versions;

use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Illuminate\Support\Facades\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Translation\FileLoader;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class VersionsProvider extends ExtensionProvider
{
    public function register(): void
    {
        $this->app->scoped(Shelf::class);
    }

    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerPermissions('Permissions for the software and the version a server runs.', [
            'view' => 'Allows a user to see what the server runs, which versions exist and what was changed.',
            'change' => 'Allows a user to change the software and the version, and to go back. They also need the file permissions, and those for power, startup or backups where the change touches them.',
        ]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), [
            Setting::make('software', 'software', Software::usual())->multiselect(Software::options())
                ->label('Software')->help('What people can choose. A single egg can have its own list: Eggs, the egg, Versions. Quilt, NeoForge, Forge and Spigot need an egg with their installer. PowerNukkitX is a server for Bedrock that runs with Java: people with the Minecraft for Java cannot join it.'),
            Setting::make('oldest', 'oldest', '', ['nullable', 'string', 'regex:/^\d+(\.\d+){1,2}$/'])
                ->label('Oldest Minecraft version')->help('For example 1.20.1. Older ones are not offered. Empty: all of them. Does not count for proxies and Bedrock.'),
            Setting::make('snapshots', 'snapshots', true, ['boolean'])->field('toggle')
                ->label('Snapshots')->help('Unfinished versions can be shown when somebody asks for them. They are never offered first.'),
            Setting::make('look', 'look', true, ['boolean'])->field('toggle')
                ->label('Look for newer builds once a day')->help('Puts a mark on the menu entry of servers that run an older build. Nothing is changed, and no server is asked.'),
            Setting::make('backup', 'backup', true, ['boolean'])->field('toggle')
                ->label('Backup is switched on at the start')->help('People can switch it off for one change. It needs a free place among the backups of the server.'),
            Setting::make('hours', 'hours', 6, ['integer', 'between:1,168'])->field('number')
                ->label('Keep the lists for (hours)')->help('So long a list is used before its source is asked again. When a source does not answer, the last list stays in use.'),
        ]));
        $this->registerFields(Egg::class, EggFields::class);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The panel takes away the files and the settings. Tables are ours to take, while the migrations are still here. What lies on a
        // server must not be forgotten with them: the owner is told first, with the one command.
        Event::listen(ExtensionRemoving::class, function (ExtensionRemoving $event): void {
            if ($event->manifest->id !== $this->id()) {
                return;
            }
            throw_if(Schema::hasTable('versions_changes') && Change::query()->where('kept', true)->exists(), InvalidExtensionException::class, trans('ext-versions::ui.removing_kept'));
            rescue(fn () => $this->app->make('migrator')->reset([$this->extensionPath('database', 'migrations')]));
        });
        $this->registerCommands([ForgetCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->call(Work::wake(...))->everyMinute()->when(Work::waits(...))->name('versions:wake')->withoutOverlapping(5);
            $schedule->job(LookJob::class)->dailyAt('05:37')->when(LookJob::wanted(...))->name('versions:look');
        });
        // The mark in the menu goes along with the panel's own answer about the server.
        Along::with($this->id(), fn (User $user, Server $server): array => ['new' => $user->can('ext.versions.view', $server) && Newer::known($server)]);
    }
}
