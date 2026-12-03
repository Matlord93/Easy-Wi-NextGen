# Gemeinsamer Gameserver-Speicher

## Linux-Depotcache und Shop-Tarife

Neue Linux-Agenten können unveränderte öffentliche SteamCMD-Vorlagen und ausgewählte offizielle Linux-Archive aus einem Host-Cache installieren. Spiele liegen weiterhin im gebuchten Installationsverzeichnis. Der Agent speichert eine geprüfte Basis pro Quelle, Plattform und Build-ID unter `.easywi-game-builds` im Installationspool. SteamCMD verwendet einen eigenen unprivilegierten Systemaccount. Minecraft verwendet seine Einzelinstallation.

Neue Angebote und Installationen nutzen den gemeinsamen Speicher nur für geprüfte Standardvorlagen mit **mehr als 5 GB** installierten Serverdateien. Ein GB entspricht 1.000.000.000 Bytes. Maßgeblich sind die entpackten Dateien einer frischen Installation für die vorgesehene Plattform. Spielstände, Mods, Karten und das gebuchte Speicherlimit zählen bei dieser Einstufung separat. Der Modus **Automatisch** verwendet bei bis zu 5 GB oder bei ungeklärter Größe die Einzelinstallation.

- Die Linux-Basis von Counter-Strike: Source, Half-Life 2: Deathmatch, Day of Defeat: Source, Palworld, Satisfactory, Valheim, Conan Exiles Enhanced, Factorio, Terraria und FiveM liegt unter der Grenze. Das gilt auch für das Windows-Depot von V Rising unter Wine.
- CS2, CS:GO Legacy, Garry’s Mod, Team Fortress 2, Left 4 Dead, Left 4 Dead 2, Rust, Project Zomboid, ARK: Survival Evolved, 7 Days to Die, Squad, Enshrouded, DayZ und Arma 3 bleiben mit passendem Agenten und Speicherpool für neue Shared-Installationen verfügbar.
- Für Hytale und Windrose fehlt eine verifizierte Größe des vorgesehenen Hersteller-Builds. Neue Instanzen verwenden bis zur Klärung die Einzelinstallation.

