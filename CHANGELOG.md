# Changelog

Änderungen am Easy-Wi NextGen Panel, Agent und Installer.

## 2026-12-11 · Unveröffentlicht

### Installation und CMS

- Der Webinstaller führt im aktuellen Panel-Design mit hellem und dunklem Modus durch die Ersteinrichtung und setzt beim zuletzt gespeicherten Schritt fort. Alle zehn CMS-Designs lassen sich vor der Auswahl ansehen. Der Assistent richtet auch den reinen Panel-Betrieb und auf Wunsch das Basisverzeichnis für Instanzen ein.
- Der Webinstaller zeigt den laufenden Migrationsschritt und die verstrichene Zeit. Er liest beide Ausgabekanäle parallel, damit volle Ausgabepuffer die Installation nicht blockieren, und verhindert gleichzeitige Migrationsläufe. Im Linux- und Windows-Installer sind die Migrationsschritte im Terminal sichtbar. Die zeitgesteuerten Panel-Aufgaben starten erst nach Abschluss der Ersteinrichtung.
- Eine neue oder noch leere CMS-Startseite zeigt eine Begrüßung und führt zu Anmeldung und Kontakt. Im Hosting-Theme erscheinen veröffentlichte Shop-Produkte, sobald sie vorhanden sind.
- Der öffentliche Changelog verwendet das aktive CMS-Design. Aufschlüsselung nach Datum und eine Versionsübersicht erleichtern das Nachschlagen auch auf kleinen Bildschirmen.

### Benutzerverwaltung und Anmeldung

- Die Benutzerverwaltung zeigt, ob eine E-Mail-Adresse bestätigt, ausstehend oder unbestätigt ist. Superadmins können die Adresse manuell bestätigen. Das Panel protokolliert die Freigabe und macht einen offenen Bestätigungslink ungültig.
- Unter **Webinterface-Einstellungen → Sicherheit → E-Mail-Bestätigung** lassen sich die Bestätigungspflicht für neue Registrierungen und die manuelle Bestätigung separat ein- und ausschalten. Ohne Bestätigungspflicht können sich neu registrierte Nutzer direkt anmelden. Ihre Adresse bleibt als unbestätigt sichtbar.

## 2026-12-03 · Unveröffentlicht

### Gameserver und Shop

