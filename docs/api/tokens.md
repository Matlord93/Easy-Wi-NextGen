# API-Zugänge mit Berechtigungsumfang

API-Tokens sind für dauerhafte Integrationen gedacht. Sie werden einem Panel-Konto zugeordnet. Jede Verwendung prüft den Berechtigungsumfang, die Rolle und die Ressourcenzuordnung. Verwende HTTPS und speichere den Schlüssel serverseitig in einem Secret-Store.

## Token anlegen, erneuern und widerrufen

1. Melde dich im Panel an und öffne **API-Zugänge** im Kundenbereich unter `/customer/api-access` oder in der Administration unter `/admin/api-access`.
2. Wähle den benötigten Berechtigungsumfang und eine Laufzeit von 7, 30, 90 oder 365 Tagen. Die Voreinstellung beträgt 30 Tage.
3. Kopiere den Wert aus der Erstellungsantwort. Er beginnt mit `ewi_` und wird einmal angezeigt. Das Panel speichert einen Hash.
4. Übermittle ihn bei jedem freigegebenen Aufruf als `Authorization: Bearer <api-token>`.
5. Entferne einen Zugang über **Widerrufen** im Panel. Änderungen der Konto-Anmeldedaten oder der Kontorolle machen bereits ausgestellte API-Tokens und Panel-Sitzungen ungültig.

Die Verwaltungsseiten benötigen die Panel-Sitzung des Kontos mit den erforderlichen Berechtigungen. Unter **API-Zugänge** zeigt das Panel die auswählbaren Berechtigungen mit ihren Methoden und Pfaden an. Die für Änderungen vorgesehenen Formulare benötigen gültige CSRF-Tokens.

Für zusätzliche Rechte oder eine neue Laufzeit legst du einen neuen Zugang mit den gewünschten Einstellungen an.

### Schlüssel erneuern

Öffne in der Panel-Sitzung bei einem gültigen Zugang deines Kontos **Schlüssel ersetzen** und bestätige mit **Neuen Schlüssel erzeugen**. Der Ersatzschlüssel gilt für denselben Zugang mit seiner ID, seinem Namen, seinen Berechtigungen und seinem Ablaufdatum. Das Panel macht den alten Schlüssel sofort ungültig und zeigt den Ersatzschlüssel einmal an. Übernimm ihn in die gespeicherten Zugangsdaten deiner Integration. Unter **Letzte Schlüsselrotation** steht der Zeitpunkt des Schlüsseltauschs.

Lege einen neuen Zugang an, wenn der bisherige abgelaufen, widerrufen oder nach einem Wechsel der Anmeldedaten oder Kontorolle ungültig ist.

### Letzte erfolgreiche Nutzung

Unter **Letzter erfolgreicher API-Aufruf** zeigt das Panel den erfassten Zeitpunkt für Aufrufe mit einem HTTP-Status von `200` bis `299`. Es aktualisiert den Zeitstempel im Abstand von mindestens fünf Minuten. Nach der Schlüsselerneuerung beginnt die Anzeige mit dem ersten erfolgreichen Aufruf des Ersatzschlüssels. Für die Nutzungsanzeige speichert das Panel ausschließlich den Zeitstempel.

## Berechtigungen

