# Changelog

Änderungen am Easy-Wi NextGen Panel, Agent und Installer.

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
