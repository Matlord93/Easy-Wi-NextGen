# Gameserver-Speicher prüfen und umziehen

## Installationspfad und Datenträger ermitteln

Öffne **Admin → Einstellungen → Gameserver → Speicherprüfung**. Wähle den Node und den für Gameserver konfigurierten Basispfad. Die Prüfung erstellt und entfernt kleine Testdateien am ausgewählten Pfad. Sie prüft Reflinks und den atomaren Verzeichnistausch, den Shared Storage für Build-Wechsel benötigt. Installierte Spiele, Partitionen und Mount-Konfiguration bleiben dabei unberührt.

Die Quelle und der Mountpoint im Ergebnis gehören zum ausgewählten Pfad. Ein Pfad auf dem Root-Dateisystem kann also `/` als Mountpoint melden. Ein anderer vorhandener Mount oder eine andere Platte auf demselben Node sagt nichts über diesen Pfad aus. Ermittle die Zuordnung vor einer Änderung auch in der Shell.

```bash
POOL=/srv/easywi/instances
findmnt --target "$POOL" --output TARGET,SOURCE,FSTYPE,OPTIONS
lsblk --output NAME,PATH,TYPE,PKNAME,SIZE,FSTYPE,UUID,MOUNTPOINTS,MODEL,SERIAL
cat /proc/mdstat
systemd-detect-virt --vm
```

Passe `POOL` an den tatsächlichen Pfad an. Bei einem Blockgerät zeigt `lsblk -s -o NAME,PATH,TYPE,FSTYPE,SIZE /dev/GERAET` die Eltern des Geräts. Die Quelle kann ein RAID-Verbund, ein LVM-Volume oder ein geöffnetes LUKS-Gerät sein. Arbeite immer mit dem Gerät, das das Dateisystem trägt.

Ein manueller Reflink-Test lässt sich mit kleinen Dateien im gewählten Pool ausführen. Die Shell meldet einen Fehler, wenn `cp` keine Reflinks erstellen kann. Für den atomaren Verzeichnistausch verwende die Panel-Prüfung.

```bash
(
    set -e
    probe=$(mktemp -d -- "$POOL/.easywi-reflink-check.XXXXXXXX")
    trap 'rm -f -- "$probe/source" "$probe/clone"; rmdir -- "$probe"' EXIT
    printf 'Easy-Wi Reflink-Test\n' > "$probe/source"
    cp --reflink=always -- "$probe/source" "$probe/clone"
    cmp -- "$probe/source" "$probe/clone"
)
```

| Befund | Nächster Schritt |
| --- | --- |
| Btrfs oder XFS mit erfolgreichem Test | Wähle diesen Pool im Panel. Instanz und Depotcache müssen innerhalb desselben Mounts liegen. |
| Btrfs oder XFS mit Fehler | Prüfe die gemeldete Ursache. Ein schreibgeschützter Mount, fehlende Schreibrechte, Platzmangel oder eine Mount-Grenze können den Test verhindern. Bei XFS kannst du mit `xfs_info "$POOL"` zusätzlich `reflink=1` prüfen. |
| ext4 oder XFS ohne Reflink | Lege einen Reflink-fähigen Datenpool an. Für ein geeignetes, separates ext4-Datenvolume gibt es zusätzlich die Offline-Konvertierung weiter unten. |
| Linux-Software-RAID (`md`) | Prüfe `/proc/mdstat` und `mdadm --detail /dev/mdX` mit dem ermittelten RAID-Gerät. Verwende den assemblierten Verbund oder das darauf liegende LVM- beziehungsweise LUKS-Volume. Einzelne Mitglieder gehören weiterhin zum RAID. |
| Btrfs mit mehreren Geräten | Prüfe die Mitglieder mit `btrfs filesystem show "$POOL"` und die getrennten Profile für Daten und Metadaten mit `btrfs filesystem usage "$POOL"`. Der in `findmnt` angezeigte Gerätename kann nur eines der Mitglieder sein. |
| Hardware-RAID oder unklarer Controller | Ein RAID-Controller kann dem Betriebssystem nur sein logisches Laufwerk zeigen. Gleiche Modell, Größe und Kennung mit der Controller-Verwaltung oder beim Anbieter ab. Die Panel-Meldung „unbekannt“ bedeutet, dass die Zuordnung aus den sichtbaren Geräten offenbleibt. |
| KVM-/QEMU-Gast | Der Agent sieht die virtuelle Platte des Gasts. Ordne sie anhand der Seriennummer oder der Disk-ID im Anbieterpanel zu. Ob darunter ein physischer RAID-Verbund liegt, prüfst du am Hypervisor oder beim Anbieter. |