| Konto | Berechtigung | Methode und Route | Verwendung |
| --- | --- | --- | --- |
| Kunde | `games.inventory.read` | `GET /api/v1/customer/instances` | Eigene Gameserver mit Ressourcenlimits auflisten |
| Kunde | `games.read` | `GET /api/v1/customer/instances/{id}/query` und `GET /api/v1/customer/instances/{id}/query/health` | Status und Abfragedaten des eigenen Gameservers |
| Kunde | `games.power` | `POST /api/v1/customer/instances/{id}/power` | Eigenen Gameserver starten, stoppen oder neu starten. JSON `{"action":"restart"}` verwendet dieselbe Auftragslogik wie das Panel. |
| Kunde | `games.power.jobs.read` | `GET /api/v1/customer/instances/{id}/power-jobs/{job_id}` | Status eigener Start-, Stopp- und Neustartaufträge lesen |
| Kunde | `support.read` | `GET /api/v1/customer/tickets` und `GET /api/v1/customer/tickets/{id}/messages` | Eigene Tickets und deren sichtbare Nachrichten lesen |
| Kunde | `mail.read` | `GET /api/v1/customer/mailboxes` | Eigene Postfächer auflisten |
| Kunde | `mail.aliases.read` | `GET /api/v1/customer/mail-aliases` | Eigene Mail-Aliasse und Weiterleitungsziele lesen |
| Kunde | `web.read` | `GET /api/v1/customer/webspaces` und `GET /api/v1/customer/webspaces/{id}/domains` | Eigene Webspaces und zugewiesene Domains lesen |
| Kunde | `database.read` | `GET /api/v1/customer/databases` | Bestandsdaten eigener Datenbanken lesen |
| Kunde | `musicbot.read` | `GET /api/v1/customer/musicbots` und `GET /api/v1/customer/musicbots/{id}` | Bestandsdaten eigener Musicbots lesen |
| Kunde | `teamspeak.read` | `GET /api/v1/customer/teamspeak/servers` | Eigene TeamSpeak-3-Server auflisten |
| Kunde | `teamspeak6.read` | `GET /api/v1/customer/teamspeak6/servers` | Eigene TeamSpeak-6-Server auflisten |
| Kunde | `contracts.read` | `GET /api/v1/customer/contracts` und `GET /api/v1/customer/contracts/{id}` | Eigene Mietverträge lesen |
| Kunde | `invoices.read` | `GET /api/v1/customer/invoices` und `GET /api/v1/customer/invoices/{id}` | Metadaten eigener Rechnungen lesen |
| Kunde | `kvm.read` | `GET /api/v1/customer/kvm/guests` und `GET /api/v1/customer/kvm/guests/{id}` | Eigene KVM-Server und gespeicherte Bestandsdaten lesen |
| Kunde | `proxmox.read` | `GET /api/v1/customer/proxmox/guests` und `GET /api/v1/customer/proxmox/guests/{id}` | Eigene Proxmox-VMs und -Container anhand ihrer Zuweisung lesen |
| Kunde | `customer.ports.read` | `GET /api/v1/customer/port-blocks` | Eigene Portblöcke auflisten |
| Administrator | `metrics.read` | `GET /admin/metrics/live?agent={agentId}` | Aktuelle Hostmesswerte für den angegebenen Agenten lesen |
| Administrator | `admin.ports.read` | `GET /api/v1/admin/port-pools` und `GET /api/v1/admin/port-blocks` | Portpools und Portblockzuweisungen auflisten |
| Administrator | `admin.jobs.read` | `GET /api/v1/admin/jobs` und `GET /api/v1/admin/jobs/{job_id}` | Metadaten von Panel-Aufträgen lesen |

Die Berechtigungen sind unabhängig. Die Leserechte für Gameserver, Mail, Webspaces, Musicbot, TeamSpeak 3, TeamSpeak 6, Rechnungen, KVM und Proxmox setzen das jeweilige aktive Modul voraus. Das Gameserver-Modul ist auch für `games.power` erforderlich. Für `musicbot.read` muss der Musicbot-Tarif zusätzlich den API-Zugriff und das Leserecht `musicbot.view` erlauben. Die Mietvertragsabfrage ist auch bei deaktiviertem Shop verfügbar.

Mit `games.inventory.read` rufst du die Serverliste ab. Für die Statusabfrage einzelner Server benötigst du zusätzlich `games.read`. Allgemeine Kundenaufträge und Logs unter `/api/v1/customer/jobs/{jobId}` und `/api/v1/customer/jobs/{jobId}/logs` benötigen eine Panel-Sitzung.

Verwende für neue Integrationen die Pfade in der Tabelle. Die bestehenden unversionierten Aliasrouten für `query`, `query/health` und `power` akzeptieren dieselben Berechtigungen.

## Listen abrufen

Die folgenden Listen verwenden bei API-Token-Aufrufen dieselben ganzzahligen Query-Parameter. Die eigenständigen Listen für KVM, Proxmox, TeamSpeak 3, TeamSpeak 6, Verträge, Rechnungen und Admin-Aufträge paginieren auch bei Aufrufen mit Panel-Sitzung.

| Parameter | Standard | Wertebereich |
| --- | --- | --- |
| `limit` | `50` | `1`–`100` Ergebnisse pro Seite |
| `offset` | `0` | `0`–`1000000` übersprungene Einträge |

Das Panel begrenzt ganzzahlige Werte auf den jeweiligen Bereich. Fehlerhafte Werte wie `limit=abc` ergeben HTTP `400`. Verwende für die nächste Seite den zurückgegebenen Wert `next_offset` als `offset`. `next_offset: null` kennzeichnet die letzte abrufbare Seite. Die Antwortfelder in der folgenden Tabelle gelten für Aufrufe mit API-Token.