- Gameserver werden standardmäßig direkt in ihrem eigenen Installationsordner eingerichtet. Der gemeinsame Depot-Pool wird bei Installation, Neuinstallation und Spielwechsel nur mit ausdrücklich gewähltem Shared Storage genutzt. Bereits eingeplante automatische Einzelinstallationen verwenden beim Abruf durch den Agenten ebenfalls den direkten Installationspfad.
- Die Speicheranzeige zählt bei Reflink-Instanzen auf Btrfs und XFS die exklusiv belegten Dateibereiche. Das Panel prüft das gebuchte Kontingent weiterhin anhand der vollständigen sichtbaren Dateigröße.
- Der Agent prüft bei Startbefehlen mit vorangestellten Umgebungsvariablen die eigentliche Serverdatei. Dadurch kann die Installation von 7 Days to Die mit `LD_LIBRARY_PATH=. exec …` nach dem Download abgeschlossen werden.
- Die Live-Konsole nutzt bei fehlendem Ausgabe-Socket das Systemjournal derselben Instanz. Der Wrapper gibt beim Beenden noch ausstehende Ausgabe weiter. Die Oberfläche puffert während einer Pause und zeigt Verbindungsfehler an.
- 7 Days to Die schreibt auf Linux seine Spiel- und Engine-Ausgabe in die Live-Konsole und in die bisherige `output_log__*.txt`. Der reguläre Start übernimmt die Änderung für bestehende Standardinstallationen mit Einzel- oder Shared-Speicher.
- Neue Gameserver mit bis zu 5 GB installierten Serverdateien verwenden eine Einzelinstallation. Shared Storage ist für geprüfte Standardvorlagen oberhalb der Grenze auswählbar. Bereits gebuchte Shared-Server behalten ihre Installation und den bisherigen Updatepfad.
- Der Shop erklärt, wenn ein vorhandenes Angebot wegen seiner Vorlage oder der für den Spielwechsel freigegebenen Titel nicht mehr als Shared-Tarif bestellbar ist. Gespeicherte Preise und laufende Verträge behalten ihre Werte.
- Factorio und Terraria verwenden bei neuen Einzelinstallationen mit passendem Agenten die offiziellen Linux-Archive. Ihre privaten Spielstände und Einstellungen bleiben beim Update erhalten.
- Die Linux-Standardvorlage von Satisfactory verwendet auch bei Einzelinstallationen die reservierten Ports. Der Agent liest Status und Buildnummer über das native UDP-Protokoll des Spielports. Der zweite reservierte Port bleibt für den zuverlässigen TCP-Verkehr verfügbar.
- Satisfactory startet im Shared-Tarif mit direkt angebundener Spiel-Engine. Der Agent beendet sie für den Build-Wechsel per SIGINT und wertet den bestätigten Hersteller-Exitcode `130` als reguläres Ende. Vorhandene verwaltete Dienste übernehmen die Stop-Regel beim Start aus dem gestoppten Zustand. Mit dem Original-Depot wurde das Wiederladen einer gespeicherten Testwelt nach dem Neustart bestätigt.
- Nach einem unterbrochenen Shared-Build-Wechsel stellt der Agent die letzte bestätigte Version vor dem Start wieder her. Sobald die vorbereitete Version läuft, wartet die Wiederherstellung auf einen Stopp. Ihre Dateien bleiben im geschützten Depot-Verzeichnis für eine spätere Prüfung erhalten.
- Der Agent setzt beim Vorbereiten gemeinsamer Steam-Depots das fehlende Ausführungsrecht für die Startdateien, die das jeweilige Linux-Profil vorgibt. Das behebt auch den am Original-Depot bestätigten Startfehler bei Palworld.
- Valheim lädt im Shared-Tarif vorrangig die aktuelle SteamCMD-Bibliothek. Der Linux-Build `27032955` hat damit eine Testwelt gespeichert und nach dem Neustart mit derselben Weltkennung geladen.
- Valheim übernimmt gespeicherte Startoptionen einschließlich Crossplay schon bei der Erstinstallation. In Valheims PlayFab-Crossplay-Modus bleibt die Verbindungsadresse sichtbar. Die automatische Steam-Abfrage und der Steam-Verbindungslink entfallen. Eigene Abfragen bleiben konfigurierbar.
- Die Linux-Standardvorlage von Palworld verwendet auch bei Einzelinstallationen die reservierten Ports mit `-port=` und `-queryport=` und startet das Hersteller-Skript über `/bin/sh`.
- Die Linux-Standardvorlage von Palworld übernimmt das im Panel gespeicherte Spielerlimit beim Start. Fehlt die private `PalWorldSettings.ini`, legt der Startvorgang sie mit Servername, Beitrittspasswort und Spielerlimit aus dem Panel an. Vorhandene Einstellungen bleiben erhalten.
- Palworld-Shared-Updates werden erst bei gestopptem Server angewendet. Die Benachrichtigung erklärt, wie Spieler die Welt mit `/Save` sichern und den Server mit `/Shutdown` geordnet beenden. Im Live-Test hat der Originalserver den gespeicherten Spielstand nach dem Neustart wieder geladen.
- Palworld kann bei älteren Depots die vorhandene SteamCMD-Bibliothek verwenden. Shared-Updates erneuern die automatisch erzeugte Steamworks-Kopie. Eine manuell ersetzte Bibliothek hält den automatischen Wechsel an.
- Die Linux-Standardvorlagen von Valheim und Palworld fragen zuerst den reservierten Abfrageport ab und nutzen den Spielport als Rückfall. Weitere für Spielwechsel reservierte Ports bleiben aus der automatischen Abfrage ausgeschlossen.
- Die Steam-Statusabfrage setzt mehrteilige Source-Antworten korrekt zusammen. Fehlt die optionale Spielerlisten-Antwort, verwendet das Panel die Spielerzahl der Serverantwort. Wiederholungen verwenden die für das Spiel vorgesehenen Abfrageports.
- Die vollständigen Original-Depots von Valheim und Satisfactory wurden auf Btrfs für jeweils zwei Instanzen per Reflink bereitgestellt. Reflink-Prüfungen bestätigten gemeinsam belegte Datenblöcke und getrennte Schreibzugriffe.
- Neue Squad-Instanzen mit Linux-Standardvorlage reservieren sechs zusammenhängende Portnummern für Spiel, Abfrage, Beacon und RCON. Vorhandene kürzere Reservierungen behalten ihre Zuweisungen. Einzelinstallationen führen das Hersteller-Skript aus dem eigenen Installationsordner über die Shell aus, auch bei mehreren Leerzeichen im Pfad.
- Die Konfiguration der Linux-Standardvorlage von Squad unterstützt die RCON-Einstellungen aus `Rcon.cfg`. Kunden können Passwort, Verbindungslimits und Zeitlimits ändern. Die zugewiesene IP-Adresse und der RCON-Port sind auch im Texteditor geschützt.
- Die Statusabfrage von ARK: Survival Evolved verwendet bei Linux-Standardvorlagen denselben UDP-Port, den das Panel beim Start übergibt. Die bestehenden Portblöcke bleiben reserviert.
- Die Linux-Einzelvorlage von Windrose verwendet den reservierten Spielport für TCP und UDP. Der Agent übernimmt ältere Konfigurationen in das aktuelle JSON-Format. Die Serveridentität und Spielstände bleiben erhalten. Änderungen an verwalteten Einstellungen erfordern einen gestoppten Server.
- Der Linux-Agent kann im Shared-Tarif vorbereitete Steam-Depots für kompatible Vorlagen wiederverwenden. Jede Instanz erhält ihren eigenen Serverbaum am konfigurierten Installationspfad.
- Im Shop können CS2 und acht Source-1-Spiele mit gemeinsam belegten Reflink-Datenblöcken oder einer separaten Vollinstallation angeboten werden. Die Speicherart erscheint beim Bestellen und wird im Vertrag gespeichert. Der Admin sieht die vom Agenten geprüften Reflink-Pfade.
- Gemeinsame Source-1- und CS2-Builds werden zu einer einstellbaren Uhrzeit geprüft. Das Panel meldet einen bereitstehenden Build im Kundenbereich. Der Wechsel erfolgt beim Neustart im Panel oder sofort, wenn der Betreiber das automatische Anwenden aktiviert. Der Agent übernimmt dabei private Konfigurationen, eigene Karten und Add-ons.
- Die tägliche Shared-Storage-Prüfung holt die Prüfung für einen vorübergehend offline gewesenen Node nach, sobald er am selben Tag wieder erreichbar ist. Bereits geprüfte Nodes erhalten keine doppelten Aufträge.
- Das Panel filtert ausstehende Agentenaufträge vor der Auswahl nach Ziel-Node. Update-Prüfungen für einen nicht erreichbaren Node blockieren dadurch keine Aufträge anderer Nodes.
- Agent-Updates haben Vorrang. Shared-Aufträge, die auf fehlende Agent-Fähigkeiten warten, lassen andere Aufträge vor und werden mit der nächsten gemeldeten kompatiblen Konfiguration wieder berücksichtigt.
- Bei verschachtelten Installationspfaden gilt das Ergebnis des spezifischsten geprüften Verzeichnisses. Für separat eingehängte Pools ohne Reflink-Unterstützung blenden Adminbereich und Shop Shared Storage aus.
- Bereits eingeplante Shared-Installationen und Depot-Updates für einen inzwischen ungeeigneten Pfad warten auf einen passenden Heartbeat. Der Agent erkennt bekannte Mount-Grenzen bei neuen Shared-Installationen vor dem Download.
- Die Speicherprüfung unter **Admin → Einstellungen → Gameserver** testet Reflinks und den atomaren Verzeichnistausch am ausgewählten Node-Pfad. Sie zeigt Mount, Dateisystem, erkennbare Datenträger und RAID-Informationen. Eine Anleitung beschreibt die manuelle Einrichtung eines Btrfs-Datenpools und den Umstieg eines geeigneten ext4-Datenvolumes im Rescue-Modus.
- Der Kundenbereich und die Adminübersicht zeigen den bestätigten Prozessstatus auch dann an, wenn die Spielabfrage ausbleibt. Ausstehende und unbeantwortete Abfragen erhalten eigene Hinweise. Der Abnahmetest für Spielabfragen verlangt eine aktuelle positive Spielantwort.
- Die Live-Konsole wartet beim Beenden einer Sitzung einmal auf den Journal-Prozess. Das behebt einen Hänger beim Schließen der Verbindung.
- Factorio und Terraria verwenden im Shared-Tarif mit unveränderter Standardvorlage den Prozessstatus, wenn keine eigene Spielabfrage eingerichtet ist. Eine früher automatisch eingetragene Steam-Abfrage entfällt für diese offiziellen Linux-Archive.
- Shared Storage unterstützt jetzt auch die Linux-Standardvorlagen für Rust, Palworld und Satisfactory. Beim Build-Wechsel bleiben Spielstände, Servereinstellungen und private Mod-Dateien erhalten. Veränderte Steam-Startdateien oder gepatchte Rust-Bibliotheken halten den automatischen Build-Wechsel an. Laufende Satisfactory-Server erhalten vor dem Neustart einen Speicherhinweis.
- Satisfactory und Palworld übernehmen im Shared-Tarif die vom Panel reservierten Ports. Satisfactory nutzt den Spielport für TCP und UDP und einen separaten TCP-Port für zuverlässige Nachrichten.
- Die Linux-Standardvorlagen für Valheim und Project Zomboid unterstützen Shared Storage ebenfalls. Ihre Welten, Einstellungen und Workshop-Dateien bleiben im Instanzverzeichnis. Valheim beendet sich vor dem Build-Wechsel über das vorgesehene Signal. Project Zomboid wechselt den Build nach dem Speichern und Beenden des Servers.
- ARK: Survival Evolved und 7 Days to Die lassen sich mit ihren Linux-Standardvorlagen im Shared-Tarif anbieten. Die Server verwenden die reservierten Ports. Beim Build-Wechsel bleiben Welten, Einstellungen und lokale Mods erhalten. Der Wechsel erfolgt bei vollständig gestopptem Server.
- Für 7 Days to Die übernimmt der Agent neue Standardwerte aus `serverconfig.xml` und behält lokale Anpassungen an weiterhin unterstützten Einstellungen einschließlich `SandboxCode`. Entfernt Steam eine lokal geänderte Einstellung, bleibt der bisherige Build installiert und das Panel meldet den Grund.
- Die Shared-Vorlagen für 7 Days to Die und Project Zomboid übergeben Installationspfade mit Leerzeichen korrekt. Project Zomboid startet mit seiner mitgelieferten Java-Laufzeit und meldet den tatsächlichen Exit-Code an den Dienst.
- Squad und Conan Exiles Enhanced werden mit den nativen Linux-Depots unterstützt. Die Shared-Tarife reservieren die benötigten Folgeports und behalten die privaten Serverdaten beim Build-Wechsel.
- Die Linux-Standardvorlagen für ARK: Survival Evolved und Conan Exiles Enhanced starten die Binaries aus den tatsächlichen Steam-Depotpfaden. Das gilt auch für gespeicherte Standardvorlagen. Der Agent ergänzt bei Bedarf das Ausführungsrecht für den Eigentümer der betroffenen Dateien. Vorhandene Portreservierungen bleiben gültig.
- Factorio, Terraria und FiveM können gemeinsame Builds aus den offiziellen Linux-Downloads verwenden. Der Agent prüft die veröffentlichten Versionen, weist jeder Instanz ihre eigenen Daten und Ports zu und wechselt erst nach dem Beenden des Servers auf den vorbereiteten Build.
- Die Linux-Standardvorlage von FiveM verwendet auch bei Einzelinstallationen die offizielle Build-Empfehlung von Cfx.re. Der Agent lädt das Archiv vollständig herunter, bevor er es im Instanzverzeichnis entpackt.
- Die Linux-Standardvorlage für DayZ verwendet das aktuelle Linux-Binary. Die Korrektur greift auch bei bereits gespeicherten Standardvorlagen.
- Neue Arma-3-Instanzen erhalten den vollständigen Spiel-, Steam-, Sprach- und BattlEye-Portblock. Bestehende Reservierungen behalten ihre Adressen.
- Die Linux-Standardvorlagen für V Rising und Enshrouded verwenden auch bei separater Installation das Windows-Depot mit Wine und Xvfb. Erstinstallation, Update und Neuinstallation verwenden dieselbe Plattform. Enshrouded nutzt den ersten reservierten UDP-Port für Spiel und Abfrage.
- V Rising trägt beim Erstellen einer neuen Host-Konfiguration auch im Einzelbetrieb das gebuchte Spielerlimit ein.
- Neue Einzelinstallationen von Conan Exiles Enhanced reservieren separate UDP-Ports für Spiel, Pinger und Abfrage. Bei bestehenden Zwei-Port-Blöcken behält der Agent die bisherigen Zuweisungen bei.
- Die Linux-Standardvorlage für Windrose lädt im Einzelbetrieb das offizielle Windows-Depot und startet es mit den am Node verfügbaren CPU-Kernen über Wine.
- Panel und API weisen neue Versionssperren für Shared-Storage-Instanzen ab. Frühere Sperren lassen sich gezielt entfernen, damit Updates und Neuinstallationen wieder verfügbar sind.
- Die Linux-Standardvorlage von Half-Life 2: Deathmatch verwendet den Spielport für UDP-Abfragen und TCP-RCON. Der vorhandene Nummernblock bleibt reserviert.
- Die Hytale-Standardvorlage nutzt die Optionen des offiziellen Downloaders, speichert Download-Anmeldedaten im Instanzverzeichnis und reserviert den Spielport für QUIC über UDP.
- V Rising und Enshrouded erhalten Shared-Profile für die offiziellen Windows-Depots auf Linux. Jede Instanz verwendet ihre eigene Wine-Umgebung, reservierte Ports und private Spielstände.
- DayZ, Arma 3, Windrose und Hytale verwenden Shared Storage mit einem auf dem Node registrierten Hersteller-Build. Der Agent prüft das Paket und meldet das Profil für den zugehörigen Reflink-Speicherpool. Der vorhandene Update-Zeitplan erkennt neu registrierte Builds und das Panel meldet sie im Kundenbereich.