Die Einstufung verwendet die am 3. Dezember 2026 geprüften Steam-Depots und offiziellen Linux-Archive. Bereits gebuchte Shared-Instanzen können mit ihren bisherigen Profilen weiter starten, aktualisieren und neu installieren. Für ein nicht mehr bestellbares Shared-Angebot kannst du im Adminbereich den Speichermodus oder die freigegebenen Wechselspiele anpassen. [Factorio-Downloads](https://www.factorio.com/download) [Terraria-Downloads](https://terraria.org/) [FiveM-Downloads](https://docs.fivem.net/docs/server-download/?branch=recommended&os=linux&platform=legacy)

Für einen Shop-Tarif mit **Shared Storage** prüft Easy-Wi, ob der Installationspfad Reflinks und einen sicheren, atomaren Verzeichnistausch unterstützt. Der Agent meldet bestätigte Verzeichnisse im Adminbereich des Nodes. Dazu prüft er das standardmäßige Gameserver-Verzeichnis (`EASYWI_INSTANCE_BASE_DIR`, standardmäßig `/home`) und die vorhandenen Datei-Basisverzeichnisse aus der Agent-Konfiguration. Der Installationspool muss dem Agenten gehören und vor fremden Schreibzugriffen geschützt sein. Für die Zuweisung eines neuen Pfads muss der Agent ihn in diesen Einstellungen kennen.

Separat eingehängte Installationspools gehören ebenfalls in die Datei-Basisverzeichnisse. Wenn mehrere geprüfte Pfade übereinstimmen, gilt das Ergebnis des spezifischsten Pfads. Depot und Instanz müssen im selben Mount liegen. Der Agent prüft bei der Installation die tatsächliche Dateisystemunterstützung und erkennt Mount-Grenzen vor dem Depot-Download, wenn der Kernel Mount-IDs liefert.

Unter **Admin → Einstellungen → Gameserver** kannst du den Installationspool prüfen. Die Anleitung beschreibt die Datenträgerzuordnung bei RAID und KVM, einen separaten Datenpool und die Offline-Konvertierung eines ext4-Datenvolumes. [Speicherprüfung und Rescue-Anleitung](gameserver-storage-rescue.md)

Die Shared-Profile unterstützen die unveränderten Linux-Installationsvorlagen für CS2, CS:GO Legacy, Counter-Strike: Source, Garry’s Mod, Team Fortress 2, Half-Life 2: Deathmatch, Left 4 Dead, Left 4 Dead 2 und Day of Defeat: Source unter Beachtung der Größengrenze für neue Instanzen. Für Source 1 muss der Agent zusätzlich das entsprechende Update-Profil melden. Bei Left 4 Dead 2 lädt er die Windows- und Linux-Depots in dieser Reihenfolge und prüft anschließend den nativen Linux-Startpfad.

Half-Life 2: Deathmatch startet mit dem 32-Bit-Linux-Programm aus dem Steam-Depot. Auf x86-64 braucht der Node einen Kernel mit 32-Bit-Unterstützung sowie die 32-Bit-Bibliotheken der Gameserver-Rolle. Das gilt auch für Container, da sie den Kernel des Hosts verwenden.

Die Linux-Standardvorlage verwendet den Spielport für Steam-Abfragen über UDP und RCON über TCP. Die bisherigen zusätzlichen Nummern bleiben reserviert. Der Agent startet das Spiel mit `-port` und schreibt die Abfrage- und RCON-Portnummer nicht als separate Konsolenvariablen in den Startbefehl.

Für **Rust, Palworld, Satisfactory, Valheim, Project Zomboid, ARK: Survival Evolved, 7 Days to Die, Squad, Conan Exiles Enhanced, Factorio, Terraria und FiveM** prüft das Panel auch den unveränderten Startbefehl der Linux-Standardvorlage. Der Agent muss das passende Update-Profil sowie einen geprüften Installationspfad melden. Factorio und FiveM benötigen auf dem Node `xz` zur Dekompression ihrer offiziellen Linux-Archive.

| Spiel | Private Daten beim Build-Wechsel |
|---|---|
| Rust | Spielstände, Spielerdaten und Konfiguration unter `server/` sowie private Dateien für Oxide und Carbon. Lokale Änderungen an geschützten Steam-Bibliotheken halten den Build-Wechsel an. Der bisherige Build lässt sich weiter neu starten. |
| Palworld | Spielstände, Einstellungen und Backups unter `Pal/Saved/`. Die mitgelieferte `DefaultPalWorldSettings.ini` folgt dem Steam-Build. |
| Satisfactory | Welten, Blueprints und gespeicherte Serveridentität unter `.config/Epic/FactoryGame/Saved/` sowie `FactoryGame/Saved/` und `FactoryGame/Mods/`. Der Dienst verwendet das Installationsverzeichnis als `HOME`. |
| Valheim | Welten, Sicherungen und Zugriffslisten unter `.config/unity3d/IronGate/Valheim/`. Der Agent setzt den Speicherpfad explizit und wartet auf eine erfolgreiche Beendigung mit SIGINT, bevor er einen laufenden Server aktualisiert. |
| Project Zomboid | Datenbanken, Welten, Konfiguration und Sicherungen unter `Zomboid/`. Lokale Mods und Steam-Workshop-Daten bleiben ebenfalls in der Instanz. |
| ARK: Survival Evolved | Welten, Spielerprofile, Stammesdaten und Einstellungen unter `ShooterGame/Saved/`. Installierte Mods unter `ShooterGame/Content/Mods/` und Steam-Workshop-Daten unter `steamapps/workshop/` bleiben ebenfalls in der Instanz. |
| 7 Days to Die | Welten, Spielstände und Berechtigungen unter `.local/share/7DaysToDie/` sowie eigene Mods unter `Mods/`. Der Agent übernimmt neue Standardwerte aus `serverconfig.xml` und überträgt lokal angepasste Werte für weiterhin vorhandene Einstellungen. |
| Squad | Serverkonfiguration einschließlich der eigenen Serverlizenz, lokale Daten unter `SquadGame/Saved/` und Workshop-Inhalte. |
| Conan Exiles Enhanced | Welten, Datenbanken, Konfigurationen und Sicherungen unter `ConanSandbox/Saved/` sowie lokale Mods und Workshop-Inhalte. |
| Factorio | Spielstände, Mods und Servereinstellungen im Instanzverzeichnis. Die veröffentlichte Prüfsumme des Linux-Headless-Archivs wird verifiziert. |
| Terraria | Welten und Serverkonfiguration im Instanzverzeichnis. Die Instanz nutzt ihren reservierten TCP-Spielport. |
| FiveM | Private Serverkonfiguration mit eigenem Lizenzschlüssel, Ressourcen, txAdmin-Daten und Laufzeitdaten. Der Spielport wird über TCP und UDP angeboten. |

Bei dafür freigegebenen Vorlagen kann der Modus **Automatisch** auf eine normale Kopie aus dem Cache ausweichen. Diese spart den erneuten Download und belegt Speicher pro Instanz. Ein ausdrücklich gebuchter Shared-Tarif erfordert für die vollständige Basis Reflinks. Bei **Separater Vollinstallation** lädt jede Instanz ihre eigenen Dateien. Factorio und Terraria beziehen sie mit einem passenden Agenten aus den offiziellen Linux-Archiven. Je Speicherart lässt sich im Shop ein eigener Tarifpreis hinterlegen.

Unter **Admin → Einstellungen → Gameserver** stehen die tägliche Prüfuhrzeit in UTC und der Modus für sofortige Updates. War ein Node zur Prüfuhrzeit offline, holt der Scheduler seine Prüfung beim nächsten Lauf mit aktuellem Heartbeat am selben UTC-Tag nach. Standardmäßig wechseln die Server beim nächsten Neustart im Panel auf den vorbereiteten Build. Eigene Konfigurationen, Karten, Workshop-Dateien und Plugins bleiben bei der Instanz. Der Agent prüft den gestarteten Dienst und kann zum bisherigen Baum zurückwechseln.

Für eine Spielabfrage auf dem Test-Node kann der Betreiber im Panel-Verzeichnis `php bin/console gameserver:query-smoke --instances=123 --json` mit der ID der Testinstanz ausführen. Meldet der Befehl `QUERY_PENDING`, den Agenten das Ergebnis liefern lassen und den Befehl erneut ausführen. Bei `QUERY_UNSUPPORTED` ist für die Instanz keine unterstützte Netzwerkabfrage eingerichtet. Der Prozessstatus steht weiterhin im Panel.

Nach einem unterbrochenen Verzeichnistausch stellt der Agent vor dem Start die letzte bestätigte Version wieder her. Läuft die noch unbestätigte Version bereits, speichere und stoppe sie zuerst. Die Dateien der unbestätigten Version bleiben unterhalb von `.easywi-game-builds/builds/` im geschützten Verzeichnis `.swap-*` erhalten. Der Agent protokolliert den Pfad für eine spätere Prüfung.

Shared-Storage-Instanzen folgen den für ihren Pool verifizierten Builds. Das Panel und die API weisen neue Versionssperren für diese Instanzen ab. Bereits gespeicherte Sperren lassen sich in den Instanzeinstellungen entfernen.

Die depotweite Automatik wendet Satisfactory-Updates an, wenn der Server gestoppt ist. Bei einem laufenden Server bittet die Benachrichtigung darum, im Spiel zu speichern und anschließend im Panel neu zu starten. Ein im Zeitplan ausgelöster Neustart verwendet weiterhin den installierten Build.

Für Satisfactory im Shared-Tarif sendet der Agent das Stoppsignal `SIGINT` direkt über den Konsolendienst an die Spiel-Engine. systemd zählt den vom Hersteller beim geordneten Beenden verwendeten Exitcode `130` als reguläres Ende. Bestehende Standarddienste übernehmen die Stop-Regel beim nächsten Panel-Start aus dem gestoppten Zustand. Speichere die Welt vor einem geplanten Stopp im Spiel oder über `SaveGame`. [Satisfactory Server-API](https://satisfactory-server-sdk.noahjahn.dev/DedicatedServerAPIDocs.html#shutdown)

Die Linux-Standardvorlage von Satisfactory verwendet den reservierten Spielport für TCP und UDP. Der zweite reservierte Port dient über TCP der zuverlässigen Nachrichtenübertragung. Der aktuelle Agent fragt Status und Buildnummer per UDP am Spielport ab. Die Spielerzahl bleibt unbekannt, da das Protokoll sie nicht meldet. [Satisfactory Server-API](https://satisfactory-server-sdk.noahjahn.dev/DedicatedServerAPIDocs.html#lightweight-query-api)

Die Linux-Standardvorlage von Palworld übergibt den Spielport mit `-port=` und den zweiten reservierten Port mit `-queryport=`. Das Panel prüft zuerst den Abfrageport und versucht bei Bedarf den Spielport. Der Agent ergänzt beim Vorbereiten eines neuen Steam-Depots fehlende Ausführungsrechte für die im Spielprofil vorgesehenen Startdateien. [Palworld-Startparameter](https://docs.palworldgame.com/settings-and-operation/arguments/)

Die Linux-Standardvorlage übergibt das im Panel gespeicherte Spielerlimit mit `-players=`. Fehlt `Pal/Saved/Config/LinuxServer/PalWorldSettings.ini`, legt sie die Datei mit Servername, Beitrittspasswort und Spielerlimit an. Weitere Spielwerte folgen den Hersteller-Standards und lassen sich in der Spielkonfiguration ergänzen. Vorhandene Konfigurationen bleiben beim Start erhalten. [Palworld-Konfiguration](https://docs.palworldgame.com/settings-and-operation/configuration/)

Palworld verwendet vorrangig `linux64/steamclient.so` aus dem Herstellerpaket. Ältere Installationen können die von SteamCMD bereitgestellte Bibliothek unter `.steam/sdk64` verwenden. Der Agent lässt die automatisch erzeugte Kopie beim Build-Wechsel neu anlegen. Eine lokal ersetzte Laufzeitbibliothek hält den Wechsel an. [Offizielles Palworld-Containerprojekt](https://github.com/pocketpairjp/palworld-dedicated-server-docker)

Palworld übernimmt einen bereitstehenden Shared-Build bei vollständig gestopptem Server. Melde dich im Spiel mit `/AdminPassword` als Administrator an, speichere die Welt mit `/Save` und beende den Server mit `/Shutdown`. Wähle danach im Panel **Neustart**. Die beiden Beendigungssignale SIGTERM und SIGINT lösten im Live-Test keine zusätzliche Speicherung aus. [Palworld-Serverbefehle](https://docs.palworldgame.com/settings-and-operation/commands/)

Valheim nutzt seinen reservierten UDP-Spielport und den Folgeport. Mit dem Steam-Backend prüft das Panel bei der Linux-Standardvorlage zuerst den Folgeport und versucht bei Bedarf den Spielport. Mit Crossplay verwendet das Spiel PlayFab. Kunden verbinden sich über die Suche im Spiel, den Beitrittscode oder die öffentliche Adresse. Das Panel zeigt weiterhin Adresse und Prozessstatus. [Valheim-Serverhandbuch](https://www.valheimgame.com/support/a-guide-to-dedicated-servers/)

Project Zomboid übernimmt beide reservierten UDP-Ports mit `-port` und `-udpport`. Beim ersten Start erzeugt der Agent für Valheim und Project Zomboid bei Bedarf ein eigenes Passwort. Über SFTP findet der Besitzer es im versteckten Ordner `.easywi-credentials/` im Installationsverzeichnis. Die Dateien heißen `valheim-password` und `zomboid-admin-password`.

Project Zomboid wendet einen bereitstehenden Build bei vollständig gestopptem Server an. Ist der Server aktiv, fordert die Benachrichtigung zum Speichern mit `save` und zum Beenden mit `quit` über die Serverkonsole auf. Anschließend startet der Kunde ihn über **Neustart** im Panel.

Valheim benötigt die Linux-Laufzeitpakete der Gameserver-Rolle. Der Agent meldet das Profil erst, wenn er die passenden Bibliotheken und eine kompatible glibc erkennt. Im Shared-Tarif bevorzugt der Server die von SteamCMD bereitgestellte Bibliothek unter `.steam/sdk64` für `SteamGameServer015`.

ARK startet aus `ShooterGame/Binaries/Linux/`. Es verwendet den reservierten UDP-Spielport, den darauf folgenden UDP-Peer-Port und den reservierten UDP-Abfrageport. Der TCP-RCON-Port hat dieselbe Nummer wie der UDP-Peer-Port. Erzeugt der Agent beim ersten Start ein Adminpasswort, steht es für den Besitzer per SFTP in `.easywi-credentials/ark-admin-password`.

Die Linux-Standardvorlagen für ARK und Conan Exiles Enhanced verwenden auch bei separater Installation den nativen Startpfad aus dem offiziellen Steam-Depot. Die Laufzeit erkennt ältere gespeicherte Standardbefehle und verwendet weiterhin die bestehenden Portreservierungen.

Bei ARK folgt die Statusabfrage den Startparametern. Im Shared-Tarif verwendet sie `Spielport + 2`, bei der Linux-Einzelvorlage `Spielport + 1`.

Für neue Einzelinstallationen von Conan Exiles Enhanced reserviert das Panel drei aufeinanderfolgende UDP-Portnummern. Der Pinger verwendet `Spielport + 1`, die Abfrage `Spielport + 2`. Bestehende Zwei-Port-Blöcke behalten ihre Zuweisungen. Für einen getrennten Pinger brauchen diese Instanzen einen zugewiesenen Block mit mindestens drei Portnummern. [Funcom-Portübersicht](https://www.conanexiles.com/dedicated-servers/)

Für 7 Days to Die legt der Agent die reservierten Spiel-, Webdashboard- und Telnet-Ports in `serverconfig.xml` fest. Das Startskript legt `.local/share/7DaysToDie/` im Instanzverzeichnis als Datenpfad fest. Für den Build-Wechsel muss die Konfiguration die Eigenschaft `SandboxCode` enthalten und den vorgegebenen Speicherpfad verwenden. Falls der neue Steam-Build eine lokal geänderte Einstellung entfernt, bleibt der bisherige Build installiert. Für ältere Spielregeln beschreibt der Hersteller die Übernahme aus V2.6 mit einem Sandbox-Code. [Hinweise des Herstellers zur Konfigurationsmigration](https://support.7daystodie.com/hc/en-us/articles/50318172509972-V3-0-Dead-Hot-Summer-Release-Note)

Die Linux-Standardvorlage von 7 Days to Die überträgt die Spiel- und Engine-Ausgabe an die Live-Konsole. Dieselbe Ausgabe wird im Instanzverzeichnis in `output_log__*.txt` gespeichert. Nach einem Panel- und Agent-Update übernimmt der reguläre Start oder Neustart den neuen Startbefehl. Wenn einem älteren Wrapper der Ausgabe-Socket fehlt, liefert der Agent über denselben authentifizierten WebSocket das systemd-Journal der Instanz.

ARK und 7 Days to Die wenden einen bereitstehenden Build nur bei vollständig gestopptem Server an. Bei ARK speichert der Kunde die Welt per RCON mit `SaveWorld` und beendet den Server anschließend mit `DoExit`. Bei 7 Days to Die verwendet er dafür `saveworld` und `shutdown` in der Serverkonsole. Danach kann er den Server über **Neustart** im Panel mit dem vorbereiteten Build starten. [ARK-Konsolenbefehle](https://ark.wiki.gg/wiki/Console_Commands) [7 Days to Die-Konsolenbefehle](https://7daystodie.wiki.gg/wiki/Console_Commands)

Squad, Conan Exiles Enhanced, Factorio, Terraria und FiveM übernehmen vorbereitete Builds ebenfalls erst bei vollständig gestopptem Server. Squad benötigt eine eigene Serverlizenz für eine Listung im primären Serverbrowser. FiveM benötigt einen gültigen Schlüssel je Instanz. Für gewerbliches FiveM-Hosting gelten die Anbieterbedingungen von Cfx.re. [Squad-Serverlizenz](https://www.joinsquad.com/server-licensing-and-administration-policies) [FiveM-Serverdokumentation](https://docs.fivem.net/docs/server-manual/setting-up-a-server/)

Neue Squad-Instanzen mit Linux-Standardvorlage erhalten sechs zusammenhängende Portnummern. Bei Spielport `G` nutzt das Spiel `G` und `G+1`. Die Abfrage nutzt `G+2` und `G+3`, RCON `G+4` und Beacon `G+5`. Bestehende kürzere Blöcke behalten ihre Zuweisungen. Den neuen Plan verwendet eine Linux-Standardinstanz beim nächsten Start, sobald ihr ein ausreichend großer Block zugewiesen ist. [Squad-Portübersicht](https://squad.fandom.com/wiki/Server_Installation)

Unter **Konfiguration → RCON-Fernverwaltung** können Kunden bei der Linux-Standardvorlage das Passwort sowie Verbindungs- und Zeitlimits setzen. Ein leeres Passwort deaktiviert RCON. Squad verwendet den vom Panel beim Start übergebenen RCON-Port. Die IP-Adresse und der Port in `Rcon.cfg` sind auch im Texteditor geschützt.

FiveM bezieht im Shared-Tarif und bei separater Installation mit der Linux-Standardvorlage den empfohlenen Linux-Build aus dem offiziellen Downloadangebot. Der Kunde hinterlegt den eigenen Lizenzschlüssel unter **Konfiguration → Sicherheit** in `server.cfg`. Über die Serverkonsole beendet `quit` den Server kontrolliert. [Empfohlener FiveM-Download](https://docs.fivem.net/docs/server-download/?branch=recommended&os=linux&platform=legacy) [FiveM-Serverbefehle](https://docs.fivem.net/docs/server-manual/server-commands/)

### Wine-Profile und registrierte Hersteller-Builds

| Spiel | Bereitstellung im Shared-Tarif |
| --- | --- |
| V Rising | Der Agent lädt die vollständige Windows-Serveranwendung über SteamCMD, einschließlich des von Steam deklarierten Steamworks-Depots 1004. Wine, Xvfb und xauth müssen verfügbar sein. Spiel, Abfrage und RCON verwenden reservierte Ports. `save-data/` bleibt bei der Instanz. |
| Enshrouded | Der Agent lädt das offizielle Windows-Depot über Steam. Wine, Xvfb und xauth müssen verfügbar sein. Der reservierte UDP-Port wird in `enshrouded_server.json` für Spiel und Abfrage hinterlegt. |
| DayZ und Arma 3 | Der Betreiber registriert die mit einem berechtigten Steam-Konto bezogenen Linux-Serverdateien und das passende Steam-App-Manifest im Zielpool. |
| Windrose | Der Betreiber registriert den nativen Linux-Server aus dem offiziellen OCI-Image. Für den Start benötigt der Node eine AVX2-fähige CPU und `libcurl.so.4`. [Windrose-Import](windrose-shared-storage.md) |
| Hytale | Der Betreiber registriert die offiziellen Serverdateien. Java 25 und eine eigene Serverfreigabe pro Instanz sind erforderlich. |

Die Wine-Profile prüfen öffentliche Steam-Builds automatisch. Der Agent erstellt beim Build-Wechsel den Wine-Prefix der Instanz neu und übernimmt ihre Spielstände und Einstellungen. Die vier registrierten Profile erkennen neue Builds, sobald der Betreiber sie im Zielpool veröffentlicht hat. Für beide Wege gilt die Prüfuhrzeit aus dem Adminbereich. Automatische Aktivierung setzt einen gestoppten Server voraus.

Die Linux-Standardvorlage von Enshrouded verwendet auch im Einzelbetrieb das offizielle Windows-Depot und Wine. Aktualisiere dafür Panel und Agent gemeinsam. Bestehende Zwei-Port-Reservierungen bleiben bestehen. Die Instanz schreibt die erste reservierte UDP-Portnummer als `queryPort` in `enshrouded_server.json`. Enshrouded verwendet sie für Spiel und Abfrage. [Herstellerkonfiguration](https://enshrouded.zendesk.com/hc/en-us/articles/16055441447709-Dedicated-Server-Configuration)

Die Linux-Einzelvorlage für Windrose installiert und aktualisiert das Windows-Depot über SteamCMD. Wine startet mit der CPU-Zuweisung des Nodes. Der reservierte Spielport gilt für TCP und UDP. Die zweite reservierte Portnummer bleibt zugewiesen. Die V-Rising-Einzelvorlage übernimmt beim Anlegen von `ServerHostSettings.json` das gebuchte Spielerlimit. [Windrose-Ports und Konfiguration](windrose-shared-storage.md#ports-und-updates)

Für DayZ und Arma 3 verwende einen frischen Download des offiziellen Linux-Servers und seine Datei `steamapps/appmanifest_223350.acf` beziehungsweise `steamapps/appmanifest_233780.acf`. Kopiere die Serverdateien in ein root-eigenes Staging-Verzeichnis. Das Verzeichnis muss reguläre Dateien enthalten und frei von Steam-Anmeldedaten, privaten Serverprofilen und Spielständen sein. Verwende die Build-ID aus dem App-Manifest.

```bash
sudo easywi-agent game-depot register --game dayz --build-id "$steam_build_id" \
  --pool /srv/easywi/gameservers --source /srv/operator/dayz-release
```

Wähle für Arma 3 `--game arma3`. Der Agent meldet den Build für den angegebenen Reflink-Pool im nächsten Heartbeat. Hinterlege den Pool in den Installationsverzeichnissen des Nodes. Die Registrierung übernimmt nur höhere Build-IDs oder bestätigt einen bereits geprüften Build. Bereits installierte Server behalten bis zum regulären Update ihren bisherigen Stand.

Neue Arma-3-Server erhalten fünf aufeinanderfolgende UDP-Portnummern. Bestehende Zwei-Port-Reservierungen behalten ihre Adressen. Für die zusätzlichen Ports brauchen sie eine neue Zuweisung. Die V-Rising-Standardvorlage verwendet im Einzelbetrieb Wine und Xvfb mit dem Windows-Depot. [Bohemia-Dokumentation zu Arma-3-Serverports](https://community.bistudio.com/wiki/Arma_3:_Dedicated_Server)

Hytale verwendet im Einzelbetrieb Java 25 und den reservierten UDP-Spielport für QUIC. Beim ersten Download muss der Betreiber den Gerätecode mit einem berechtigten Hytale-Konto freigeben. Der Downloader legt seine Zugangsdaten im jeweiligen Instanzverzeichnis ab. Bestehende TCP-Freigaben müssen auf UDP umgestellt werden. [Hytale-Serverhandbuch](https://support.hytale.com/hc/en-us/articles/45326769420827-Hytale-Server-Manual)

Für Hytale Shared Storage lädt der Betreiber das offizielle `release`-Paket mit seinem berechtigten Konto in ein separates Arbeitsverzeichnis. Kopiere `Assets.zip`, `Server/HytaleServer.jar` sowie optional `Server/HytaleServer.aot` und `Server/Licenses/` in das Verzeichnis für die Registrierung. In diesem Verzeichnis liegen ausschließlich die Herstellerdateien. Ein offizieller neuer Build erhält eine höhere numerische ID.

```bash
sudo easywi-agent game-depot register --game hytale --build-id 2026120201 \
  --pool /srv/easywi/gameservers --source /srv/operator/hytale-release
```

Der Agent meldet das Profil, sobald ein geprüfter Build und Java 25 verfügbar sind. Der Server startet im instanzeigenen Verzeichnis `Server/` am reservierten QUIC-Port. Die Gameserver-Konsole führt mit `/auth login device` und `/auth persistence Encrypted` durch die Freigabe und lokale Speicherung der Spielserver-Anmeldung. Welten, Mods und die Anmeldung bleiben beim Build-Wechsel erhalten. Der Betreiber veröffentlicht weitere offizielle Builds auf dem Node. Easy-Wi übernimmt sie nach dem Stoppen des Servers. [Hytale-Serverhandbuch](https://support.hytale.com/hc/en-us/articles/45326769420827-Hytale-Server-Manual) · [Hytale-Authentifizierung für Anbieter](https://support.hytale.com/hc/en-us/articles/45328341414043-Server-Provider-Authentication-Guide)

Die Speicheranzeige einer Reflink-Instanz meldet auf Btrfs und XFS die exklusiv zugeordneten Dateibereiche. Der Agent liest dafür die Zuordnung der Bereiche über FIEMAP, ebenso wie `btrfs filesystem du`. Dateisystemmetadaten, Kompression und RAID-Redundanz wirken sich separat auf die Belegung des gesamten Pools aus. Benötigt der Agent noch eine gültige Messung, zeigt das Panel den Speicherwert als unbekannt an.

Die Speicherquote zählt die sichtbaren Dateien im Instanzbaum. Die Anzeige nennt das gebuchte Kontingent separat. Für die Belegung des gesamten Pools prüfe `df -h` am Installationspfad. Weitere Build-Versionen und private Änderungen können zusätzliche Blöcke belegen.

### Abnahme am 3. Dezember 2026

- Auf OverlayFS installierte der Agent Factorio 2.1.25 und Terraria 1.4.6.2 separat aus den offiziellen Linux-Archiven, ohne Depotcache. Die Originalserver liefen als Instanzbenutzer am reservierten UDP- bzw. TCP-Port. Nach geordnetem Beenden waren Spielstand und Einstellungen beim erneuten Einspielen desselben Builds bytegleich. Die Dienstverwaltung wurde im Netz ohne Außenverbindung simuliert.
- Der vollständige Satisfactory-Linux-Build 27064768 startete unter Debian 13 mit den aus dem Panel-Payload gerenderten Ports. Über den Spielport meldete der Agent die Buildnummer 523335 sowohl ohne geladene Welt (`Idle`) als auch nach dem Start einer neuen Testwelt (`Playing`). Der TCP-Port für zuverlässige Nachrichten war erreichbar. Die Umgebung hatte keine öffentliche Netzverbindung.
- Der direkte Satisfactory-Start desselben Hersteller-Builds meldete im isolierten Test erneut `Idle` und öffnete die beiden TCP-Ports. SIGINT an den Agent-Wrapper erreichte die Engine. Sie räumte ihre Ressourcen auf und gab nach 295 ms den Exitcode `130` zurück.
- Im Satisfactory-Test mit Original-Engine und Original-Spielinhalten lud der zweite Prozess den unveränderten Autosave derselben Welt. Die lokale HTTPS-API bestätigte die aktive Sitzung und der Agent meldete `Playing`. Ein anschließend über `SaveGame` angeforderter Spielstand lag als Datei im privaten Instanzverzeichnis. Für diesen Test wurden ausschließlich separate Debug-Symbole aus der lokalen Depotkopie entfernt.
- Der vollständige Valheim-Linux-Build 27032955 startete mit der aktuellen SteamCMD-Bibliothek, belegte den zweiten reservierten UDP-Port und speicherte die private Testwelt beim Beenden mit SIGINT. Der zweite Prozess lud Speicherstand 1 und schrieb beim geordneten Stopp Speicherstand 2. Die Prüfsummen aller vier Speicherdateien, die Weltkennung und das generierte Passwort blieben gleich. A2S blieb im isolierten Netz ohne Antwort. Der Spielbeitritt steht noch aus. [Öffentliche Steam-App-Metadaten](https://api.steamcmd.net/v1/info/896660)
- Valheim initialisierte Steam auch in einem privaten Testnetz mit ausgehendem Netzwerkzugriff. Die Verbindung zum Steam-Backend kam innerhalb des Testzeitraums nicht zustande. Der Folgeport war gebunden. Die A2S-Abfragen blieben ohne Antwort.
- Der vollständige Palworld-Linux-Build 25247047 startete mit der aus dem Panel erzeugten Konfiguration und belegte beide reservierten UDP-Ports. Das originale Startskript kopierte die geprüfte Steamworks-Bibliothek bytegleich. Die offizielle REST-API bestätigte das Speichern und geordnete Beenden. Nach dem Neustart las der Spielprozess dieselbe `Level.sav`, behielt die Weltkennung und meldete das im Panel eingestellte Limit von 19 Spielern. A2S blieb im privaten Testnetz auf beiden Ports ohne Antwort.
- Der Btrfs-Test installierte das vollständige Valheim-Linux-Depot mit 987 SHA-1-geprüften Originaldateien in zwei getrennten Instanzen. Beide Installationen meldeten `reflink`. FIEMAP bestätigte die gemeinsame Belegung anhand von `resources.assets`. Der Schreibtest bestätigte die Trennung beider Instanzen und des Depots.
- Für Satisfactory wurden alle 1.177 Dateien des Linux-Builds 27064768 anhand des Steam-Manifests geprüft. Der Agent stellte das vollständige Depot per Reflink für zwei Instanzen bereit. FIEMAP bestätigte gemeinsam belegte Datenblöcke im 535 MB großen UCAS-Archiv und im 35 MB großen PAK-Archiv. Ein Schreibzugriff änderte nur die eigene Instanz. Das Btrfs-Testabbild belegte für Depot, beide Instanzen und Metadaten zusammen rund 2,87 GB.
- Der Linux-Build 26005357 von Squad startete mit 420 verifizierten Originaldateien die Karte `Sumari_AAS_v1`. Der Spielport und der Abfrageport waren per UDP gebunden. Nach erfolgreicher Anmeldung antwortete `ListPlayers` über den reservierten TCP-RCON-Port. Die Abnahme aller Karten und eines Spielbeitritts erfordert das vollständige Depot.
- Terraria 1.4.5.6 erzeugte mit der aus dem Panel gerenderten Linux-Startkonfiguration eine Welt und speicherte sie beim Beenden. Terraria 1.4.6.1 lud dieselbe prüfsummenverifizierte Welt mit der privaten Konfiguration und acht Spielerplätzen. Eine TCP-Verbindung zum reservierten Spielport und das erneute Speichern waren erfolgreich.
- Der Agent bezog Terraria 1.4.6.2 über den offiziellen Linux-Download, prüfte die Kompatibilität und verwendete den vorbereiteten Build beim zweiten Zugriff aus dem Cache. Der Originalserver lud den in 1.4.6.1 gespeicherten Spielstand. Die TCP-Verbindung am reservierten Port und das erneute Speichern waren erfolgreich.
- Auf einem isolierten Btrfs-Testsystem installierte der Agent Terraria 1.4.6.1 per Reflink und wechselte nach dem Stopp atomar auf 1.4.6.2. Nach einem unterbrochenen Versuch stellte der Agent den alten Baum wieder her. Beim erfolgreichen Wechsel blieben Welt und private Konfiguration prüfsummengleich. Der Originalserver akzeptierte eine lokale TCP-Verbindung, speicherte die Welt und der Agent bestätigte den abgeschlossenen Build-Wechsel. Der Dienststatus wurde im Test simuliert.
- Für eine FiveM-Einzelinstallation ermittelte der Agent den empfohlenen Linux-Build 38435 und entpackte das offizielle Archiv im vorgesehenen Instanzpfad. Der Start erreichte die Lizenzprüfung. Die weitere Abnahme erfordert einen gültigen Schlüssel.
- Auf einem isolierten Debian-13-Node meldete der Agent die geprüften Pfade auf OverlayFS und tmpfs als ungeeignet für Shared Storage. Zwei automatische Installationen mit nachgebildeten CS2-Dateien erhielten unabhängige Kopien. Ein erzwungener Shared-Auftrag wurde vor dem Kopieren abgewiesen. Der Test verwendete einen simulierten systemd-Reload.
- Im nativen Dateisystemtest blieb ein ext4-Mount unter einem Btrfs-Pfad ungeeignet für Shared Storage. Ein separat eingehängter Btrfs-Pfad konnte selbst Reflinks erstellen. Für eine Instanz auf einem anderen Mount als ihrem Depotcache brach der Agent vor dem Download ab, auch wenn beide Mounts zur selben Btrfs-Partition gehörten.
- Ein rund 370 MB großer, anhand der Valve-Manifeste geprüfter Ausschnitt des aktuellen CS2-Depots bestätigte den Start der nativen Engine und die Initialisierung der Konsole unter Ubuntu 24.04. Die MetaMod-Korrektur verarbeitete die originale `gameinfo.gi` ohne doppelten Eintrag. Der Kartenstart und Spielbeitritt erfordern die vollständigen Inhalte von rund 70 GB.
- Half-Life 2: Deathmatch lud mit dem vollständigen Steam-Build 24600426 unter i386-Emulation die Spielmodule, führte `server.cfg` aus und meldete den zugewiesenen Spielport. Die Steam-LAN-Initialisierung brach im emulierten Test ab. Die Prüfung von A2S und RCON steht auf einem Node mit nativer 32-Bit-Unterstützung aus.
- Auf einem isolierten Debian-13-Node mit systemd installierte der Agent Factorio 2.1.24 zweimal per Btrfs-Reflink. FIEMAP zeigte gemeinsam belegte Datenblöcke bei getrennten Benutzern und Inodes. Ein bereitstehendes Update wartete auf den Stopp. Nach einem ausgelösten systemd-Startfehler stellte der Agent den alten Build, den Spielstand und die Einstellungen wieder her. Beim erneuten Versuch startete Factorio 2.1.25 am selben reservierten UDP-Port, lud den gespeicherten Spielstand und speicherte ihn beim Beenden. Die zweite Instanz blieb auf 2.1.24. Die native Prüfung lief im LAN-Modus.

### Abnahme am 2. Dezember 2026

- Auf Btrfs und XFS bestätigte FIEMAP, dass der Publisher-Build und zwei Instanzen mit separaten Dateirechten dieselben physischen Datenblöcke nutzen. Der Test verwendete nachgebildete CS2-Dateien und einen simulierten Dienst. Beim atomaren Build-Wechsel blieben private Konfiguration und Add-ons erhalten. Ein ausgelöster Startfehler führte zum Rollback.
- Auf Btrfs und XFS wechselte der Agent von Factorio 2.1.24 auf 2.1.25 mit den geprüften Headless-Archiven des Herstellers. Die Instanz übernahm den vorhandenen Spielstand und die private Konfiguration. Beide Spielversionen starteten am reservierten Port und speicherten die Welt beim Beenden. Der systemd-Status wurde im Test simuliert.
- V Rising 1.1.15.0 lud unter Debian 13 mit Wine 10 und Xvfb eine Welt, übernahm die gebuchten 24 Slots und belegte die reservierten UDP-Ports. Mit ausdrücklich aktiviertem RCON wurde ein falsches Passwort abgelehnt und `version` am reservierten TCP-Port beantwortet. Die Steam-Abfrage blieb im isolierten Testnetz mit aktivierter Steam-Liste in beiden LAN-Modi ohne Antwort. Zum Start wurden die Dateien des Steamworks-Depots 1004 benötigt. [Steam-App-Metadaten](https://api.steamcmd.net/v1/info/1829350)
- Der offizielle Hytale-Launcher 0.7.7 akzeptierte unter Java 25 die vom Panel erzeugten Startparameter für den reservierten Port, Authentifizierung und den Pfad zum Asset-Archiv. Der Launcher meldete QUIC als Standard und beendete sich nach der Ausgabe der Hilfe. Weltstart und Anmeldung stehen noch aus. [Offizielles Server-Artefakt](https://maven.hytale.com/release/com/hypixel/hytale/Server/0.7.7/Server-0.7.7.jar.sha1)
- Die originale Konfiguration von 7 Days to Die aus Steam-Build 26310339 wurde mit allen 68 Eigenschaften eingelesen. Der Agent setzte Spiel-, Webdashboard- und Telnet-Port aus den Reservierungen und übernahm sie beim simulierten Wechsel auf geänderte Standardwerte.
- Die originalen Linux-Bibliotheken von Conan Exiles Enhanced wurden unter Debian 12 und 13 sowie Ubuntu 24.04 und 26.04 erfolgreich aufgelöst. Der vollständige Linux-Build 27042000 lud unter Debian 13 die Welt, legte seine private Datenbank an und öffnete den reservierten UDP-Spielport. Beim weiteren Weltaufbau beendete das Speicherlimit den Test. Pinger und Steam-Abfrage stehen noch aus.
- Der native Windrose-Server erreichte unter Debian 13 die Engine-Initialisierung. Für den Weltstart und den Porttest fehlen die vollständigen Spielinhalte.
- Die vollständigen Linux-Depots von Half-Life 2: Deathmatch (Steam-Build 24600426) wurden auf Btrfs für zwei getrennte Instanzen installiert. FIEMAP bestätigte die gemeinsame Belegung des Kartenarchivs. Der Serverprozess übernahm 12 Slots, las `server.cfg` und öffnete den Spielport in der isolierten VM für UDP und TCP. Die A2S-Antwort und eine authentifizierte RCON-Sitzung stehen noch aus.

## Ältere Installationen mit `shared_paths`

Der Agent verarbeitet weiterhin `shared_paths` und `template_id` in Aufträgen für ältere Symlink-Installationen. Das Panel behält bei einer Neuinstallation den gespeicherten Modus der Instanz bei.

## Format der Symlink-Vorlage

```yaml
shared_paths:
  - source: "maps"
    target: "maps"
    mode: "symlink"
    readonly: true
```

- `source`: Pfad innerhalb des zentralen Template-Shared-Ordners.
- `target`: Pfad innerhalb der Serverinstanz.
- `mode`: aktuell `symlink`.
- `readonly`: muss aktuell `true` sein. Das Feld ist weiterhin ein Policy-Flag und erzwingt **keine** OS-Dateirechte.

## Verzeichnisstruktur

- Shared root: `$EASYWI_INSTANCE_BASE_DIR/shared/<template-id>/`
- Instance root: `$EASYWI_INSTANCE_BASE_DIR/<instance-user>/`

## Sicherheitsregeln

Der Agent blockiert:
- Pfade mit `..` oder absoluten Escape-Pfaden.
- sensible Bereiche (`config`, `logs`, `saves/worlds`, `db/sqlite`, `cache/tmp`, `banlist`, `whitelist`, `permissions`, `token`, `secret`, `rcon`, …).

Zusätzlich:
- existierende nicht-leere Zielpfade werden **nicht überschrieben**, sondern atomar per Rename in `*.instance-backup.<timestamp>` gesichert.
- bestehende korrekte Symlinks bleiben unverändert.

## Migration bestehender Instanzen

1. Shared-Ordner pro Template vorbereiten.
2. Große, immutable Assets einmalig in den Shared-Ordner verschieben/kopieren.
3. `instance.reinstall` mit `template_id` und `shared_paths` ausführen.
4. Validieren, dass Instanzpfade als Symlink auf Shared zeigen.

## Payload-Beispiele

`instance.create`:

```json
{
  "type": "instance.create",
  "payload": {
    "template_id": "minecraft_vanilla_all",
    "shared_paths": [
      { "source": "libraries", "target": "libraries", "mode": "symlink", "readonly": true }
    ]
  }
}
```

Das Panel lädt `shared_paths` serverseitig aus dem Template. Das Feld `use_shared_storage` kennzeichnet frühere Symlink-Aufträge.

`instance.reinstall`:

```json
{
  "type": "instance.reinstall",
  "payload": {
    "template_id": "minecraft_vanilla_all",
    "shared_paths": [
      { "source": "libraries", "target": "libraries", "mode": "symlink", "readonly": true }
    ],
    "backup_old": "true"
  }
}
```

## Hinweise zur manuellen Migration

- Vorher Dienst stoppen und Backup der Instanz erstellen.
- Große immutable Asset-Ordner in `$EASYWI_INSTANCE_BASE_DIR/shared/<template-id>/` zentral ablegen.
- Reinstall/Create mit `shared_paths` ausführen.
- Danach prüfen: `readlink -f <instance-path>/<target>` muss auf den Shared-Pfad zeigen.

Das Flag `shared_storage_enabled` speichert den bestehenden Symlink-Modus.

## Erwartetes Verhalten bei Speichergröße

- Shared Storage teilt **nur** die in `shared_paths` definierten Zielordner (typisch immutable Assets wie `libraries`, `maps`, `mods` je nach Template).
- Konfiguration, Saves/World-Daten, Logs, Caches und Backups bleiben weiterhin instanzlokal und können die gemeldete Größe deutlich hoch halten.
- Bei Migration per Reinstall werden bestehende lokale Zielordner vor dem Verlinken als `*.instance-backup.<timestamp>` umbenannt; diese Backups zählen ebenfalls zur Instanzgröße, bis sie bewusst gelöscht werden.
- Deshalb ist es normal, dass die Instanz nach Aktivierung nicht sofort „klein“ wirkt, obwohl Shared Storage technisch genutzt wird.
- Verifizieren sollte man über Symlinks statt über die Gesamtgröße: `readlink -f <instance-path>/<target>` muss auf `$EASYWI_INSTANCE_BASE_DIR/shared/<template-id>/<source>` zeigen.

## Troubleshooting

- `template_id is required when shared_paths are configured`: Payload ohne Template-ID.
- `shared path ... is blocked because it appears sensitive`: Pfad verletzt Sicherheits-Policy.
- Symlink-Fehler unter Windows: Agent benötigt OS-Rechte für Symlink/Junction-Erstellung.
