# Windrose im Shared-Tarif

Der Shared-Tarif startet den nativen Linux-Server aus dem offiziellen Windrose-Containerimage. Der Node braucht Linux auf AMD64, AVX2 und die Laufzeitbibliothek `libcurl.so.4`, etwa aus `libcurl4` oder `libcurl4t64`. Der Node meldet den Tarif, sobald ein Build für einen vom Agenten geprüften Reflink-Installationspool hinterlegt ist. [Offizielle Anleitung zum dedizierten Server](https://playwindrose.com/dedicated-server-guide)

## Linux-Build hinterlegen

Wähle im offiziellen Repository den Digest des gewünschten AMD64-Images. Das folgende Beispiel verwendet den Digest des geprüften Manifests. Die Nummer hinter `--build-id` ordnet die Builds auf diesem Node aufsteigend. Verwende für jede neue Version eine neue, höhere Zahl. [Offizielles Windrose-Image](https://hub.docker.com/r/windroseserver/windroseserver)

```bash
sudo install -d -m 0700 /var/lib/easywi/depot-staging
sudo bash scripts/export-windrose-game-depot.sh \
  sha256:2ccfe3319d0b4f9637ba08dbefb44f8c64c97309ba1b5e4c152e418ef63755d7 \
  /var/lib/easywi/depot-staging/windrose-1

sudo easywi-agent game-depot register \
  --game windrose \
  --build-id 1 \
  --pool /srv/easywi/gameservers \
  --source /var/lib/easywi/depot-staging/windrose-1
```

Setze bei `--pool` das tatsächliche Installationsverzeichnis des Nodes ein. Das Exportskript benötigt Docker, freien Platz für das Image und Platz für die exportierten Spieldateien. Es kopiert den Spielordner aus einem angelegten Container. Vor der Registrierung entfernt das Skript Spielstände und die Instanzkonfiguration aus der Kopie. Nach erfolgreicher Registrierung kannst du den Exportordner entfernen und den Shared-Tarif in der Windrose-Standardvorlage auswählen.

## Ports und Updates

Jede Instanz erhält ihre reservierte Portnummer für TCP und UDP. Die Adresse für den Direktbeitritt entspricht der Serveradresse mit diesem Port. `R5/ServerDescription.json` und die Spielstände unter `R5/Saved` bleiben der jeweiligen Instanz zugeordnet. [Offizielle Hinweise zu Direktverbindungen](https://playwindrose.com/dedicated-server-guide)

Beende den Server vor Änderungen an `R5/ServerDescription.json`. Das Panel erlaubt das Lesen der Datei auch während der Server läuft. Der Agent schreibt die reservierte Portnummer beim Start nur dann in diese Datei, wenn der Dienst vollständig gestoppt ist und die Datei eine Änderung benötigt.

Bei der Linux-Einzelvorlage mit Wine setzt der Agent den reservierten Spielport ebenfalls für TCP und UDP. Er migriert das ältere Format der Standardvorlage bei gestopptem Server nach `Version: 1` mit `ServerDescription_Persistent`. Vorhandene Server- und Weltkennungen bleiben erhalten. Sichere die Spielstände weiterhin unter `R5/Saved`.

Registriere bei einem neuen Publisher-Image einen Build mit dem neuen Digest und einer höheren Nummer. Der Agent berücksichtigt den bereitgestellten Build bei der nächsten Update-Prüfung. Das Panel meldet den vorbereiteten Build. Speichere das Spiel und beende den Server vor dem Neustart, damit der Agent den Build-Wechsel mit abgeschlossenen Spielständen durchführen kann.