### Panel, Rechte und Aktivitäten

- Kunden können Unterkonten mit eigenen Zugangsdaten anlegen, deaktivieren und für einzelne Dienste freischalten. Unterkonten verwalten nur die freigegebenen Funktionen und ihre eigenen Supporttickets. Abrechnung und Mietverträge bleiben beim Hauptkonto.
- Superadmins können einem Shop-Team je Website Lesezugriff oder Bearbeitungsrechte für Produkttexte und Basispreise geben.
- Superadmins können im Adminbereich eigene Berechtigungsgruppen anlegen und mehrere Gruppen je Mitarbeiterkonto zuweisen. Die Gruppen schalten Ticketansicht, Antworten und Notizen, Statusänderungen, Metriken, Aktivitäts- und Auftragsübersichten sowie den Gameserverbestand einzeln frei.
- Fünf weitere Gruppenrechte öffnen die Bestände für Webspaces, Postfächer und Datenbanken sowie die im Panel gespeicherten Gastzuweisungen für KVM und Proxmox. Die Listen sind paginiert und zeigen nur die für das jeweilige Leserecht freigegebenen Felder.
- Drei neue Gruppenrechte öffnen die Bestände für TeamSpeak 3, TeamSpeak 6 und DNS. Die TeamSpeak-Listen zeigen eigenständige Instanzen und virtuelle Server aus dem gespeicherten Bestand. Die DNS-Liste zeigt Zone, Hostname, Typ und TTL.
- Weitere Gruppenrechte geben Mitarbeitern getrennten Lesezugriff auf Shop-Produkte, Bestellungen, Mietverträge und die Rechnungsübersicht. Die Shop-Listen verwenden die aufgerufene Website. Die Rechnungsübersicht zeigt unter anderem Nummer, Fälligkeit, Status sowie Gesamtbetrag und offenen Betrag.
- Agentenbestand, Portpools und Sicherungsläufe lassen sich einzeln zum Lesen freigeben. Die Rechteauswahl ist nach Panelbereichen gegliedert.
- Die Benutzerverwaltung speichert neue Konten und ihre Audit-Einträge gemeinsam. Konto- und Rollenänderungen erfordern einen gültigen CSRF-Token.
- Aktivitätsprotokolle lassen sich nach Zeitraum und Ereignis filtern. Die Adminansicht unterstützt zusätzlich einen Filter nach Akteur. Ereignisse wie gespeicherte Metrikpakete von Agenten erscheinen auf Deutsch und Englisch.
- Superadmins können die Speicherung neuer Aktivitätslogs auf Kundenaktivitäten und Fehler oder auf Fehler beschränken. Sicherheits- und Verwaltungsereignisse bleiben in allen Modi protokolliert.
- Einstellungen für Benachrichtigungen gelten pro Konto und Kategorie. Kunden können E-Mails zu Mietverträgen und Guthaben separat einstellen.
- Die Metrikseite im Adminbereich lädt nur die Daten des geöffneten Reiters.
- Der Panel-Updater prüft alte Cache-Verzeichnisse mit derselben Logik unter PHP 8.4 und 8.5.

