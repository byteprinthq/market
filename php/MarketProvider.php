<?php

declare(strict_types=1);

namespace Market;

use Pterodactyl\Exceptions\Extensions\InvalidExtensionException;
use Pterodactyl\Events\Extensions\ExtensionRemoving;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Market\Sources\Sources;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;
use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

final class MarketProvider extends ExtensionProvider
{
    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The words for the activity log of the server, next to the panel's own.
        $this->app->make('translation.loader')->addPath($this->extensionPath('resources', 'activity'));
        $this->registerPermissions('Find, install and look after plugins, mods and packs.', [
            'view' => 'Look at Market and at what is installed. Also needs the right to read files.',
            'install' => 'Install and update plugins, mods, data packs and resource packs. Also needs the rights to create and change files.',
            'manage' => 'Switch things off and remove them. Also needs the rights to change and delete files.',
            'crossplay' => 'Let Bedrock players in with Geyser and Floodgate. Also needs the rights to create, change and delete files.',
            'packs' => 'Install modpacks. Also needs the rights to create, change and delete files.',
        ]);
        $this->registerSettings(new ExtensionSettingsDefinition($this->settings(), $this->form()));
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), fn (User $user, Server $server): array => ['here' => $here = Guard::allows($user, $server, 'view') && Setup::concerns($server), 'new' => $here ? Look::known($server) : 0]);
        if (OwnRoutes::needed($this->id())) {
            $this->registerAuthenticatedWebRoutes($this->extensionPath('routes', 'web.php'));
            $this->registerWebRoutes($this->extensionPath('routes', 'guest.php'));
        }
        // What lies on a server must not be forgotten with the tables: the owner is told first, with the one command.
        Event::listen(ExtensionRemoving::class, function (ExtensionRemoving $event): void {
            if ($event->manifest->id !== $this->id()) {
                return;
            }
            throw_if(Schema::hasTable('market_changes') && Change::query()->where('kept', true)->exists(), InvalidExtensionException::class, trans('ext-market::ui.removing_kept'));
        });
        $this->registerCommands([TidyCommand::class, ReviveCommand::class, LookCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            $schedule->command('market:revive')->everyMinute()->when(Change::waits(...))->withoutOverlapping(5);
            $schedule->command('market:look')->dailyAt('05:10')->when(LookCommand::wanted(...))->withoutOverlapping(120)->runInBackground();
            $schedule->command('market:tidy')->dailyAt('04:40')->when(TidyCommand::wanted(...))->withoutOverlapping(120);
        });
        Event::listen(ExtensionRemoved::class, function (ExtensionRemoved $event): void {
            if ($event->identifier === 'market') {
                $this->forgetEverything();
            }
        });
    }

    /** @return list<Setting> */
    private function form(): array
    {
        $on = fn (string $key, string $about): Setting => Setting::make($key, $key, true, ['required', 'boolean'])->label(Sources::ALL[$key][0])->help($about)->field('toggle')->tab('Sources');
        // The list of eggs is only read when an administrator opens the form.
        $eggs = $this->app->bound('request') && request()->is('api/admin/*') ? rescue(fn (): array => Egg::query()->orderBy('name')->get(['id', 'name'])->map(fn (Egg $egg): array => ['value' => $egg->id, 'label' => $egg->name])->all(), [], false) : [];

        return [
            $on('modrinth', 'Plugins, mods, modpacks, data packs and resource packs. Asks api.modrinth.com.'),
            $on('hangar', 'Plugins for Paper, Velocity and Waterfall. Asks hangar.papermc.io.'),
            $on('spiget', 'Plugins of SpigotMC, read through api.spiget.org. No checksums; many are only links.'),
            $on('umod', 'Plugins for Rust. Asks umod.org.'),
            $on('thunderstore', 'Mods for Valheim. Asks thunderstore.io. No checksums.'),
            Setting::make('tags', 'tags', true, ['required', 'boolean'])->label('List of mods only players need')->help('Corrects wrong marks of some mods, so that they are left out on servers. Asks pyrohost.github.io once a day.')->field('toggle')->tab('Sources'),
            Setting::make('curseforge_key', 'curseforge_key', '', ['nullable', 'string', 'max:200'])->label('CurseForge key')->help('CurseForge appears once you enter a key of your own from console.curseforge.com. Their terms apply to you.')->secret()->tab('Sources'),
            Setting::make('contact', 'contact', '', ['nullable', 'string', 'max:120', 'regex:/^[\x21-\x7e]*$/'])->label('How the sources can reach you')->help('An e-mail address or a website, sent along with every question to the sources. They like to have one before they block somebody. Empty: nothing is sent.')->tab('Sources'),
            Setting::make('eggs', 'eggs', [], ['nullable', 'array'])->label('Eggs')->help('Market is only shown on servers with these eggs. None chosen: on every server it knows something for.')->multiselect($eggs ?: [['value' => 0, 'label' => '-']])->tab('Limits'),
            Setting::make('limit', 'limit', 0, ['required', 'integer', 'min:0', 'max:5000'])->label('Most files on one server')->help('Plugins, mods and data packs together. 0: no limit. Modpacks are not counted.')->field('number')->tab('Limits'),
            Setting::make('max_mb', 'max_mb', 256, ['required', 'integer', 'min:1', 'max:1000'])->label('Largest file in MB')->help('Larger files are neither installed nor read to recognise them.')->field('number')->tab('Limits'),
            Setting::make('merge', 'merge', true, ['required', 'boolean'])->label('Put resource packs together')->help('Several resource packs become one file. The games of the players fetch it from this panel, so it has to be reachable for them.')->field('toggle')->tab('Limits'),
            Setting::make('merge_mb', 'merge_mb', 100, ['required', 'integer', 'min:1', 'max:250'])->label('Resource packs put together: largest in MB')->help('What all packs of one server may weigh together. The game takes no more than 250.')->field('number')->tab('Limits'),
            Setting::make('keep_days', 'keep_days', 14, ['required', 'integer', 'min:1', 'max:365'])->label('Days a change can be taken back')->help('The old files wait in the folder .market of the server and count towards its disk space.')->field('number')->tab('Limits'),
            Setting::make('look', 'look', true, ['required', 'boolean'])->label('Look for newer versions every day')->help('A small number in the menu shows how many there are. Nothing is ever updated by itself.')->field('toggle')->tab('Limits'),
            Setting::make('blocked', 'blocked', [], ['nullable', 'array'])->label('Blocked projects')->help('A link to the project page, or its name in the address. Nobody can find or install these.')->list(['string', 'max:255'], 200)->tab('Limits'),
        ];
    }

    /** Old files that still wait on servers stay there: they belong to the people who own the servers. market:tidy --all takes them away before. */
    private function forgetEverything(): void
    {
        foreach (['market_merged', 'market_crossplay', 'market_packs', 'market_steps', 'market_changes', 'market_files'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('migrations')->whereIn('migration', ['2026_12_23_000000_create_market_tables', '2026_12_25_000000_create_market_packs_table', '2026_12_26_000000_create_market_crossplay_table', '2026_12_27_000000_create_market_merged_table'])->delete();
        File::deleteDirectory(storage_path('app/private/market'));
    }
}