| Endpunkt | JSON-Felder und Reihenfolge |
| --- | --- |
| `GET /api/v1/customer/instances` | `instances` enthält `id`, `name`, `game_key`, `status`, `cpu_limit`, `ram_limit`, `disk_limit`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/tickets` | `tickets` enthält `id`, `subject`, `category`, `priority`, `status`, `created_at`, `updated_at`, `last_message_at`. Reihenfolge nach absteigendem `last_message_at`, dann absteigender ID. |
| `GET /api/v1/customer/tickets/{id}/messages` | `ticket` enthält die Felder aus der Ticketliste. `messages` enthält `id`, `ticket_id`, `author` mit `type`, `body` und `created_at`. Die Liste enthält nur für den Kunden sichtbare Nachrichten, aufsteigend nach `created_at` und ID. |
| `GET /api/v1/customer/mailboxes` | `mailboxes` enthält `id`, `address`, `domain` mit `id` und `name`, `quota`, `enabled`, `updated_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/mail-aliases` | `aliases` enthält `id`, `address`, `domain` mit `id` und `name`, `destinations`, `enabled` und `updated_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/webspaces` | `webspaces` enthält `id`, `domain`, `php_version`, `quota`, `disk_limit_bytes`, `ftp_enabled`, `sftp_enabled`, `status`, `apply_status`, `apply_required` und `last_applied_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/webspaces/{id}/domains` | `domains` enthält `id`, `fqdn`, `type`, `status`, `apply_status`, `redirect_https`, `redirect_www` und `last_applied_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/databases` | `databases` enthält `id`, `engine`, `name`, `status`, `rotated_at` und `updated_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/musicbots` | `data` enthält `id`, `name`, `status`, `created_at` und `updated_at`. Reihenfolge nach absteigender ID. Der Detailpfad `/api/v1/customer/musicbots/{id}` liefert einen einzelnen Eintrag unter `data`. |
| `GET /api/v1/customer/teamspeak/servers` und `GET /api/v1/customer/teamspeak6/servers` | `servers` enthält `id`, `name`, `version` als Zahl `3` oder `6`, `status` und `slots`. Die Listen zeigen den aktuellen Zuweisungsbestand nach absteigender ID. Bei TeamSpeak 3 ist `slots` gleich `null`. |
| `GET /api/v1/admin/port-pools` | `port_pools` enthält `id`, `name`, `tag`, `game_scope`, `node` mit `id` und `name`, `start_port`, `end_port`, `enabled`, `allocation_step`, `created_at`. Reihenfolge nach absteigender ID. |
| `GET /api/v1/customer/port-blocks` und `GET /api/v1/admin/port-blocks` | `port_blocks` enthält `id` als Zeichenkette, `pool_id`, `customer_id`, `instance_id`, `start_port`, `end_port`, `assigned_at`, `released_at`. `instance_id`, `assigned_at` und `released_at` können `null` sein. Reihenfolge nach absteigender ID. |

Zeitangaben verwenden ISO 8601. `last_applied_at` und `rotated_at` können `null` sein. Für Ticketnachrichten und Webspace-Domains verwendest du die ID aus der jeweiligen Ressourcenliste. Bei einem fehlenden oder fremden Ticket liefert das Panel HTTP `404` mit `NOT_FOUND`. Die entsprechende Webspace-Antwort verwendet HTTP `404` mit `webspace_not_found`.

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Setze EASYWI_TOKEN}" \
  --header 'Accept: application/json' \
  'https://panel.example.com/api/v1/customer/instances?limit=25&offset=0'
```

Diese Anfrage benötigt `games.inventory.read`. Die zurückgegebenen IDs kannst du für die Query- und Power-Routen verwenden, wenn dein Token auch deren Berechtigungen enthält.

```json
{
  "instances": [
    {
      "id": 42,
      "name": "Minecraft Survival",
      "game_key": "minecraft",
      "status": "running",
      "cpu_limit": 100,
      "ram_limit": 4096,
      "disk_limit": 20480
    }
  ],
  "next_offset": null
}
```

## Virtuelle Server abrufen

Wähle `kvm.read` für KVM-Server und `proxmox.read` für Proxmox-VMs und -Container. Beide Listen liefern `guests` nach absteigender Zuweisungs-ID und `next_offset` für die nächste Seite. Verwende die ganze Zahl `id` aus einem Listeneintrag im entsprechenden Detailpfad. Die Detailantwort enthält den Eintrag unter `guest`. Für fehlende und fremde Zuweisungen liefert das Panel jeweils HTTP `404` mit `error.code: NOT_FOUND`.