### API und Webhooks

- Kunden und Administratoren können benannte API-Zugänge mit einzelnen Rechten, Ablaufdatum und Widerruf anlegen. Kunden können damit den Status ihrer eigenen Gameserver abrufen und deren Start, Stopp oder Neustart anstoßen. Administratoren können Live-Metriken abrufen.
- Neue API-Leserechte öffnen Kunden den Bestand ihrer eigenen Gameserver, Postfächer, Portblöcke und Support-Tickets. Administratoren können Portpools und Portzuweisungen lesen. Listen liefern die Ergebnisse seitenweise, und die neuen Rechte werden je Zugang vergeben.
- Mit einem separaten API-Leserecht können Kunden den Status und Fortschritt der Start-, Stopp- und Neustartaufträge ihrer eigenen Gameserver anhand der Auftrags-ID abfragen.
- Die Kunden-API bietet separate Leserechte für eigene KVM-Server sowie Proxmox-VMs und -Container. Sie lädt Zuweisungen und verfügbare gespeicherte KVM-Bestandsdaten direkt aus dem Panel.
- Eigene Webspaces mit Domains, Datenbanken, Mail-Weiterleitungen, TeamSpeak-Server, Musicbots, Mietverträge und Rechnungen sind mit jeweils passenden API-Leserechten abrufbar. Administratoren können die Statusübersicht der Panel-Aufträge mit einem eigenen Leserecht abrufen.
- Die Dokumentation beschreibt die verfügbaren API-Endpunkte und Berechtigungen. Die gemeinsame API-Fehlerausgabe liefert eine Anfrage- und Korrelations-ID für den Support. Die Live-Metrikabfrage verwendet sie auch bei fehlendem Parameter `agent` und unbekannter Agent-ID.
- Superadmins können signierte HTTPS-Webhooks für erfolgreiche, fehlgeschlagene oder abgebrochene Agentenaufgaben einrichten. Bei Verbindungsfehlern kann der Versand auf weitere geprüfte IPv4- und IPv6-Adressen ausweichen.
- Rollenwechsel machen bestehende API-Schlüssel und Sitzungen ungültig. Ausstehende Webhook-Zustellungen prüfen vor dem Versand, ob ihre Konfiguration noch gültig ist.
- Aktive API-Schlüssel lassen sich beim selben Zugang ersetzen. Rechte und Ablaufdatum bleiben erhalten. Die Übersicht zeigt den letzten Austausch und den Zeitpunkt der letzten erfolgreichen Anfrage.
- Die verwendeten Symfony-Komponenten und Twig wurden auf Versionen mit den aktuellen Sicherheitskorrekturen aktualisiert.

