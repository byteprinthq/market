# Market

Find, install, update and remove plugins, mods, modpacks, data packs and resource packs on the page of a server, and take back what went wrong.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The Market page: add-ons found for this server](art/page.webp)

## What you get

A page "Market" on every server it knows something for:

- **It looks at the server first.** Software and version of the game come from the server's own files, the name of its jar or the startup settings, and the
  page only shows what fits. If it is wrong or cannot tell, choose yourself; that only changes what is shown, never the server.
- **One search for several sources**: [Modrinth](https://modrinth.com), [Hangar](https://hangar.papermc.io), [SpigotMC](https://www.spigotmc.org) through
  [Spiget](https://spiget.org), [uMod](https://umod.org) for Rust, [Thunderstore](https://thunderstore.io) for Valheim, and CurseForge with a key of your own.
- **Every project with its page**: description, pictures, versions with what changed, what it needs, licence, and links to where it comes from. What a source
  does not let us install is a link to its page.
- **You see everything before it happens**: what else it needs, what gets replaced, what does not fit. Nothing is ever overwritten unasked.
- **Takes itself back when the server does not start.** Tick it, and Market starts the server with what is new. If it does not come up, the files before return and the page shows
  what the console said. It never does so when a person has done something on the server in the meantime.
- **Mods that only players need are named before the install** and left out, alone and inside packs. Tick one to install it all the same.
- **A mod for other software brings it along**: on a Paper server a Fabric mod can be installed together with the change to Fabric, as one change with one way back. Needs [Versions](https://github.com/bloxent/versions).
- **Several resource packs as one**: collect them, put them in order, and the panel joins them, gives them to the games of the players and writes address and SHA-1 into `server.properties`.
- **Several at once**: collect plugins, mods and data packs while looking around and install them in one go; mark installed ones to switch off, switch on, install again or remove.
- **Installed**: every file in the folders, recognised by its checksum where Modrinth or Hangar knows it. Update one or all, go back to an older version, switch off without deleting, remove.
- **Every kind on every Minecraft server**: plugins, mods, modpacks, data packs and resource packs can always be looked through. What the software of the
  server cannot load says so in one sentence, with what it needs.
- **Modpacks** from Modrinth, and from CurseForge with a key of your own: choose the version, filter by game version and loader, and see which mods are in it.
  The pack is read first and nothing is changed. Only what a server needs is installed, and what is left out for players only is named.
- **A pack that needs other software brings it along**, with the extension [Versions](https://github.com/bloxent/versions). One summary shows the game version, the loader and its build, Java, the
  memory and space, and what happens to world, plugins and settings. Then a backup, the software, the files and the first start, watched until the server is up. Old plugins are put aside, never deleted.
  A world of a newer game version is never opened by an older one: you get a new world and the old one is kept.
- **Update a pack and keep what you changed**: files you edited, added or removed stay as you left them. Remove a pack with its files, and go back to the software before if you like.
- Your `server.properties`, player lists and server file stay, and `eula.txt` is never written: that consent is yours.
- **Data packs for any world** of the server, and a small number in the menu when there are newer versions. Nothing is ever updated by itself.
- **Remove with or without its settings**. The folder with the settings of a plugin stays unless you choose otherwise.
- **Crossplay**: people with the Bedrock Edition on a Java server in one press, with Geyser and Floodgate from their makers. See below.
- **Add-ons for a Bedrock Dedicated Server**: behaviour and resource packs, on and off for each world and in the right order. See below.
- **Undo**: old files wait in the folder `.market` of the server. Every change can be taken back for 14 days, also a whole modpack.
- **It goes on by itself** in the panel's queue. Close the page, come back, go on after something was interrupted, or stop it: then everything is as before.

### Crossplay

For Paper, Purpur, Folia, Spigot, Velocity, Waterfall, BungeeCord, Fabric and NeoForge, as far as [the makers of Geyser support them](https://geysermc.org/wiki/geyser/supported-versions).

- **One press** fetches [Geyser](https://geysermc.org) and Floodgate from their official download address with their checksums, and ViaVersion where the server is older than the
  version Geyser speaks. An address and a port to give to players are shown at the end.
- **A second port of the server** is needed. Use one it has, or get a new one the way the panel gives ports: with the owner's switch, the limit of the server and
  the right to add ports. If there is none, the page says so and whom to ask. Nothing goes around these rules.
- **The settings of Geyser are written, yours stay.** Only the lines for the port, the address and the sign-in are changed. A Geyser that is there already is taken over with its settings.
- **After the start it is asked whether it answers**, the same question a Bedrock game asks first. This proves the finding of the server (TCP). Playing goes over UDP on
  the same port, so your host has to let both through.
- **Update** when there is a newer build, move to another port, or **take it off** again: files, folders, lines and the port go, and what was there before comes back.
- Behind a proxy it belongs on the proxy. The page says so on a server that stands behind one.

### Add-ons for Bedrock Dedicated Server

- **Upload** `.mcpack`, `.mcaddon` or `.zip`. It is read first: names, versions, what each pack needs, what it would replace. Nothing is changed before you say yes.
- **Per world**: on, off, and the order. The first pack in the list wins where two change the same thing.
- **What players have to download** (texture pack required) and **Beta APIs** for add-ons with scripts are switches on the same page.
- **Remove and undo**: the server and its worlds are afterwards as they were, file for file.
- An archive from a stranger is never unpacked on the server. The panel takes it apart, leaves out programs and paths that lead elsewhere, and hands on a clean one.
- For another version of the Bedrock server itself there is [Versions](https://github.com/bloxent/versions).

### How files get in

Files from Modrinth, Hangar and the hosts a modpack may use are fetched by the node itself when their checksum is known, then read back and checked. All others go
through the panel. The node follows redirects without asking, so the panel walks the way first and hands over the last address, and only when it lies with one of
those hosts. A wrong checksum, a login page instead of a jar, or a name with a path in it stops the change before anything on the server is touched.
A checksum says that the file is the one the author uploaded. It does not say that the author means well.

## Every feature in pictures

### Find add-ons for this server

The page knows the software and version of the server and shows what fits it.

![Market on a Paper server with add-ons that fit its version](art/page.webp)

### Several resource packs as one

Collect packs while looking around, put them in order, and the server gives players one pack. The one higher up wins; lists of words and sounds are joined.

![Three resource packs in their order, ready to be put together](art/merge.webp)

### Take it back by itself

Let the server start with what is new. When it does not come up, Market brings back what was there and shows what the console said.

![A plugin that took itself back because the server did not start](art/fell.webp)

### Several at once

![Installed plugins marked to be switched off, installed again or removed together](art/several.webp)

### A mod that needs other software

![A Fabric mod on a Paper server: the software can change in the same step](art/move.webp)

### Choose sources and kinds

You can narrow the list by kind, source and order.

![The filters of Market with their choices open](art/choose.webp)

### Search

Search all switched on sources at once.

![Search results in Market](art/search.webp)

### Read about a project

A project opens with its description and versions before you install it.

![The page of one project with its description](art/project.webp)

### See the plan before installing

You see which files come, from where and what they need, before anything is written.

![The plan for installing Chunky with its files](art/plan.webp)

### See what is installed

Files already on the server are listed. You can update, switch off or remove them.

![List of installed plugins on the server](art/installed.webp)

### A modpack for a server with other software

The summary says what comes, what is put aside and what the server needs, before anything happens.

![The summary of a modpack that brings its own software](art/pack.webp)

### Which mods are in a pack

![The mods of a modpack in a list](art/inside.webp)

### Take a change back

Every change is kept for some days and can be undone.
Folders that a pack put aside whole (plugins, mods, worlds) stay until you delete them; the tab Changes shows how large they are.

![Everything that was changed, each with Undo](art/changes.webp)

### Let Bedrock players in

Geyser and Floodgate are set up in one press. The page says whether the port answers and what players type in.

![Crossplay is set up, with address and port to give to players](art/crossplay.webp)

The port is one the server has, or a new one the panel gives.

![The dialog with files, port and restart](art/crossplay-set.webp)

### Add-ons of a Bedrock server

Switch packs on and off for a world and put them in order.

![Add-ons of a Bedrock server with their versions and order](art/addons.webp)

### Settings for the owner

The owner of the panel chooses the sources and sets the limits.

![The settings of Market in the admin area](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="Market in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="Market on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/market/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/market

The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## With Plans

With the extension [Plans](https://github.com/bloxent/plans) the owner of the panel decides per game and egg where Market is open, which kinds may be installed (plugins, mods, modpacks, data packs, resource packs, add-ons for Bedrock, crossplay), from which sources, and how large a file may be. This comes on top of the settings below: both have to allow it. What is installed stays and can still be switched off, removed and taken back. `tests/plans.php` tries this with a stand-in.

## Settings

Admin, Extensions, Market:

| Setting | At the start | |
| --- | --- | --- |
| Modrinth, Hangar, SpigotMC, uMod, Thunderstore | on | Each can be switched off |
| CurseForge key | empty | CurseForge appears once you enter a key from console.curseforge.com. It is stored encrypted |
| How the sources can reach you | empty | An address sent along with every question, which the sources like to have |
| Eggs | none | Show Market only on servers with these eggs. None: on every server it knows something for |
| Most files on one server | 0 | 0 is no limit. Modpacks are not counted |
| Largest file in MB | 256 | |
| Days a change can be taken back | 14 | The old files count towards the disk space of the server |
| Look for newer versions every day | on | Counts them for the number in the menu. Nothing is updated by itself |
| List of mods only players need | on | Corrects wrong marks of some mods. Asks for a public list once a day, see below |
| Put resource packs together | on | |
| Resource packs put together: largest in MB | 100 | 1 to 250. The files lie in the storage of the panel |
| Blocked projects | none | Links or names. Nobody finds or installs these |

## Rights

| Right | Also needs | |
| --- | --- | --- |
| Look (`ext.market.view`) | read files | The page and what is installed |
| Install (`ext.market.install`) | create and change files | Install and update |
| Manage (`ext.market.manage`) | change and delete files | Switch off and remove |
| Crossplay (`ext.market.crossplay`) | create, change and delete files | Set up, update, move and take off Geyser. A new port needs the right to add ports, giving it back the right to remove them, a restart the rights for that |
| Packs (`ext.market.packs`) | create, change and delete files | Modpacks. A backup needs the right for backups, a change of software the right of Versions to change it, starting and stopping the rights for that |

Opening the page changes nothing. Files nobody has read yet are read when somebody opens it who may install, manage or use packs.
To take a change back you need the right of the change. Everything is in the activity log of the server.

## What leaves your panel

The panel asks the sources that are switched on: `api.modrinth.com`, `hangar.papermc.io`, `api.spiget.org`, `umod.org`, `thunderstore.io`,
`api.curseforge.com`, and for crossplay `download.geysermc.org`. They see the address of your panel, the words somebody searched for, and the checksums of files in the plugin and mod folders. They
do not see who asked or which server it was for. Files come from them and from the places they send us on to; for modpacks also from GitHub and GitLab.
Pictures in descriptions are fetched by the panel from wherever the author put them, so the browser of your users never asks a stranger.
Answers are kept for minutes to hours, and the panel keeps to fewer questions than the sources allow.

Which mods only players need is told by their makers on Modrinth. Some tell it wrong, so the panel also fetches the list [Bad Mod Tags](https://github.com/pyrohost/bad-mod-tags) (MIT licence)
once a day from `pyrohost.github.io`. When it cannot be reached, everything works without it.

A single resource pack is not stored on the server. Its address is written into `server.properties`, so the game of every player loads it from Modrinth. Resource packs that were put together lie
in the storage of the panel, and the games of the players fetch them there without signing in, by an address nobody can guess. So the address of the panel has to be reachable for players.

## What it cannot do

- Without the extension Versions it does not change the server software. When a modpack needs another one, it says so and what to do.
- NeoForge, Forge and Quilt before Minecraft 26.1 need an egg with their installer in your panel, opened for other servers on its page under Versions. Market says when there is none.
- Mods that only players need are left out when Modrinth says so. A pack may also bring one that Modrinth does not know, among its own files, and then the server
  does not start: Market says so, the console names the mod. Remove it under Installed, or take the pack back.
- The memory a pack needs is an estimate by the number of its mods. Makers seldom say it.
- Crossplay does not open ports in the firewall of your host, and it cannot tell from inside whether UDP arrives.
- Add-ons from the marketplace of the game are bound to the account that bought them and cannot be put on a server.
- Scripts of an add-on are made for certain releases of the server. The page shows the oldest release a pack asks for; only the console says whether its scripts run.
- SpigotMC names no checksums and only rough versions; the page says so. Paid projects are links.
- CurseForge was built after its documentation and tested with pretended answers only, not with a real key.
- Files that a maker on CurseForge does not let others hand out are listed with links. You put them there yourself.
- FTB packs are not offered: their service answers without a key, but its makers want to be asked for permission first, and there are no published terms that give it.
- Hytale is not offered: its mods are only handed out through CurseForge, and nothing could be tried without a key and a server of the game.
- Plugins for PocketMine and PowerNukkitX are not offered: the first have only an archive without a search left, the second no working service.
- Data packs are not joined, because the game itself loads several side by side.
- A resource pack that was put together keeps the versions it was made from until you put it together again.
- Settings that a plugin wrote itself are not touched, also not when you take a change back.
- Thunderstore packages that bring more than plugins have to be installed by hand.
- The panel's own activity page shows its sentences only in English. For any other language it needs the extension [Languages](https://github.com/bloxent/languages); the pages of this extension do not.

## Remove it

    php artisan market:tidy --all
    blx remove market

The first line takes the old files (`.market`) from the servers. While some are kept, the removal is refused and names that command. The tables,
settings and pictures of Market go when it is removed. What was installed stays on the servers.

## Build it yourself

    blx dev

Tests, inside a panel that has Market: `php tests/unit.php`, `php tests/bedrock.php`, `php tests/routes.php`, `php tests/addons.php`, `php tests/real.php` and `php tests/others.php` (ask the sources, and make servers of their own), `php tests/broken.php` (stops the work in the middle again and again).

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