| Modul | Felder eines Eintrags |
| --- | --- |
| KVM | `id`, `vm_uuid`, `assigned_at` und `inventory`. `inventory` enthält `name`, `status`, `vcpus`, `memory_mib` und `disk_gib` aus dem letzten gespeicherten Bestand des zugewiesenen, verwalteten Gasts. Bei fehlenden Bestandsdaten ist der Wert `null`. |
| Proxmox | `id`, `vm_id`, `type` mit `qemu` für VMs oder `lxc` für Container und `assigned_at`. VM-Nummern gelten pro Cluster. |

`assigned_at` verwendet ISO 8601 und kann bei älteren Zuweisungen `null` sein. Die KVM-Bestandsdaten beziehen sich auf die letzte gespeicherte Beobachtung. Fehlende oder ungültige Einzelfelder erscheinen als `null`. `vcpus`, `memory_mib` und `disk_gib` sind ganze Zahlen und geben die Anzahl virtueller CPUs, den Arbeitsspeicher in MiB und den Speicherplatz in GiB an. Die Proxmox-Antwort beschreibt die gespeicherte Zuweisung.

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Setze EASYWI_TOKEN}" \
  --header 'Accept: application/json' \
  'https://panel.example.com/api/v1/customer/proxmox/guests/42'
```

```json
{
  "guest": {
    "id": 42,
    "vm_id": 108,
    "type": "qemu",
    "assigned_at": "2026-12-01T10:00:00+00:00"
  }
}
```

## Verträge, Rechnungen und Admin-Aufträge abrufen

Die drei Listen liefern neben dem jeweiligen Array `next_offset`. Die Detailrouten liefern jeweils ein Objekt mit denselben Feldern wie die Listeneinträge.

| Ressource | Antwort und Felder |
| --- | --- |
| `contracts.read` | `contracts` in der Liste, `contract` im Detail. Felder `id`, `name`, `kind`, `status`, `billing_mode`, `unit_price_cents`, `currency`, `started_at` und `ended_at`. Sortierung nach absteigender ID. |
| `invoices.read` | `invoices` in der Liste, `invoice` im Detail. Felder `id`, `number`, `status`, `currency`, `amount_total_cents`, `amount_adjusted_cents`, `due_date`, `paid_at`, `created_at` und `cancelled_at`. Sortierung nach absteigender ID. |
| `admin.jobs.read` | `jobs` in der Liste, `job` im Detail. Metadaten `id`, `type`, `status`, `terminal`, `progress`, `created_at` und `updated_at`. Sortierung nach Erstellungszeit und dann ID, jeweils absteigend. |

`amount_adjusted_cents` ist der Rechnungsbetrag mit Gebühren und Gutschriften. Ein noch ausstehender Zeitpunkt kann bei `started_at`, `ended_at`, `paid_at` oder `cancelled_at` als `null` erscheinen.

Verwende für Vertrags- und Rechnungsdetails die ganzzahlige `id` aus der Liste und für Auftragsdetails die hexadezimale `id` aus der Auftragsliste. Fehlende Aufträge sowie fehlende oder fremde Verträge und Rechnungen liefern HTTP `404` mit `error.code: NOT_FOUND`.

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Setze EASYWI_TOKEN}" \
  --header 'Accept: application/json' \
  'https://panel.example.com/api/v1/admin/jobs?limit=1'
```

```json
{
  "jobs": [
    {
      "id": "0123456789abcdef0123456789abcdef",
      "type": "instance.start",
      "status": "succeeded",
      "terminal": true,
      "progress": 100,
      "created_at": "2026-12-01T10:00:00+00:00",
      "updated_at": "2026-12-01T10:00:05+00:00"
    }
  ],
  "next_offset": null
}
```

In der Auftragsansicht markieren `succeeded`, `failed` und `cancelled` Endzustände mit `terminal: true`. `progress` kann `null` sein.

## Einzelnen Gameserver abfragen

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Setze EASYWI_TOKEN}" \
  --header 'Accept: application/json' \
  'https://panel.example.com/api/v1/customer/instances/42/query'