## 2026-12-01 · Unveröffentlicht

### Changelog und Updates

- Das Panel zeigt die gepflegten Änderungen aus dem installierten Paket direkt an. Beschreibungen neuer Releases und die Update-Vorschau übernehmen die Einträge für die jeweilige Version.

### Shop und Gameserver

- Kunden können beim Bestellen im Panel und im öffentlichen Shop das Spiel für die Erstinstallation aus den freigegebenen Vorlagen auswählen. Die Auswahl bleibt bei Anmeldung, Registrierung und Profilergänzung erhalten.
- Der Betreiber kann Gameserver-Tarife mit Nutzungsabrechnung, Vorkasse für 30 Tage oder beiden Optionen anbieten. Bei Vorkasse erstellt das Panel die Rechnung bei der Bestellung. Die Bereitstellung startet nach bestätigter vollständiger Zahlung. Folgerechnungen werden im Voraus erstellt.
- Ein gültiger Gutschein kann die erste Vorkasserechnung vollständig abdecken. Der Server wird nach der Bestellung bereitgestellt und die Folgerechnung verwendet den regulären Tarifpreis.
- Bei der Erstellung von Vorkasserechnungen und Rechnungen nach Nutzung wird verfügbares Guthaben automatisch angerechnet. Offene Restbeträge bleiben über die angebotenen Zahlungsarten zahlbar.

