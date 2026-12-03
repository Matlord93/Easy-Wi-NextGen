# Releasing (Core)

## Tag-basiert
1. Version in `VERSION` aktualisieren.
2. Channel festlegen: `stable`, `beta` oder `dev`.
3. Tag erstellen und pushen:
   - Stable: `vX.Y.Z`
   - Beta: `vX.Y.Z-beta.N`
   - Dev: `vX.Y.Z-dev.N`
4. Der Release-Workflow prüft Core und Installer, erstellt die Pakete und lädt
   sie in einen GitHub-Entwurf hoch. Nach erfolgreichem Upload veröffentlicht er
   den Release. Beta und Dev werden als Pre-release gekennzeichnet.

Ein manueller Start von **Webinterface Update (manual)** nutzt dieselbe
Pipeline. Auf einem Branch liest sie die Zielversion aus `VERSION`. Ein
erneuter Lauf kann einen unterbrochenen Entwurf fertigstellen. Bereits
veröffentlichte Versionen erhalten ihre bestehenden Dateien und Prüfsummen.

## Changelog und Stichtag

Die [CHANGELOG.md](../../CHANGELOG.md) wird im Repository von Hand gepflegt.
Neue Einträge oben unter `## YYYY-MM-DD · Unveröffentlicht` ergänzen und mit
Überschriften der Ebene `###` nach Modul gliedern. Ein Abschnitt mit exaktem
Tag, etwa `## 2026-11-26 · v1.0.0-beta.1` oder `## 2026-11-26 · agent-v1.0.0`,
hat für diese Version Vorrang. Andernfalls übernimmt die Release-Beschreibung
die datierten Einträge seit der letzten passenden Veröffentlichung bis zum
Stichtag. Neue Änderungen am selben Tag werden anhand des Changelogs am
vorherigen Tag-Commit erkannt.

Das installierte Webinterface liest den mitgelieferten Changelog. Die
Update-Vorschau zeigt die Änderungsnotizen für die angebotene Version.

Die CI prüft gültige und absteigend sortierte Daten und übernimmt die
geschriebenen Abschnitte als Artefakt, auch bei direkten Pushes. In der
Actions-Zusammenfassung steht das Ergebnis der GitHub-Release-Prüfung.
Maßgeblich ist `published_at` in UTC. Entwürfe und bloße Git-Tags zählen
dabei nicht. Für Delta-Pakete berücksichtigt der Workflow erreichbare
veröffentlichte Vorgänger derselben Produktfamilie und desselben Kanals,
gegebenenfalls mit einem älteren Stable-Release als Rückfall.

Im Workflow **CI Changelog** lässt sich über **Run workflow** ein Stichtag als
`YYYY-MM-DD` wählen. Das Artefakt enthält dann die gepflegten Abschnitte bis
einschließlich dieses UTC-Tags. Bei einer direkten Veröffentlichung auf GitHub
ergänzt der Workflow die Beschreibung anhand des Changelogs am Release-Tag.

Mit einer angemeldeten GitHub-CLI geht die Prüfung auch lokal:

```bash
python3 scripts/ci-changelog.py --repository Matlord93/webinterface --check-releases --date 2026-11-22
```

## Lokal bauen
```bash
RELEASE_CHANNEL=stable VERSION=$(cat VERSION) ./scripts/build-core-release.sh dist/core-release
```

## Dateien im GitHub-Release

- Webinterface-ZIP und gegebenenfalls ein Delta zum vorherigen Release-Kanalstand
- Core-TAR-Pakete mit und ohne mitgelieferte Composer-Abhängigkeiten
- Agent-, Musicbot- und Installer-Pakete
- `CHANGELOG.md`, Prüfsummen und konfigurierte Signaturen
- `manifest.json` für die Webinterface-ZIP und das optionale Delta
- `manifest-core.json` für das versionierte Core-TAR-Paket

Die Core-Prüfsummenliste enthält beide Core-Archive sowie die Webinterface-ZIPs.
Jedes Manifest verweist auf eine Datei aus demselben Release.

## Lokales Feedformat

Der lokale Build erzeugt `feed.json`. Das strukturierte Format enthält
Zielversionen, Downloadinformationen und den Changelog der angebotenen Version.

```json
{
  "latest": {
    "stable": "1.2.0",
    "beta": "1.3.0-beta.1",
    "dev": "1.4.0-dev.3"
  },
  "releases": [
    {"version": "1.2.0", "channel": "stable", "artifacts": {}, "changelog": "- Änderungen in Version 1.2.0"}
  ]
}
```