## Neuer Btrfs-Datenpool mit bestehendem Betriebssystem

Falls der Anbieter kein weiteres Volume bereitstellt, lässt sich ein ausschließlich für Gameserver verwendetes Datenvolume aus einem externen Backup neu aufbauen. Teste zuerst die Wiederherstellung aus dem Backup auf einem anderen Ziel. Formatiert wird anschließend ausschließlich das gesicherte Datenvolume. Bei einem gemeinsamen Root- und Datenvolume ist ein zusätzlicher Datenpool oder ein gesonderter Plan für das Root-Dateisystem erforderlich.

1. Sichere die Spielstände, die Konfiguration, `/etc/fstab` und die Agent-Konfiguration. Plane ein Wartungsfenster. Stoppe vor der abschließenden Kopie die betroffenen Gameserver geordnet. Stoppe danach den Agenten, damit keine Installations- oder Updateaufträge in den alten Pool schreiben. In der Rescue-Umgebung laufen die Dienste des installierten Systems bereits offline.
2. Wähle ein separates leeres Datenvolume. Bei KVM lässt es sich häufig im Anbieterpanel hinzufügen. Bei LVM kann es ein neues LV aus freien Extents sein. Gleiche Kennung, Größe, Partitionstyp und sichtbare Signaturen mit deinem Speicherplan ab. Wenn ein altes Dateisystem, RAID-Mitglieder oder produktive Daten auftauchen, brich die Formatierung ab.
3. Lege Btrfs als Administrator auf dem eindeutig identifizierten, leeren und ungemounteten Ziel an. Verwende im Beispiel den stabilen Gerätenamen deiner **Datenpartition**, deines leeren LVs oder des vorgesehenen logischen RAID-Laufwerks. Der Befehl `mkfs.btrfs` erstellt ein neues Dateisystem auf diesem Ziel. Prüfe bei einem stabilen Gerätenamen die Mounts auch für den mit `readlink -f` aufgelösten Namen.

```bash
DATA_DEV=/dev/disk/by-id/DEIN-DATENVOLUME-part1
readlink -f "$DATA_DEV"
lsblk --output NAME,PATH,TYPE,SIZE,FSTYPE,UUID,MOUNTPOINTS "$DATA_DEV"
findmnt --source "$(readlink -f "$DATA_DEV")"
wipefs --no-act "$DATA_DEV"

mkfs.btrfs -L easywi-games "$DATA_DEV"
install -d -m 0755 /mnt/easywi-new
mount "$DATA_DEV" /mnt/easywi-new
findmnt --mountpoint /mnt/easywi-new --output TARGET,SOURCE,FSTYPE
blkid "$DATA_DEV"
```

4. Installierst du nur **neue** Shared-Server, kann der neue Pool als zusätzlicher Pfad eingebunden werden und der bisherige Pool bleibt verfügbar. Für einen bisherigen Pool mit separaten Vollinstallationen kannst du die Dateien mit ihren IDs, Rechten, Links, ACLs und erweiterten Attributen kopieren. Kontrolliere zuerst, dass `POOL` wirklich die vollständigen Quelldaten zeigt. `-x` hält die Kopie auf dem Quelldateisystem. Separat eingehängte Unterverzeichnisse müssen bei der Planung einzeln berücksichtigt werden.