### Sitzungen und Anmeldung

- Das Panel entfernt die Browser-Sitzungsdatei beim Abmelden und beim Erkennen einer abgelaufenen Anmeldung. Der Scheduler prüft den Sitzungsordner alle 15 Minuten anhand der eingestellten Inaktivitätsfrist.
- Die Sprachwahl verwendet das Sprachcookie und das Kundenprofil. Seitenbesuche erzeugen dadurch weniger PHP-Sitzungsdateien.

### Linux-Agent

- Der Agent meldet geeignete Installationsdateien nach erfolgreicher Installation, Neuinstallation oder einem Spielwechsel zur Freigabe aus dem Linux-Dateicache.

## 2026-11-29 · Unveröffentlicht

### Kunden-Shop

- Der Shop im Kundenbereich hat einen eigenen Katalog mit Produktdetails und Vertragsabschluss im Panel-Layout. Er ist auch ohne öffentliches CMS und vor der ersten Bestellung erreichbar.

### Gameserver im Kundenbereich

- Die Gameserver-Übersicht zeigt Spieladresse, Spielerzahl, Karte und Speicherbelegung in responsiven Karten. Hell- und Dunkelmodus verwenden die vorhandenen Panel-Farben.
- Die Suche findet Gameserver nach Name, Spiel, Adresse oder Server-ID. Statusfilter und Zähler folgen dem bestätigten Prozesszustand. Start, Stopp und Neustart sind in jeder Karte erreichbar. Ausgewählte oder alle laufenden Gameserver lassen sich gesammelt neu starten.
- Übersicht und Detailansicht unterscheiden Online, Offline, LAN-Modus und Abgestürzt. Während einer laufenden Abfrage bleibt der zuletzt bestätigte Status sichtbar. Das Panel verwirft verspätete Ergebnisse von Abfragen, die vor einem Start oder Stopp eingereiht wurden.
- Die Speicherbelegung in der Gameserver-Übersicht lädt den gespeicherten Messwert einmal pro Minute und beim manuellen Aktualisieren. Der Scheduler plant die Messungen anhand aktueller Agenten-Heartbeats ein, auch bei hoher Auslastung des Agenten.

