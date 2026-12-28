# Changelog

## 1.3.1

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours

## 1.3.0

- Before a change you see by name which plugins and mods fit the new version, which have a newer file that fits, which have none and which nobody knows. One switch brings them along, another switches off those without a fitting file. Going back brings the old ones again. Needs Market 1.3.0
- A change can take itself back when the server does not start with it. The page says what the console said. It stays as it is when a person has done something meanwhile
- More software: Pufferfish, Leaves, Spigot, Sponge, Youer, Arclight, BungeeCord, PocketMine-MP and PowerNukkitX
- A Java server can become a PowerNukkitX server for Bedrock and back again, with its world, plugins and settings put aside in between
- Your own server software: administrators add a name, addresses, checksums and the Java it needs
- A clean start: plugins and mods, or the settings in the main folder, are put aside first and come back with the way back
- The Java image can be chosen by hand, with a warning when it does not suit
- A line when a newer build is out, and a mark in the menu from a look once a day
- Unfinished builds are hidden until you ask for them, and a long list of software has a search
- An install script that ends without a server file no longer counts as done: everything is put back
- A server that hangs after a crash while it starts is noticed too
- The box to tick before an older version or the licence can be seen well on dark looks
- At the bottom of the page stands whose work this is

## 1.2.0

- Bedrock Dedicated Server: see which release runs and change to another one, the newest, the preview or any older one by its number
- Worlds, settings, allowlist, permissions, your add-ons and the modules allowed for scripts stay. The world is copied before another release opens it, and going back brings both
- Newer Bedrock releases are told the public address of the server, so that players do not get the inner one of the container
- Mojang's licence is asked for before the download of a Bedrock server. Only a person can agree to it
- A Java server that is still loading is told to stop again until it hears. Before, a change begun right after the start could end with "did not stop"
- A change that fails while the node is away is put back as soon as the node answers again. Before, it could end with the world still under its other name and say that all was as before. If it really cannot be put back, the page says where the whole world is
- The world is never put back or renamed while the server runs. When somebody starts the server in the middle of a change, it is stopped first, and what was played is kept in a folder of its own
- After a restart of the panel a change goes on within minutes. Before, one that was copying a world could stand still for half an hour
- Deleting a kept world warns whenever the way back still needs it, also after a way back
- Addresses of sources are checked as they are written before anybody looks them up

## 1.1.0

- Other extensions can ask for a change of software, with the rights of the person checked here. Market uses it for modpacks that need Fabric, Quilt, NeoForge or Forge
- The Nether and the End of an older Paper come along to Vanilla, Fabric, Quilt, NeoForge and Forge. Before, both began anew. The old folders stay as they are
- From Paper to Quilt: the libraries of the old software go aside first. Before, Quilt's installer could not place its own and the server did not start
- The page shows the worlds that changes have put aside, how large they are, and deletes the ones you no longer want
- The page asks the database much less on panels with many eggs
- Nothing runs every minute any more where no change is waiting
- While another extension is in the middle of such work, nobody else changes the software of that server
- The game version of a world is read from the world itself, so a world of a newer version is never opened by an older one, also when the server file says something else
- NeoForge and Forge are also recognised when their egg only makes a link to the start file, which the node does not read
- A server that was never started has no world yet, so nothing warns of one that is too new when another extension asks
- Pages of the panel answer sooner on slower computers: the look of our dialogs no longer makes the browser work out the whole page again after every small change, also while no dialog is open

## 1.0.4

- Every page of the panel starts faster: the addresses of Versions are only read when somebody asks for them
- The settings stand in the language of the reader on the page Byteprint, in all seven languages

## 1.0.3

- Right after a start or a stop the summary says what the server does now. Before, the panel's memory of up to 20 seconds counted, so the right to stop it was not asked for and the server stayed off afterwards
- A change from Paper to Vanilla, Fabric, Quilt, NeoForge or Forge (Minecraft 26.1 and newer) takes the world along. Before, the server stopped again right after the start. The world as it was stays in its own folder, and going back brings it back unchanged
- A change to Paper keeps a copy of the world first, because Paper rearranges it
- When the disk has no room for that copy, the summary says so before anything happens, with the numbers
- The finished change says that the kept world takes space and that you can delete it
- Where the Nether and the End cannot come along (older Paper), the summary says so and offers a new world
- A new proxy listens on the port of your server. A change to Velocity left it on its own port 25565, where nobody could join. In a config file that is already there only the port is changed, and going back gives the old port back
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
- A server that is suspended at the very moment its installation begins stays suspended

## 1.0.2

- The warning before an older version also says that config files of the newer version may be reported as errors.
- With Plans: open per game and egg; limits for the software and for unfinished versions and builds.
- Who may only look sees what runs and what was changed, not the choices
- Every error says what happened and whom to ask
- Cancelling says so, and also counts during the last step before the files are swapped
- A server without a file has a link to the next step; when no backup is possible, the summary says why
- Simpler words: no "egg" outside the pages of the owner, one name for unknown software, no numbers of tickets in the news of a build
- A changed setting reaches the queue without restarting it

## 1.0.1

- Fabric: its starter is compared with the one Fabric publishes a checksum for, and the summary says so. An answer that sends on is never saved as a file
- No page waits while a jar is read; the queue does that
- A right that is taken away in the middle ends a change, as long as nothing is swapped
- The summary says when the panel allows no further backup for some minutes, instead of failing after the server was stopped
- The history says when not everything could be put back
- The node is no longer asked for folders that are not there
- Right plurals in every language, Chinese words load, Arabic dialogs run from right to left, quiet text is easier to read

## 1.0.0

First version.

- Paper, Purpur, Folia, Vanilla, Fabric, Mohist, Velocity and Waterfall; Quilt, NeoForge and Forge through an egg with their installer
- A summary before every change: Java, worlds, add-ons, backup, missing rights
- One way back, kept until the next change, and a history