```bash
findmnt --target "$POOL" --output TARGET,SOURCE,FSTYPE
rsync -aHAXx --numeric-ids "$POOL/" /mnt/easywi-new/
rsync -aHAXxnc --numeric-ids --itemize-changes "$POOL/" /mnt/easywi-new/
```

   Die zweite Ausführung ist ein Trockenlauf mit Inhaltsvergleich. Behebe Abweichungen vor dem Umschalten. Falls im Quellpool schon Shared-Instanzen laufen, verwende für deren Umzug die Spiele-Backups und neue Instanzen im Zielpool. Die Build-Belege des Agenten sind an Gerät und Inode des bisherigen Instanzverzeichnisses gebunden. Kopierte Build-Belege würden am neuen Speicherpfad auf die alte Verzeichnisidentität verweisen. Lass den bisherigen Shared-Pool bis zur Abnahme der wiederhergestellten Instanzen verfügbar.

5. Hänge das Ziel unter dem endgültigen Poolpfad ein, sobald die Dienste gestoppt sind. Bei einem Umzug mit unverändertem Pfad bleibt die bisherige Platte als Rückfall erhalten. Verwende für den neuen Mount genau einen Eintrag in `/etc/fstab`. Behalte den alten Eintrag in der Sicherung. Ersetze `<BTRFS-UUID>` und den Beispielpfad mit den ermittelten Werten.

```fstab
UUID=<BTRFS-UUID> /srv/easywi/instances btrfs defaults 0 0
```

   Hänge zunächst `/mnt/easywi-new` aus. War der bisherige Pool selbst ein Mountpoint, hänge auch seinen bisherigen Mount aus. Prüfe im normal gestarteten System die Einträge mit `findmnt --verify --verbose`, hänge den Pool mit `mount /srv/easywi/instances` ein und kontrolliere die Quelle sowie den Typ mit `findmnt --mountpoint /srv/easywi/instances`. Wenn du die Einträge im Rescue-Modus änderst, bearbeite die eingehängte Datei des installierten Systems. Prüfe sie beispielsweise mit `findmnt --verify --tab-file /mnt/easywi-system/etc/fstab` und bestätige den Mount nach dem Normalstart. Eine Kopie im alten Verzeichnis unter dem neuen Mount bleibt nach dem Aushängen wieder sichtbar.

6. Trage einen **neuen Poolpfad** in den Installationsverzeichnissen des Nodes im Panel und in `file_base_dirs` in `/etc/easywi/agent.conf` ein. Vorhandene erlaubte Einträge bleiben in der kommagetrennten Liste. Wenn du zusätzlich den Standardpfad des Agenten ändern möchtest, passe den systemd-Dienst beziehungsweise dessen Drop-in für `EASYWI_INSTANCE_BASE_DIR` an. Bei einem neuen Systemdienst-Mount sollte ein systemd-Drop-in unter `[Unit]` die Abhängigkeit `RequiresMountsFor=/srv/easywi/instances` für den Agenten enthalten. Lade die Unit nach einer Änderung mit `systemctl daemon-reload` neu.
7. Starte den Agenten mit `systemctl start easywi-agent.service` oder starte ihn bei geänderter Konfiguration neu. Prüfe den Pool im Panel erneut und starte zuerst eine Testinstanz. Überprüfe Spielstand und Zugriff. Für die Rückkehr zum alten Mount stoppe die betroffenen Dienste wieder, sichere neue Spielstände und stelle Mount-Eintrag, Agent-Konfiguration und alte Quelle aus der Sicherung wieder her.

## Bestehendes ext4-Datenvolume im Rescue-Modus konvertieren