```

Die Abfrage liefert bei Erfolg `ok: true`, `data.query` und `request_id`. Prüfe neben dem HTTP-Status auch `ok` und den Abfragestatus. Fehlende Messwerte oder ein nicht erreichbarer Spielserver können im Query-Objekt stehen.

## Start-, Stopp- und Neustartaufträge abfragen

Wähle `games.power.jobs.read`, um Aufträge zu verfolgen, und zusätzlich `games.power`, wenn derselbe Token Aktionen auslösen soll. Die Power-Aktion liefert HTTP `202` mit `data.job_id`. Läuft bereits ein gleichartiger Auftrag, der dem Kunden zugeordnet ist, erhältst du dieselbe ID. Ist der Zielzustand bereits erreicht, liefert die Aktion HTTP `200` mit `data.transition: false` ohne Auftrags-ID. Blockiert ein älterer Auftrag ohne gespeicherte Zuordnung oder ein Auftrag eines anderen Kunden die Aktion, antwortet der Token-Aufruf mit HTTP `409` ohne die ID des blockierenden Auftrags.

Verwende die erhaltene Auftrags-ID beim vorgesehenen Gameserver. Das Panel prüft sowohl den aktuellen Eigentümer des Servers als auch die im Auftrag gespeicherten Kunden- und Server-IDs. Bei einem fehlenden, fremden, nach Ablauf der Aufbewahrungsfrist gelöschten oder andersartigen Auftrag liefert der Endpunkt dieselbe Antwort `404 POWER_JOB_NOT_FOUND`.

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Setze EASYWI_TOKEN}" \
  --header 'Accept: application/json' \
  "https://panel.example.com/api/v1/customer/instances/42/power-jobs/${EASYWI_JOB_ID:?Setze EASYWI_JOB_ID}"
```

```json
{
  "ok": true,
  "data": {
    "job_id": "0123456789abcdef0123456789abcdef",
    "instance_id": 42,
    "action": "restart",
    "status": "running",
    "terminal": false,
    "progress": 50,
    "created_at": "2026-12-01T10:00:00+00:00",
    "updated_at": "2026-12-01T10:00:05+00:00"
  },
  "request_id": "b1cc738d-554e-4be4-8fd5-d7db8006f05f"
}
```

`queued`, `claimed` und `running` kennzeichnen einen offenen Auftrag. Beende die Abfrage bei `terminal: true`. Die abschließenden Statuswerte sind `succeeded`, `failed` und `cancelled`. `instance_id` ist eine Ganzzahl. `progress` gibt den Fortschritt in ganzen Prozent an und kann `null` sein. Die Zeitangaben verwenden ISO 8601. Token-Antworten tragen `Cache-Control: private, no-store`.

## Fehler

Die Host-Metrikabfrage mit `metrics.read` erwartet im Query-Parameter `agent` die Agenten-ID. Ein fehlender oder ungültiger Wert ergibt HTTP `400` mit `VALIDATION_FAILED`. Bei einer unbekannten ID liefert das Panel HTTP `404` mit `NOT_FOUND`.

- `401 API_TOKEN_INVALID` meldet, dass der Schlüssel ungültig, abgelaufen, widerrufen oder nach einem Wechsel der Anmeldedaten oder Kontorolle außer Kraft gesetzt ist. Die Antwort enthält `WWW-Authenticate: Bearer`. Die Prüfung des API-Tokens hat Vorrang vor Browser-Cookies.
- `403 API_TOKEN_SCOPE_DENIED` meldet, dass Methode und Route für den hinterlegten Berechtigungsumfang unzulässig sind.
- `403 FORBIDDEN`, `TWO_FACTOR_REQUIRED` oder `MODULE_DISABLED` weisen auf fehlende Rollenrechte, Zwei-Faktor-Voraussetzungen oder ein deaktiviertes Modul hin.
- `429 RATE_LIMITED` meldet, dass das Limit von 120 Anfragen pro Minute erreicht ist. Das Limit gilt je Zugangs-ID auch bei einem Schlüsseltausch. Warte die in `Retry-After` angegebenen Sekunden.

Diese Fehler enthalten `error_code`, `message`, `request_id` und `correlation_id`. Fehler des Endpunkts können den gemeinsamen `error`-Umschlag verwenden. Wähle die Sprache über `?lang=de` oder `?lang=en`. Das Panel kann die Sprache auch aus dem Portal-Cookie übernehmen. Die Diagnose-IDs stehen zusätzlich in den Antwort-Headern. Antworten auf Aufrufe mit API-Token verwenden die Cache-Direktiven `private` und `no-store`.

Der [API-Überblick](README.md) beschreibt Panel-Sitzungen, Agent-Anmeldedaten und die Antwortformate.
