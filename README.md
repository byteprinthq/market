# Market

Find, install, update and remove plugins, mods, modpacks, data packs and resource packs on the page of a server, and take back what went wrong.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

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
- **Installed**: every file in the folders, recognised by its checksum where Modrinth or Hangar knows it. Update one or all, go back to an older version, switch off without deleting, remove.
- **Modpacks** (`.mrpack`): read first, nothing changed; then you decide about a backup and about mods that are already there. Only what a server needs.
  Your `server.properties`, player lists and server file stay, and `eula.txt` is never written: that consent is yours.
- **Undo**: old files wait in the folder `.market` of the server. Every change can be taken back for 14 days, also a whole modpack.
- **It goes on by itself** in the panel's queue. Close the page, come back, or go on after something was interrupted.

### How files get in

Files from Modrinth, Hangar and the hosts a modpack may use are fetched by the node itself when their checksum is known, then read back and checked. All others go
through the panel. The node follows redirects without asking, so the panel walks the way first and hands over the last address, and only when it lies with one of
those hosts. A wrong checksum, a login page instead of a jar, or a name with a path in it stops the change before anything on the server is touched.
A checksum says that the file is the one the author uploaded. It does not say that the author means well.

## Every feature in pictures

### Find add-ons for this server

The page knows the software and version of the server and shows what fits it.

![Market on a Paper server with add-ons that fit its version](art/page.webp)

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

### Take a change back

Every change is kept for some days and can be undone.

![A change that switched a plugin off, with Undo](art/changes.webp)

### Settings for the owner

The owner of the panel chooses the sources and sets the limits.

![The settings of Market in the admin area](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="Market in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="Market on a phone">

## Install

    byp install https://github.com/byteprinthq/market

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## With Plans

With the extension [Plans](https://github.com/byteprinthq/plans) the owner of the panel decides per game and egg where Market is open, which kinds may be installed (plugins, mods, modpacks, data packs, resource packs), from which sources, and how large a file may be. This comes on top of the settings below: both have to allow it. What is installed stays and can still be switched off, removed and taken back. `tests/plans.php` tries this with a stand-in.

## Settings

Admin, Extensions, Market:

| Setting | At the start | |
| --- | --- | --- |
| Modrinth, Hangar, SpigotMC, uMod, Thunderstore | on | Each can be switched off |
| CurseForge key | empty | CurseForge appears once you enter a key from console.curseforge.com. It is stored encrypted |
| How the sources can reach you | empty | An address sent along with every question, which the sources like to have |
| Eggs | none | Show Market only on servers with these eggs. None: on every server it knows something for |
| Most files on one server | 0 | 0 is no limit. Modpacks are not counted |
| Largest file in MB | 100 | |
| Days a change can be taken back | 14 | The old files count towards the disk space of the server |
| Blocked projects | none | Links or names. Nobody finds or installs these |

## Rights

| Right | Also needs | |
| --- | --- | --- |
| Look (`ext.market.view`) | read files | The page and what is installed |
| Install (`ext.market.install`) | create and change files | Install and update |
| Manage (`ext.market.manage`) | change and delete files | Switch off and remove |
| Packs (`ext.market.packs`) | create, change and delete files | Modpacks. A backup needs the right for backups |

Opening the page changes nothing. Files nobody has read yet are read when somebody opens it who may install, manage or use packs.
To take a change back you need the right of the change. Everything is in the activity log of the server.

## What leaves your panel

The panel asks the sources that are switched on: `api.modrinth.com`, `hangar.papermc.io`, `api.spiget.org`, `umod.org`, `thunderstore.io`,
`api.curseforge.com`. They see the address of your panel, the words somebody searched for, and the checksums of files in the plugin and mod folders. They
do not see who asked or which server it was for. Files come from them and from the places they send us on to; for modpacks also from GitHub and GitLab.
Pictures in descriptions are fetched by the panel from wherever the author put them, so the browser of your users never asks a stranger.
Answers are kept for minutes to hours, and the panel keeps to fewer questions than the sources allow.

A resource pack is not stored on the server. Its address is written into `server.properties`, so the game of every player loads it from Modrinth.

## What it cannot do

- It does not change the server software. When a modpack needs another one, it says so and links to the extension Versions if you have it.
- SpigotMC names no checksums and only rough versions; the page says so. Paid projects are links.
- CurseForge was built after its documentation and tested with pretended answers only, not with a real key.
- Modpacks come from Modrinth. Packs of CurseForge are not installed.
- Settings that a plugin wrote itself are not touched, also not when you take a change back.
- Thunderstore packages that bring more than plugins have to be installed by hand.
- The panel's own activity page shows its sentences only in English. For any other language it needs the extension [Languages](https://github.com/byteprinthq/languages); the pages of this extension do not.

## Remove it

    php artisan market:tidy --all
    byp remove market

The first line takes the old files (`.market`) from the servers. While some are kept, the removal is refused and names that command. The tables,
settings and pictures of Market go when it is removed. What was installed stays on the servers.

## Build it yourself

    byp dev

Tests, inside a panel that has Market: `php tests/unit.php`, `php tests/routes.php`, `php tests/real.php` and `php tests/others.php` (ask the sources, and make servers of their own), `php tests/broken.php` (stops the work in the middle again and again).

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
