# Ausgehende Job-Webhooks

Ein Superadmin kann in der Administration unter `/admin/webhooks` ein HTTPS-Ziel und ein gemeinsames Signaturgeheimnis hinterlegen. Der Panel-Scheduler verschickt Ereignisse für ausgewählte abgeschlossene Agent-Aufträge. Einrichtung und Statusübersicht benötigen eine aktive Superadmin-Sitzung. Änderungen über das Formular benötigen dessen CSRF-Token.

Wähle mindestens einen Ereignistyp und verwende ein zufälliges Geheimnis mit 32 bis 256 Bytes. Vorhandenes Ziel und Geheimnis werden bei späteren Aufrufen der Adminseite verdeckt.

## Empfang

Das Ziel akzeptiert `POST` mit `Content-Type: application/json`. Ein Beispielereignis:

```json
{
  "id": "7e78f0dd6f534a38a4e23b7e091b7a13",
  "event": "job.succeeded",
  "occurred_at": "2026-12-01T10:12:34+00:00",
  "job": {
    "id": "7e78f0dd6f534a38a4e23b7e091b7a13",
    "type": "instance.restart"
  }
}
```

| Header | Wert |
| --- | --- |
| `X-EasyWi-Delivery` | 32-stellige Zeichenkette aus Kleinbuchstaben und Ziffern in Hexadezimalform. Sie entspricht `id` und `job.id`. |
| `X-EasyWi-Event` | Ereignistyp wie `job.succeeded` |
| `X-EasyWi-Timestamp` | Unix-Zeit in Sekunden |
| `X-EasyWi-Signature` | `sha256=` gefolgt vom hexadezimalen HMAC-SHA256 |

Berechne den HMAC mit deinem gespeicherten Geheimnis über die Zeichenkette aus Zeitstempel, einem Punkt und den unveränderten Bytes des HTTP-Bodys. Vergleiche die erwartete und empfangene Signatur in konstanter Zeit. Prüfe, ob der Zeitstempel innerhalb eines kurzen zulässigen Zeitfensters liegt. Parse das JSON erst nach erfolgreicher Prüfung. Speichere die Zustellkennung und bestätige eine bereits verarbeitete Zustellung wieder mit `2xx`.

Der Body enthält Auftrags-ID, Typ und Ergebnisstatus. Weitere Daten bleiben über die Auftragsübersicht des Panels abrufbar.

## Ereignisse und Zustellung

Ereignisse sind `job.succeeded`, `job.failed` und `job.cancelled`. Das Panel versendet sie für die folgenden Aufträge, sobald ein Agent ein Ergebnis an den Core meldet.

| Bereich | Auftragsarten |
| --- | --- |
| Gameserver-Installation und Versionswechsel | `sniper.install`, `sniper.update`, `sniper.rollback` |
| Gameserver-Verwaltung | `instance.create`, `instance.reinstall`, `instance.delete`, `instance.start`, `instance.stop`, `instance.restart`, `instance.game.switch` |
| Gameserver-Backups und Plugins | `instance.backup.create`, `instance.backup.restore`, `instance.addon.install`, `instance.addon.remove`, `instance.addon.update` |
| Webspaces | `webspace.create`, `webspace.provision`, `webspace.delete`, `webspace.backup` |

Eine HTTP-`2xx`-Antwort bestätigt die Zustellung. Bei Netzwerkfehlern, `408`, `429` und `5xx` plant der Scheduler weitere Versuche nach 2, 4 und 8 Minuten. Geht die Antwort verloren, kann derselbe Aufruf mehrmals ankommen. Die Zustellkennung bleibt dafür gleich. Andere Antwortcodes gelten als endgültiger Fehler. Verwende die endgültige URL, die direkt über öffentliches HTTPS auf Port 443 erreichbar ist.

Die Adminseite zeigt die letzten 25 Zustellungen mit Status und Versuchszähler. Der Scheduler entfernt Einträge nach sieben Tagen. Vor jedem Versand lädt er die aktuelle Konfiguration. Wenn Webhooks deaktiviert sind oder die Konfiguration seit dem Einreihen geändert wurde, markiert der Scheduler fällige Zustellungen als `skipped` mit dem Grund `settings_changed`. Wenn eine Zustellung ausbleibt, prüfe den Scheduler, die URL, die TLS-Verbindung, die Antwort des Empfängers und das gemeinsam hinterlegte Geheimnis.
