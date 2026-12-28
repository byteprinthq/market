# Changelog

## 1.3.1

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours

## 1.3.0

- Something new can take itself back when the server does not start with it. The page says what the console said. It stays as it is when a person has done something meanwhile
- Mods that only players need are named before the install and left out, alone and inside packs. Tick one to install it all the same. Next to the marks on Modrinth this uses the public list Bad Mod Tags, which can be switched off
- Several resource packs become one: collect them, put them in order, and the panel hands the result to the players with its SHA-1
- A mod for other software can bring it along, as one change with one way back. Needs Versions
- Collect several projects and install them in one go. Mark several installed ones to switch, install again or remove them
- Filter mods by game version and loader also where the server runs other software, and show those only players need when you ask
- A running change can be stopped as long as nothing on the server was swapped
- A modpack can begin clean: the mods and settings of before are put aside first
- Versions can ask Market which plugins and mods fit a new version, and have them brought along
- The page and its dialogs read from right to left in Arabic also without a theme that turns the panel
- A change that has just ended is no longer shown twice under Changes
- Packs could no longer be read when the panel's scheduler, which often runs as root, had made the folder for them first. Folders left behind that way are repaired by themselves
- Boxes to tick can be seen well on dark looks
- At the bottom of the page stands whose work this is

## 1.2.0

- Crossplay: people with the Bedrock Edition join a Java server. Geyser and Floodgate are set up in one press on Paper, Purpur, Folia, Spigot, Velocity, Waterfall, BungeeCord, Fabric and NeoForge, with checksums, on a port of the server
- The page shows the address to give to players and asks the port whether it answers. Update, move to another port, and take it off again with everything it brought
- A Geyser somebody has put there by hand is taken over with its settings
- Add-ons for Bedrock Dedicated Server: upload behaviour and resource packs, see what is in them first, switch them on and off for each world, order them, remove them
- Texture packs can be made required and Beta APIs switched on for a world
- With Plans: crossplay and add-ons for Bedrock are kinds of their own. Somebody who has saved a list of kinds before ticks them once
- A server that is still loading is told to stop again until it hears
- Crossplay taken off leaves settings of Geyser you have changed yourself since then. Taking that back also works when somebody else has the port by now: everything else returns, and the page asks for another port

## 1.1.2

- A change that brings the panel's worker down is not begun again and again: it stops, says so, and waits for you
- A file list in a pack that no real pack needs is refused before it can use up the memory of the panel
- A pack that takes long to download gets its own time for reading, so it no longer fails for being slow
- Taking a pack back while its server runs no longer gives up after a few seconds when the first start had failed
- Two entries of a CurseForge pack with the same file name count as one

## 1.1.1

- A modpack that also lists pictures or shaders only players need is read again. Reading such a pack never ended and stopped the queue of the panel over and over
- A pack that gives up while it starts, but never ends by itself, is called that after a minute. Market used to wait 25 minutes and then said it was installed

## 1.1.0

- Modpacks, mods, plugins, data packs and resource packs can be looked through on every Minecraft server. What the software cannot load is no longer left out: one sentence says what it needs
- A modpack for other software brings that software along, with the extension Versions: one summary, a backup, the change, the files, and the first start watched until the server is up. One press takes everything back
- The world goes into the pack as a copy, with its Nether and its End
- Mods that only players need are left out of a pack also when the pack itself calls them required. One such mod keeps a whole server from starting
- The page stays when a pack has brought the server to another egg, so that you can always take it back
- Before a pack is installed you read how long it takes, and an administrator finds the way to a missing egg with one press
- Taking back a whole pack asks first and says what happens to the world
- After a change that started the server itself, no restart is asked for any more
- Under Changes you see the folders that were put aside whole, how large they are, and can delete the ones you no longer want
- After a change of the software on the page Versions, Market knows the new one at once
- A world of a newer game version is never opened by an older one. You get a new world and the old one is kept
- Before a pack is installed, its needs for memory, space and Java are compared with what the server has
- Update a modpack to a newer version and keep what you changed, added or removed
- Remove a modpack with the files it added, and go back to the software before if you like
- Choose the version of a pack, filter packs by game version and loader, sort by followers, and see which mods are in a pack
- Modpacks from CurseForge with a key of your own. Files whose makers do not let others hand them out are listed with links
- Plugins for Folia are found on Hangar, and Mohist servers get plugins and mods
- Data packs for any world of the server
- When you remove a plugin its settings stay, unless you choose to remove them too
- A small number in the menu shows how many newer versions there are. The owner can switch the daily look off
- Test versions of a project can be shown or hidden
- The largest file is 256 MB unless you set another limit. With 100 MB the best known modpacks were refused, because one of their mods is larger
- In Arabic, dialogs and choices start from the right
- Pages of the panel answer sooner on slower computers: the look of our dialogs no longer makes the browser work out the whole page again after every small change, also while no dialog is open

## 1.0.5

- The page stands at once: what the server is, the filters and the first list come in one answer instead of four that waited for each other
- What a source said before is shown right away and renewed behind it; a source that takes long no longer holds up the page
- All pictures of a list are asked for in one go, made small once, and from then on given out by the web server without starting the panel
- The words of the page are part of it and no longer asked for
- The page is fetched while the pointer rests on its place in the menu, and whoever comes back sees the last list at once

## 1.0.4

- Every page of the panel starts faster: the addresses of Market are only read when somebody asks for them
- The settings stand in the language of the reader on the page Byteprint, in all seven languages

## 1.0.3

- Clicks in other extensions no longer use up the number of requests allowed here

## 1.0.2

- Refusals from the server are in the language of the person, not always in English

## 1.0.1

- After a change back from Fabric, Market no longer takes the server for a Fabric one. Where the extension Versions is installed, what the server file is counts, not folders left behind

## 1.0.0

- With Plans: open per game and egg; limits for kinds, sources and file size.
- Plugins, mods, modpacks, data packs and resource packs from Modrinth, Hangar, SpigotMC, uMod, Thunderstore and CurseForge
- Updates, switching off, removing, and taking changes back
- Going back to an older version says so and warns; the list of changes says why something cannot be taken back; a restart asks first
- A file is only fetched by the node from its last address, after every step of the way was checked; looking at the page changes nothing
- Plural forms in every language, dates with the month in words, right to left on phones
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