- Im Shop-Produkt und im Admin-Editor eines Gameservers lassen sich kompatible Spiele freigeben. Der Kunde kann anschließend zwischen diesen Spielen wechseln. Nach ausdrücklicher Bestätigung wird das gewählte Spiel neu installiert. Beim erfolgreichen Wechsel werden die Dateien, Spielstände, Einstellungen und Plugins des bisherigen Spiels gelöscht. Die Umstellung benötigt ein aktualisiertes Panel und einen aktualisierten Linux-Agenten.

- Für freigegebene Spiele mit unterschiedlichen Portanforderungen reserviert das Panel bei der Bestellung einen gemeinsamen Block für das Spiel mit dem größten Bedarf. CS2 und CS:GO Legacy können denselben Vertrag nutzen. Der Agent erhält jeweils die Ports des aktiven Spiels. Bei bestehenden Gameservern kann der Admin den Block beim Freigeben weiterer Spiele um die freien, direkt folgenden Ports erweitern.

### Aufgaben und Logs

- Aufgaben und ihre Logs werden im Kundenbereich dem jeweiligen Gameserver zugeordnet. In der Admin-Ansicht erscheinen auch die laufenden Fortschrittsmeldungen. Fehlgeschlagene Jobs behalten ihre Fehlerdetails im Modus „Nur Fehler“.

### CS2 und Plugin-Updates

- CounterStrikeSharp verwendet das versionierte Linux-Archiv mit .NET-Runtime aus dem aktuellen GitHub-Release.
- CS2 verwendet den MetaMod-2.0-Zweig. Der Agent trägt MetaMod in `game/csgo/gameinfo.gi` ein und stellt den Eintrag nach einem Steam-Update bei installierter MetaMod wieder her.
- Der Plugin-Bereich zeigt installierte und verfügbare Versionen. Kunden können Updates manuell starten oder automatische Updates für gestoppte Gameserver aktivieren.

### Linux-Agent

- Der Agent ermittelt Stopps und Abstürze anhand des systemd-Dienstzustands. Bei unterstützten Source-Servern erkennt er den LAN-Modus anhand der Startkonfiguration. Diese Statusmeldungen stehen nach dem Update von Panel und Linux-Agent zur Verfügung.
- Linux-Agenten messen bestehende Gameserver unter `/home` auch dann am gespeicherten Installationspfad, wenn inzwischen ein anderer Basisordner konfiguriert ist.

## 2026-11-26 · v1.0.0-dev.20261126.2

### Gameserver

- Eine Neuinstallation übernimmt die gewählte Spielversion für diesen Vorgang. Die vorübergehende Versionssperre bleibt anschließend nicht dauerhaft aktiv.