Diese Variante ist für ein **separates**, ungemountetes ext4-Datenvolume vorgesehen, das `btrfs-convert` in der verfügbaren Version unterstützt. Du brauchst ein externes, geprüftes Backup, freien Platz auf ext4, die Werkzeuge `e2fsprogs` und `btrfs-progs` und einen Anbieter, der den Rescue-Start gestattet. Wenn der Gameserver-Pfad auf `/` liegt, ist ein separater Datenpool die einfachere Variante. Der Wechsel des Root-Dateisystems betrifft zusätzlich Bootloader, Initramfs und mögliche Verschlüsselung und braucht einen eigenen Plan für die konkrete Installation. Ein bereits verwalteter Shared-Pool bleibt auf seinem bisherigen Reflink-Dateisystem oder wird über Spiel-Backups in neu provisionierte Instanzen migriert.

1. Starte den Anbieter-Rescue-Modus. Linux-Gerätenamen können sich gegenüber dem normalen Start ändern. Gleiche vor dem Eingriff UUID und Größe mit der vorher notierten Zuordnung ab. Aktiviere bei Bedarf zuerst den korrekten `md`-Verbund, LVM oder LUKS. `DATA_DEV` bezeichnet das fertige, ext4-formatierte Gerät genau dieser Kette. Prüfe mit `lsblk` und `findmnt`, dass es ungemountet ist. Das Root-Dateisystem der installierten Maschine kann bei Bedarf separat unter `/mnt/easywi-system` eingehängt werden, um dessen `/etc/fstab` zu bearbeiten.
2. Prüfe ext4 offline. Behebe eventuelle Dateisystemfehler und führe die Prüfung erneut aus, bis sie sauber endet. Führe erst dann die Konvertierung aus. Falls der Konverter unbekannte ext4-Optionen, Fehler oder zu wenig Platz meldet, lösche keine Dateisystemmerkmale, um ihn zu erzwingen. Verwende stattdessen den separaten Datenpool und den Kopierweg.

```bash
e2fsck -f "$DATA_DEV"
btrfs-convert "$DATA_DEV"
blkid "$DATA_DEV"
install -d -m 0755 /mnt/easywi-new
mount -o ro,nologreplay "$DATA_DEV" /mnt/easywi-new
findmnt --mountpoint /mnt/easywi-new --output TARGET,SOURCE,FSTYPE
```

3. Kontrolliere Spielstände und Konfigurationsdateien am eingehängten Btrfs-Datenvolume. Verwende die von `blkid` ermittelte Btrfs-UUID. Passe die **`fstab` des installierten Systems** an und erhalte den vorgesehenen Gameserver-Pfad. Prüfe vor dem Normalstart, dass das installierte Linux Btrfs mounten kann. Hänge das Testvolume sauber aus und beende den Rescue-Modus. Nach dem Normalstart kontrollierst du den echten Mount mit `findmnt` und wiederholst die Speicherprüfung im Panel.
4. Belasse das Subvolume `ext2_saved` für eine mögliche Rückkehr. Vermeide Btrfs-Balance und Defragmentierung während der Rückfallfrist. Falls nötig, sichere Änderungen seit der Konvertierung. Starte wieder Rescue, hänge das Volume aus und führe `btrfs-convert -r "$DATA_DEV"` aus. Rollback stellt den ursprünglichen ext4-Stand wieder her. Prüfe ihn offline mit `e2fsck -f`, ermittle seine UUID und stelle den gesicherten `fstab`-Eintrag des installierten Systems wieder her. [Btrfs-Dokumentation zur Konvertierung und zum Rollback](https://btrfs.readthedocs.io/en/latest/btrfs-convert.html)

Am 3. Dezember 2026 wurde der Konvertierungs- und Rückfallweg mit einem temporären ext4-Datenabbild und btrfs-progs 6.14 geprüft. Das konvertierte Btrfs-Dateisystem enthielt den Testspielstand, die Konfiguration, den relativen Symlink und `ext2_saved`. Nach dem Rollback waren die ursprünglichen Dateien und ihre Metadaten wieder vorhanden. Der Rescue-Start des Anbieters und die Datenträgerzuordnung gehören zur Prüfung am jeweiligen Node.
