# Easy-Wi NextGen API

Use the Panel's HTTPS address for `/api/v1/` requests. The examples below use `https://panel.example.com`. Agent service paths beginning with `/v1/` belong to a separate, internal service.

## Choose a contract

| Surface | Reference |
| --- | --- |
| Panel ↔ Agent | [Core–Agent OpenAPI v1](core-agent.v1.openapi.yaml) covers bootstrap, registration, heartbeat, metrics, and job execution. |
| Mail | [Mail OpenAPI v1](openapi-mail-control-plane-v1.yaml) distinguishes deployed routes and proposals marked `x-easywi-availability: planned`. Use the live routes in the table below for mailbox and alias management. |
| Gameserver integrations | [Gameserver Remote API](../../wiki/Gameserver-Remote-API.md) shows how to authenticate, list owned servers, queue a power action, and follow a job. |
| Musicbot | [Musicbot API](musicbot.md) covers instance management, plugins, schedules, and backups. [Customer API token permissions](tokens.md#berechtigungen) cover inventory reads. |
| Webspace | [Webspace lifecycle](webspace-lifecycle-contract.md) covers provisioning, lifecycle jobs, and files. |
| Billing | [Billing HTTP contracts](billing.md) covers Panel forms, downloads, and incoming payment webhooks. [Customer billing reads](tokens.md#verträge-rechnungen-und-admin-aufträge-abrufen) cover contract and invoice metadata. |
| Outgoing webhooks | [Job webhook protocol](webhooks.md) covers configuration, signed delivery, retry behavior, and deduplication. |
| Virtualization | [KVM](kvm.md), [Proxmox](proxmox.md), and [VM console](vm-console.md) document authenticated Panel workflows. [Customer inventory routes](tokens.md#virtuelle-server-abrufen) cover read-only API access. |
| Console | [Console stream contract](console-v1.proto) defines messages. The Panel's live consoles also use their documented HTTP and WebSocket routes. |

The old [Agent OpenAPI file](agent-v1.openapi.yaml) remains an alias. For an installed Panel, get the exact HTTP methods, paths, and controllers with Symfony:

```bash
cd core
php bin/console --env=prod debug:router --show-controllers
php bin/console --env=prod debug:router --format=json
```

A route can be registered even when its module is disabled, ownership checks reject the request, or its backing service has yet to be configured.

## Authentication

- **Panel session**. Send an account's active session token as `Authorization: Bearer <session-token>`. Obtain it from `POST /api/v1/auth/login` with a JSON object containing `email` and `password`. If two-factor authentication is enabled, include `otp` or `recovery_code`. Recovery codes are consumed on use. A successful response contains `token` and `user` with `id`, `email`, and `type`. Session tokens follow the configured idle and absolute session expiry. Logout, credential changes, and account role changes can invalidate a session. Admin routes require the corresponding role. Customer resources are checked against the authenticated account.
- **Scoped API token**. Use a token created in the Panel for long-running integrations with supported permissions. Send it as a bearer token. Account credential or role changes invalidate previously issued API tokens. See the [API token scope and route matrix](tokens.md).
- **Browser session**. Panel routes can use `easywi_session` for administrators or `easywi_customer_session` for customers. For Panel forms, send the CSRF field or header documented for that form.
- **Agent**. Bootstrap exchanges a provisioning token for a short-lived registration token. Registration uses a signed request. Runtime Core–Agent endpoints require an Agent JWT and a signed request, with `X-Agent-ID`, `X-Timestamp`, `X-Nonce`, and `X-Signature`. The shipped Agent manages these credentials and signatures. Keep them on the Agent host and out of client code, logs, and issue reports.

Use `Content-Type: application/json` when sending JSON. Check the endpoint for file uploads, form data, downloads, and streaming. The login endpoint applies rate limits and can return `429` with `Retry-After`. An unverified email address may return `403` with `code: EMAIL_VERIFICATION_REQUIRED`.

## Panel route index

The table gives entry points for the established modules. Each linked reference or the route output above lists related operations.

| Module | Method and route | Use |
| --- | --- | --- |
| Gameservers | `GET /api/v1/customer/instances` | Own gameservers, including connection address when known |
| Gameserver power | `POST /api/v1/integrations/gameservers/{id}/power` | JSON `action` of `start`, `stop`, or `restart` |
| Gameserver power with API token | `POST /api/v1/customer/instances/{id}/power` | Queue a power action with `games.power` |
| Gameserver power jobs | `GET /api/v1/customer/instances/{id}/power-jobs/{job_id}` | Poll the status of an owned start, stop, or restart job with `games.power.jobs.read` |
| Gameserver query | `GET /api/v1/customer/instances/{id}/query` | Current query data and availability |
| Gameserver backups | `GET /api/v1/customer/instances/{id}/backups` | Backups belonging to the instance |
| Gameserver files | `GET /api/v1/customer/instances/{id}/files` | List files in the instance |
| KVM | `GET /api/v1/customer/kvm/guests` and `GET /api/v1/customer/kvm/guests/{id}` | Read owned KVM assignments and the available stored guest inventory with `kvm.read` |
| Proxmox | `GET /api/v1/customer/proxmox/guests` and `GET /api/v1/customer/proxmox/guests/{id}` | Read owned VM and container assignments with `proxmox.read` |
| Jobs and logs | `GET /api/v1/customer/jobs/{jobId}` and `GET /api/v1/customer/jobs/{jobId}/logs` | Follow asynchronous operations with a Panel session. Logs accept the numeric cursor `afterId`. |
| Voice / TeamSpeak | `GET /api/v1/customer/voice` and `POST /api/v1/customer/voice/{id}/probe` | List services and request a live probe |
| TeamSpeak 3 | `GET /api/v1/customer/teamspeak/servers` | List owned virtual servers with `teamspeak.read` |
| TeamSpeak 6 | `GET /api/v1/customer/teamspeak6/servers` | List owned virtual servers with `teamspeak6.read` |
| Musicbot | `GET /api/v1/customer/musicbots` and `GET /api/v1/customer/musicbots/{id}` | Read owned Musicbot metadata with `musicbot.read` and the plan's API and view permissions |
| Webspace | `GET /api/v1/customer/webspaces` and `GET /api/v1/customer/webspaces/{id}/domains` | List owned webspaces and domains with `web.read` |
| Database | `GET /api/v1/customer/databases` and `GET /api/v1/customer/databases/{id}/jobs` | List owned databases with `database.read`. Use a Panel session for database jobs. |
| Mail | `GET /api/v1/customer/mailboxes` and `GET /api/v1/customer/mail-aliases` | List owned mailboxes with `mail.read` and forwarding aliases with `mail.aliases.read` |
| DNS | `POST /api/v1/customer/dns/records` | Create a record on a domain the account can manage |
| Support | `GET /api/v1/customer/tickets` and `GET /api/v1/customer/tickets/{id}/messages` | List owned tickets and their messages |
| Contracts | `GET /api/v1/customer/contracts` and `GET /api/v1/customer/contracts/{id}` | Read owned rental contract metadata with `contracts.read` |
| Invoices | `GET /api/v1/customer/invoices` and `GET /api/v1/customer/invoices/{id}` | Read owned invoice metadata with `invoices.read` |
| Customer port allocations | `GET /api/v1/customer/port-blocks` | List port blocks allocated to the customer |
| Admin mail | `GET /api/v1/admin/mail/overview`, `GET /api/v1/admin/mail/queue`, and `GET /api/v1/admin/mail/metrics` | Overview and metric queries |
| Admin port management | `GET /api/v1/admin/port-pools` and `GET /api/v1/admin/port-blocks` | Inspect configured pools and allocations |
| Admin jobs | `GET /api/v1/admin/jobs` and `GET /api/v1/admin/jobs/{job_id}` | Read Panel job metadata with `admin.jobs.read` |

### Example read request

With a customer session token already stored in the environment:

```bash
curl --fail-with-body --silent --show-error \
  --header "Authorization: Bearer ${EASYWI_TOKEN:?Set EASYWI_TOKEN first}" \
  --header 'Accept: application/json' \
  'https://panel.example.com/api/v1/customer/instances'
```

A successful response contains an `instances` array. Use each `id` for instance routes. The same request accepts a scoped API token with `games.inventory.read` and returns a paginated inventory. The fields and pagination rules for all scoped collections are in the [API token reference](tokens.md#listen-abrufen).

Scoped responses use `Cache-Control: private, no-store`. Use `next_offset` as the next request's `offset` when reading a paginated list. The standalone virtualization, TeamSpeak, contract, invoice, and admin job lists also paginate for Panel sessions.

## Responses and trace identifiers

Read the HTTP status first. A read commonly returns `200` with the endpoint's JSON object. A queued write commonly returns `202` and a job identifier in `job_id` or `data.job_id`. Follow the job endpoint until `succeeded`, `failed`, or `cancelled`. A `200` power response with `data.transition: false` means the instance is already in the requested state and has no job ID.

After a `202` power response, a scoped API token with `games.power.jobs.read` can poll the returned job ID until `data.terminal` is `true`. [Power job response and example](tokens.md#start--stopp--und-neustartaufträge-abfragen)

Core exceptions use an `error` object with a code, a message, trace identifiers, and details. Some controllers return `{"error":"…"}` or an object with `error_code` and `message`. Use the endpoint's documented shape and handle all relevant forms. The human-readable message may be localized. [Shared error schema](error-envelope.schema.yaml)

| HTTP status | Client action |
| --- | --- |
| `400` or `422` | Correct the JSON, input fields, or action. |
| `401` | Renew the session or verify the relevant service credential. |
| `403` | Verify role, scope, ownership, or a required CSRF token. |
| `404` | Verify the path, resource ID, and access to the resource. |
| `409` | Check the current resource or job state before deciding whether to repeat the request. |
| `429` | Respect `Retry-After` or a documented `retry_after` hint when present. |
| `5xx` | Preserve the response identifiers. After a timeout, check the operation state before repeating an action. |

Supply a UUID as `X-Request-ID` to trace one request, or use the ID supplied by the Panel. `X-Correlation-ID` groups related requests and jobs on endpoints that propagate it. The shared error response includes both identifiers in the body and headers. When the request has no valid correlation ID, the shared error response uses its request ID.

### Retries

Use bounded backoff for ordinary read requests with transient failures. Agent job polling can claim work. Retry signed Agent requests with a fresh timestamp, nonce, and signature. Treat a POST, PATCH, or DELETE as safe to replay only when its operation documents deduplication. Gameserver power requests can return an existing job when the action matches. A scoped token receives `409` without the job ID if the existing job has no matching owner and instance association.

Voice probe throttling can report `voice_rate_limited` or `voice_circuit_open`. Probe jobs can report `voice_query_rate_limited`, `voice_query_timeout`, `voice_query_banned`, `voice_query_auth_failed`, and `voice_query_failed`. Respect a retry hint when present.

## Versioning and verification

Prefer `/api/v1/` routes for new clients. Retained legacy routes can send `Deprecation` and `Sunset`. Additive changes are allowed within a major version. Breaking changes require a new major and migration guidance.

Update the relevant contract, test the actual controller or router, and add migration details for a deprecation. For changes to an OpenAPI contract:

```bash
python3 docs/api/scripts/validate_openapi.py docs/api/core-agent.v1.openapi.yaml
python3 docs/api/scripts/validate_openapi.py docs/api/openapi-mail-control-plane-v1.yaml
```

CI also checks changes to the Core–Agent contract against the base branch. See the [deutsche API-Übersicht](../../wiki/API-Dokumentation.md) or [English API overview](../../wiki/API-Dokumentation.en.md) for a shorter integration guide.