### CI und Releases

- Der manuell gepflegte Changelog wird für Panel- und Agent-Releases als Datei bereitgestellt. Die Release-Beschreibung übernimmt die Einträge zur jeweiligen Version.
- Panel, Installer und Agent-Pakete werden zusammen mit Manifesten und Prüfsummen vorbereitet.

## 2026-11-26 · Unveröffentlicht

### Gameserver

- Installation und Start verwenden den für die Instanz gespeicherten Installationspfad. Pfade mit Leerzeichen werden an SteamCMD und systemd korrekt übergeben.
- Source-1- und Source-2-Server übernehmen ihre Startparameter auch bei der Installation. Leere Workshop-Angaben blockieren den Installationsjob nicht mehr.
- Der zentrale Scheduler aktualisiert die Festplattenauslastung der Gameserver und ordnet die Messergebnisse der richtigen Instanz zu.

### Agent und Proxmox

- Der Agent verwendet eine gegen GO-2026-6278 abgesicherte WebSocket-Bibliothek.
- Die Proxmox-Aktionsprüfungen wurden so umgebaut, dass Psalm sie mit weniger Analyseaufwand verarbeiten kann.

### CI und Releases

- Der Changelog wird manuell in dieser Datei gepflegt. Die CI prüft die datierten Abschnitte und ermittelt den Veröffentlichungsstatus auf GitHub.
- Panel, Installer, Agent-Pakete, Manifeste und Prüfsummen werden in einem gemeinsamen Release-Entwurf gesammelt. Der Workflow veröffentlicht ihn nach erfolgreichem Upload.

## 2026-11-23 · Unveröffentlicht

### KVM und Proxmox

- Unterbrochene Neuinstallationen können an gespeicherten Zwischenschritten fortgesetzt werden. Der Ablauf erkennt unter anderem bereits entfernte oder importierte Systemdisks.
- Proxmox speichert das initiale Root-Passwort vor der Bestätigung im Gast und prüft die Passwortübergabe, bevor die VM als fertig bereitgestellt gilt.
- Abgelaufene Zugangsdaten zur einmaligen Passwortübergabe werden bei der geplanten Bereinigung entfernt.

## 2026-11-22 · Unveröffentlicht

### Updates und Agent

- Panel und Agent prüfen neuere Versionen im jeweils eingestellten Release-Kanal.
- Das Linux-Agent-Update erhält die Ausführungsrechte der Agent-Datei, die auch von Gameserver-Diensten verwendet wird.

### Kundenbereich und CMS

- Kunden können ihre Gameserver gesammelt neu starten.
- Das öffentliche Kontaktformular schützt Einsendungen mit einer CAPTCHA-Prüfung und weiteren Spam-Schutzmaßnahmen.

## 2026-11-21 · Unveröffentlicht

### Kundenbereich und Shop

- Mietverträge sind direkt im Kundenbereich erreichbar.
- Der Shop übernimmt die im Produkt hinterlegten Gameserver-Slots. Neue Kunden können ihre für die Bestellung nötigen Daten bei der Registrierung erfassen.
- Nach dem Erstellen eines Tickets erscheint eine Bestätigung und der Kunde gelangt zur Ticketübersicht. Fehler beim Antworten im Adminbereich wurden behoben.

### Virtualisierung

- Aktivierte KVM- und Proxmox-Module erscheinen wieder in der Navigation.
- Kunden können VM-Zugangsdaten abrufen, das Root-Passwort ändern und nach Bestätigung eine Neuinstallation starten. VM-Backups können im Kundenbereich wiederhergestellt werden.

## 2026-11-20 · Unveröffentlicht

### Gameserver

- Source-Server laden ihre `server.cfg` beim Start. Fehlt sie, kann das Panel sie beim Speichern der Konfiguration anlegen.
- Starten, Stoppen und Neustarten bleiben im Kundenbereich auf der Gameserver-Ansicht.
- Der Agent verwendet für Spielabfragen eine geeignete Adresse statt eines Hostnamens, der auf `127.0.1.1` auflöst.
- Bei 7 Days to Die verwaltet das Panel Spiel-, Dashboard- und Telnet-Port. Die ausführliche Unity-Speicherdiagnose wird aus der Live-Konsole ausgefiltert.

### Panel-Updates

- Der Updater kann Release-Archive mit langen Dateipfaden entpacken.
