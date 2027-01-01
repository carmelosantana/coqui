---
title: Coqui HTTP API
description: Complete REST API reference with all endpoints, authentication, SSE streaming, rate limiting, CORS, and safety documentation
---

# Coqui HTTP API

> **REPL-first**: The terminal REPL is Coqui's primary interface. The API provides the stable application-facing execution and inspection surface. User-facing read and monitoring workflows are documented here. Most loop, schedule, and config-editing control flows remain REPL-first or tool-driven, while launcher-managed API restarts are now exposed over HTTP with explicit restart-state metadata.

The Coqui HTTP API provides programmatic access to Coqui's AI agent capabilities. It enables headless operation, remote session management, and real-time streaming of agent responses via Server-Sent Events (SSE).

The API is built on ReactPHP and runs as a long-lived PHP process. It shares the same core engine as the terminal REPL but without any terminal I/O dependency.

> **Extending the API from a mod?** This document covers *consuming* the API. To *add* your own routes — authenticated or public — from an installed mod, see the [API features](TOOLKIT-EXTENSIBILITY.md#api-features) section of the toolkit extensibility guide.

## Changelog

- The `POST /api/v1/sessions/{id}/messages` SSE stream carries only `token`, `tool_call`, `tool_result`, `question`, a terminal `done` (the turn record), and an `error` frame when the stream itself fails. There is no `connected` or `complete` frame; the rich turn result is the `?stream=false` body. Frames carry `id:` cursors; `Last-Event-ID` or `?since` only filters frames older than the cursor. Every `POST` starts a new turn, so retrying a dropped stream reruns the prompt and its tools. Check `GET /sessions/{id}/turns` for the earlier turn before retrying.
- Session requests and filters use `persona_id`, not `persona`. `POST /api/v1/sessions` ignores `model`; set it with `PATCH`.
- `PATCH /api/v1/sessions/{id}` accepts only `title`, `pinned`, `status`, `model`, and `workspace`, rejects unknown fields with `422`, and honours `If-Match` (`409 version_conflict`).
- A persona-session conflict is `409 conflict` (there is no `persona_session_active` code). `GET /api/v1/sessions` returns a cursor page (`data`, `next_cursor`).
- Role, persona, artifact, schedule, and loop-definition lists are cursor pages (`data`, `next_cursor`); the old `roles`/`personas`/`artifacts`/`items`/`definitions` keys and `count` are gone.
- `POST`/`PATCH /api/v1/personas` take the strict CAP persona body (`avatar`, `model`, `allowed_roles`, `soul` …; no `description`) and return a `persona.json` object. `GET /api/v1/config/models` returns CAP model objects (`context_window`, `capabilities`, `tokenizer_hint`).
- `GET /api/v1/loops/{id}/live` returns the CAP `loop-live.json` snapshot, and `GET /api/v1/loops/{id}/iterations/{iterationId}` returns `{iteration, stages}`.
- Credential not-found is `404 not_found`; an unsupported restart is `409 conflict`.
- A stopped turn records a `cancelled` turn event instead of an `error` event reading `Task cancelled`.
- Added the Core turn-scoped answer path `POST /api/v1/sessions/{id}/turns/{turnId}/answer` (`submitTurnAnswer`): a client answers a turn's blocking `ask_user` question here after the `question` SSE frame (which now carries `data.question_id`), without the optional `questions` profile.
- Added structured questions: `GET /api/v1/sessions/{id}/questions`, `POST /api/v1/sessions/{id}/questions/{questionId}/answer`, and the `question` SSE turn-event (see [Questions](#questions) and [QUESTIONS.md](QUESTIONS.md)).
- Session objects no longer include `channel`/`channel_bound`; `session_origin` is never `channel`.

## Starting the Server

Use the launcher-managed entrypoint by default. The API is a required runtime for background tasks, schedules, and other long-lived features.

```bash
# Recommended default: full app (REPL + API)
coqui

# API only
coqui --api-only

# Listen on all interfaces (accessible from other devices on your network)
coqui --api-only --host 0.0.0.0

# Custom host and port
coqui --api-only --host 0.0.0.0 --port 3000

# With a specific config file
coqui --api-only --config /path/to/openclaw.json

# With CORS origins restricted
coqui --api-only --cors-origin "http://localhost:3000,https://app.example.com"

# Explicit launcher name
./bin/coqui --api-only --host 0.0.0.0

# Via environment variable
COQUI_API_HOST=0.0.0.0 coqui

# Via Make
make start
make api HOST=0.0.0.0 PORT=3000

# Docker (already binds to 0.0.0.0 inside the container)
make docker-start            # REPL + API
make docker-api PORT=3000    # API only
```

### CLI Options

| Option | Short | Default | Description |
|--------|-------|---------|-------------|
| `--port` | | `3300` | Port to listen on |
| `--host` | | `127.0.0.1` | Host to bind to. Use `0.0.0.0` for network access. Also configurable via `COQUI_API_HOST` env var |
| `--config` | `-c` | Workspace `openclaw.json` | Path to openclaw.json config |
| `--workdir` | | Current directory | Working directory (project root) |
| `--workspace` | | Config/default | Workspace directory (overrides config resolution). Also configurable via `COQUI_WORKSPACE` env var |
| `--unsafe` | | `false` | Disable script sanitization (dangerous). Also configurable via `COQUI_UNSAFE=true` |
| `--cors-origin` | | none without a key, `*` with one | Allowed CORS origins (comma-separated) |

## Authentication

When an API key is configured, all requests (except `GET /api/v1/health` and `OPTIONS`) must include the key in the `Authorization` header. An installed toolkit can add its own public routes, such as a webhook receiver, which also work without the key (see [TOOLKIT-EXTENSIBILITY.md](TOOLKIT-EXTENSIBILITY.md#api-features)).

```
Authorization: Bearer <your-api-key>
```

### Configuring the API Key

The server resolves the API key from these sources (first match wins):

1. `api.key` field in `openclaw.json`
2. `COQUI_API_KEY` environment variable
3. `COQUI_API_KEY` in the workspace `.env` file

If no key is found and the server is bound to a non-localhost address, the server **refuses to start**. When bound to `127.0.0.1` (the default), the server starts without a key and allows unauthenticated access. In that mode it only answers requests addressed to a loopback `Host` and refuses browser requests from origins not listed with `--cors-origin` (see [CORS](#cors)). Any local process can still use it, so set a key on shared machines.

To generate an API key, run `coqui setup` or set `COQUI_API_KEY` in your workspace `.env` file.

### Error Responses

Unauthenticated requests receive:

```json
{
  "error": "Missing Authorization header",
  "code": "unauthorized"
}
```

## Network Access

By default, the API server binds to `127.0.0.1` (localhost only). To access the API from other devices on your network — such as a phone, tablet, or another computer — bind to all interfaces:

```bash
# Any of these methods work:
coqui --api-only --host 0.0.0.0
coqui --host 0.0.0.0
COQUI_API_HOST=0.0.0.0 coqui
make api HOST=0.0.0.0
```

Once running, the API is reachable at `http://<your-machine-ip>:3300` from any device on the same network.

### Host Resolution Priority

The bind address is resolved in this order:

1. `--host` CLI flag (highest priority)
2. `COQUI_API_HOST` environment variable
3. Default: `127.0.0.1`

### Security Considerations

Exposing the API to the network means any device on that network can reach it. Follow these practices:

- **API key is mandatory for network access.** When binding to `0.0.0.0`, the server refuses to start without an API key. Generate one with `coqui setup` or set `COQUI_API_KEY` in your `.env` file.
- **Use a strong API key.** Avoid short or easily guessable keys. The setup wizard generates a cryptographically random key.
- **Restrict CORS origins.** Use `--cors-origin` to limit which domains can make browser-based requests: `--cors-origin "http://192.168.1.100:3380"`
- **Configure your firewall.** Only expose port 3300 (or your chosen port) to trusted networks. Do not expose it to the public internet without additional protection.
- **Coqui does not handle TLS/SSL.** All traffic is unencrypted HTTP. For production or internet-facing deployments, place a reverse proxy (nginx, Caddy, Traefik) in front of Coqui to terminate TLS.
- **Rate limiting is active.** The built-in rate limiter (30 requests/minute per IP by default) helps prevent abuse. Configure it in `openclaw.json` under `api.rateLimit`.

### Example: Reverse Proxy with Caddy

For HTTPS access from outside your local network, use a reverse proxy:

```
# Caddyfile
coqui.example.com {
    reverse_proxy localhost:3300
}
```

Caddy automatically provisions TLS certificates via Let's Encrypt.

## Base URL

All endpoints are prefixed with `/api`. The default base URL is:

```
http://127.0.0.1:3300
```

When bound to `0.0.0.0`, use your machine's IP address from other devices:

```
http://192.168.1.100:3300
```

## Content Type

Most request bodies must be JSON with `Content-Type: application/json`.
The content upload endpoint takes `Content-Type: multipart/form-data` or a raw binary body typed by its own `Content-Type`; it is the one route exempt from [Content-Type Enforcement](#content-type-enforcement).
All responses return `Content-Type: application/json` unless noted otherwise (SSE streams use `text/event-stream`, file downloads use the file's MIME type).

## Error Format

All error responses use a consistent envelope:

```json
{
  "error": "Human-readable error description",
  "code": "machine_readable_code"
}
```

The `code` field is a stable machine-readable string that clients can branch on without parsing the `error` message. Some errors include an additional `details` field with structured context.

**Error codes:**

| Code | HTTP Status | Description |
|------|-------------|-------------|
| `not_found` | 404 | Resource not found |
| `session_not_found` | 404 | Session does not exist |
| `turn_not_found` | 404 | Turn does not exist |
| `role_not_found` | 404 | Role does not exist |
| `content_not_found` | 404 | No content blob for that `content_ref` |
| `question_not_found` | 404 | Question does not exist in this session |
| `validation_error` | 400 | Invalid input data. Strict bodies (for example `PATCH /api/v1/sessions/{id}`) return it with `422` |
| `missing_field` | 400 | Required field not provided |
| `invalid_format` | 400 | Field value has wrong format |
| `question_invalid_answer` | 422 | Answer is not valid for this question |
| `conflict` | 409 | Request conflicts with current state, including an active persona session that needs confirmed closure |
| `agent_busy` | 409 | Session already has an active agent run |
| `group_session_active` | 409 | A group session with the requested composition is already active and the client must confirm closure before forcing a fresh composition session |
| `role_builtin` | 409 | Cannot modify a built-in role |
| `role_reserved` | 409 | Cannot create a role with a reserved name |
| `session_closed` | 409 | Session is closed and read-only; mutating session-scoped requests are rejected |
| `version_conflict` | 409 | The `If-Match` version is stale |
| `unauthorized` | 401 | Missing or invalid API key |
| `forbidden` | 403 | Access denied |
| `rate_limited` | 429 | Too many requests |
| `payload_too_large` | 413 | Request body exceeds size limit |
| `unsupported_media_type` | 415 | Content-Type must be application/json |
| `internal_error` | 500 | Internal server error |

This is the full set (`src/Api/ApiErrorCode.php`). The listed status is the default; a handler may override it, as noted.

## Client Workflow

Use this document as the canonical HTTP API reference. The current API is best suited for three client patterns:

1. Create or resume a session.
2. Send prompts over SSE for live progress, or use `?stream=false` for a blocking JSON response.
3. Inspect session state, turns, tasks, artifacts, projects, schedules, loops, and server status through read-oriented endpoints.

### Conversation Model

- **Session** — the durable conversation container.
- **Turn** — one prompt/response cycle within a session.
- **Message** — the stored user, assistant, and tool records produced during a turn.

### Recommended Integration Flow

1. If your client exposes personalities, call `GET /api/v1/personas` first.
2. Prefer `POST /api/v1/sessions/resolve` for sticky app sessions, or `POST /api/v1/sessions` when you explicitly need a fresh conversation.
3. Upload files with `POST /api/v1/sessions/{id}/files` before sending a prompt when the turn needs images or document context.
4. Call `POST /api/v1/sessions/{id}/messages` to send prompts.
5. Prefer SSE for interactive clients so you can surface text tokens, tool calls, questions, and the final turn record in real time.
6. Use `GET /api/v1/sessions/{id}/messages`, `GET /api/v1/sessions/{id}/turns`, and the read-oriented inspection endpoints for history, audit, and runtime visibility.

### Streaming vs Blocking

- Default behavior is `text/event-stream`: `token`, `tool_call`, `tool_result`, and `question` frames, then one terminal `done` frame carrying the turn record. There is no handshake frame.
- Add `?stream=false` when your client wants one blocking JSON response with the full turn result (usage, context, file edits, errors) instead of incremental updates.
- Only one active run is allowed per session; concurrent prompts to the same session return `409 agent_busy`.

### Concurrency Rules

Coqui can process different sessions concurrently, but only one active run is allowed per session.

- Session A and Session B can both run at the same time.
- Session A cannot accept a second prompt until its current turn completes.
- Busy-session collisions return `409` with code `agent_busy`.

Client recommendation:

1. Treat each session as a serialized conversation lane.
2. Queue prompts per session on the client side.
3. Use separate sessions for separate conversations or tabs.

### File Upload Workflow

Use session file uploads when your client needs to attach images or documents to a prompt.

1. Upload via `POST /api/v1/sessions/{id}/files`.
2. Capture the returned `content_ref` from the `content.json` response.
3. Reference that blob when sending a message (typed `attachments[]` of `{content_ref, mime_type}`).

## Endpoints

### Health

#### `GET /api/v1/health`

Liveness check. Does **not** require authentication.

`workspace_id` and `database_id` are short path fingerprints. `active_tasks`/`pending_tasks`, `schedules`, and `restart` appear only when the matching manager is running.

**Response `200`**

```json
{
  "status": "ok",
  "version": "dev",
  "uptime_seconds": 3421,
  "active_sessions": 1,
  "workspace_id": "3f2a9c1d8e7b6a50",
  "database_id": "9b8c7d6e5f4a3b21",
  "managers": {
    "tasks": { "available": true, "ready": true, "last_tick_at": "2026-04-22T21:56:20Z" },
    "loops": { "available": true, "ready": true, "last_tick_at": "2026-04-22T21:56:20Z", "last_reconcile_at": "2026-04-22T21:55:00Z" }
  },
  "active_tasks": 0,
  "pending_tasks": 0,
  "schedules": {
    "total": 2,
    "enabled": 1,
    "disabled": 1,
    "total_runs": 14,
    "next_run_at": "2026-04-23T08:00:00Z"
  },
  "restart": {
    "required": false,
    "reason": null,
    "source": null,
    "required_at": null,
    "context": [],
    "supported": true,
    "managed_by_launcher": true,
    "pid": 21093,
    "started_at": "2026-04-22T20:59:23Z"
  }
}
```

### Sessions

A session is a persistent conversation context. Messages and turns are scoped to a session.

Persona-scoped sessions enforce a single active interactive conversation per persona. `POST /api/v1/sessions/resolve` keeps the newest active persona-scoped session and archives/closes older duplicates automatically. `POST /api/v1/sessions` remains the fresh-conversation endpoint, but when a persona-scoped session is already active it returns `409 conflict` until the client explicitly confirms closure of that active persona-scoped session.

Group sessions are orchestrator-managed interactive sessions identified by a normalized member composition. Create or resolve them by setting `group_enabled=true` and passing a `members` array. `POST /api/v1/sessions/resolve` reuses the active group session for the same member composition, while `POST /api/v1/sessions` forces a fresh one and returns `409 group_session_active` unless the client explicitly confirms closure of the conflicting active composition.

Session lifecycle fields have distinct meanings:

- `closed` is the mutability state. Closed sessions are terminal and read-only: prompts, message deletion, file uploads/deletes, project reassignment, session metadata updates, and session-bound task or loop attachment are rejected with `409 session_closed`.
- `archived` is the discovery state. Archived sessions are hidden from active listings by default but remain fully inspectable through the read endpoints.
- In the current persona-rollover flow, archived sessions are also closed. A session may be closed without being archived if Coqui needs a terminal but still explicitly visible record.
- `PATCH` with `status: "archived"` archives without closing, so the session stays writable. `status: "closed"` closes without archiving. A closed session cannot be reopened through `PATCH`, because closed sessions reject it with `409 session_closed`.

Hidden sessions are internal execution lanes for background work. They are excluded from session listings and other user-facing session inspection endpoints even when a client already knows the raw session ID. Visible session payloads now include a derived `session_origin` label: `user` for ordinary interactive sessions. Hidden background sessions resolve internally as `background` but are not returned by the user-facing session endpoints.

#### Session object

Session endpoints return the stored session row. Its fields are:

| Field | Type | Description |
|-------|------|-------------|
| `id` | string | Session ID |
| `persona_id` | string or `null` | Owning persona; `null` for sessions without a persona and for group sessions |
| `model_role` | string | Role the session runs as |
| `model` | string or `null` | Model override; `null` means inherit from the role |
| `title` | string or `null` | Session title |
| `active_project_id` | string or `null` | Active project, if any |
| `kind` | string | `chat` or `loop_workscope` |
| `pinned` | bool | Pinned flag |
| `workspace` | string or `null` | Rooted workspace path, if set |
| `version` | int | Optimistic-concurrency version; each applied `PATCH` adds one |
| `status` | string | `active`, `closed`, or `archived` |
| `is_closed`, `is_archived` | int | Raw lifecycle flags (`0`/`1`) |
| `closed_at`, `archived_at`, `closure_reason` | string or `null` | Lifecycle metadata |
| `session_type` | string | `interactive` or `group` |
| `visibility` | string | Always `visible` on these endpoints |
| `session_origin` | string | `user` for surfaced sessions |
| `group_enabled` | int | `1` for group sessions |
| `group_composition_key`, `group_max_rounds` | string/int or `null` | Group settings |
| `group_member_count` | int | Number of group members |
| `group_members` | object[] | Group roster as `{persona_id, order, joined_at}` |
| `members` | string[] | Owner persona plus group members. Only on `GET /api/v1/sessions` and `GET /api/v1/sessions/{id}` |
| `token_count` | int | Cumulative tokens |
| `created_at`, `updated_at` | string | Timestamps |

#### `GET /api/v1/sessions`

List sessions, ordered by most recently updated.

This endpoint is user-facing and only returns surfaced sessions (`visibility = visible`). Hidden background sessions such as scheduled, loop, and task execution lanes are intentionally excluded.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `limit` | int | `50` | Page size (capped at 100) |
| `cursor` | string | unset | `next_cursor` from the previous page |
| `status` | string | `"active"` | Filter by lifecycle state: `active`, `closed`, `archived`, or `all` |
| `include_closed` | bool | `false` | Legacy alias for `status=all` when `status` is omitted |
| `persona_id` | string | unset | Filter by persona scope. Use a persona name like `caelum`, or `none` for sessions without a persona |

The server pages over the 200 most recently updated sessions that match.

**Response `200`**

```json
{
  "data": [
    {
      "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "model_role": "orchestrator",
      "model": "openai/gpt-5",
      "title": "Refactor auth",
      "persona_id": "caelum",
      "active_project_id": null,
      "kind": "chat",
      "pinned": false,
      "workspace": null,
      "version": 3,
      "created_at": "2026-02-16T14:30:00+00:00",
      "updated_at": "2026-02-16T15:45:12+00:00",
      "token_count": 12450,
      "visibility": "visible",
      "group_enabled": 0,
      "group_composition_key": null,
      "group_max_rounds": null,
      "is_closed": 0,
      "is_archived": 0,
      "closed_at": null,
      "archived_at": null,
      "closure_reason": null,
      "group_member_count": 0,
      "session_type": "interactive",
      "session_origin": "user",
      "status": "active",
      "group_members": [],
      "members": ["caelum"]
    }
  ],
  "next_cursor": null,
  "status": "active",
  "persona_id": null,
  "counts": {
    "active": 1,
    "closed": 3,
    "archived": 3,
    "total": 4
  }
}
```

`persona_id` echoes the filter (`"none"` for the no-persona filter, `null` when unfiltered). `counts` covers all surfaced sessions, not just this page. An unknown persona or status returns `400 validation_error`.

Use `GET /api/v1/sessions?status=archived` to browse historical conversations without making them active again. Once you have a session ID, the normal read endpoints such as `GET /api/v1/sessions/{id}`, `GET /api/v1/sessions/{id}/messages`, and `GET /api/v1/sessions/{id}/turns` continue to work for archived history.

Use `GET /api/v1/sessions?persona_id=caelum&status=all` to browse a single persona scope, or `GET /api/v1/sessions?persona_id=none&status=all` to browse only sessions without a persona.

#### `POST /api/v1/sessions`

Create a new session.

This endpoint always creates a fresh session. For REPL-style "resume the last active interactive session for this scope or create one" behavior, use `POST /api/v1/sessions/resolve`.

**Request Body**

```json
{
  "model_role": "orchestrator",
  "persona_id": "caelum",
  "confirm_close_active_persona_session": true
}
```

Group-session requests use the same endpoint with a group scope instead of `persona_id`:

```json
{
  "group_enabled": true,
  "members": ["caelum", "nova"],
  "group_max_rounds": 4,
  "confirm_close_active_group_session": true
}
```

| Field | Type | Required | Default | Description |
|-------|------|----------|---------|-------------|
| `model_role` | string | No | `"orchestrator"` | Role to resolve the model from config. Must be a known role the persona allows. |
| `persona_id` | string | No | `null` | Personality persona name. Must match a `personas/{name}/soul.md` in the workspace. |
| `group_enabled` | bool | No | `false` | When `true`, create a group session instead of a single-persona session or one without a persona. Group sessions must use the `orchestrator` role and cannot take `persona_id`. |
| `members` | array<string> | When `group_enabled=true` | — | Group member persona names. At least two, unique, known personas. Rejected when `group_enabled` is not `true`. |
| `group_max_rounds` | int | No | `3` | Max same-turn coordination rounds for a group session. Minimum `1`. |
| `confirm_close_active_persona_session` | bool | No | `false` | Required when `persona_id` already has an active interactive session and the client explicitly wants to close/archive it before starting a fresh one |
| `confirm_close_active_group_session` | bool | No | `false` | Required when the requested group composition already has another active interactive session and the client explicitly wants to close/archive it before forcing a fresh one |

The model is always resolved from the role. A `model` field is ignored here; set it afterwards with `PATCH /api/v1/sessions/{id}`.

Create and resolve responses are the [session object](#session-object) plus:

- `created`: whether this request created a new session or reused an existing one
- `closed_session_ids`: any older conflicting sessions that were closed/archived as part of the operation

**Response `201`**

```json
{
  "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "model_role": "orchestrator",
  "model": "openai/gpt-5",
  "title": null,
  "persona_id": "caelum",
  "active_project_id": null,
  "kind": "chat",
  "pinned": false,
  "workspace": null,
  "version": 1,
  "status": "active",
  "session_type": "interactive",
  "group_members": [],
  "token_count": 0,
  "created": true,
  "closed_session_ids": []
}
```

The example is trimmed; the full field set is in [Session object](#session-object). A group session carries `group_enabled: 1`, its `group_composition_key`, `group_max_rounds`, and `group_members` entries such as `{"persona_id": "caelum", "order": 0, "joined_at": "..."}`.

**Response `409`** — active persona-scoped session must be confirmed first:

```json
{
  "error": "Persona \"caelum\" already has an active session. Confirm closure before starting or reassigning a fresh session.",
  "code": "conflict",
  "details": {
    "persona_id": "caelum",
    "active_session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "active_session_count": 1,
    "confirm_field": "confirm_close_active_persona_session"
  }
}
```

**Response `409`** — active group session must be confirmed first:

```json
{
  "error": "An active group session already exists for this exact member composition. Confirm closure before creating or editing into a duplicate group.",
  "code": "group_session_active",
  "details": {
    "group_composition_key": "caelum|nova",
    "members": ["caelum", "nova"],
    "active_session_id": "b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6",
    "active_session_count": 1,
    "confirm_field": "confirm_close_active_group_session"
  }
}
```

**Response `400`** — Unknown role:

```json
{
  "error": "Unknown role \"nonexistent\". Use GET /api/v1/config/roles to see available roles.",
  "code": "validation_error"
}
```

#### `POST /api/v1/sessions/resolve`

Resolve the latest interactive session for a scope, or create one if none exists.

This mirrors REPL startup behavior:

- Omit `persona_id` to target the no-persona interactive session pool.
- Pass `persona_id` to target a persona-specific interactive session pool.
- Hidden worker sessions are excluded from ordinary reuse.
- If multiple active interactive sessions exist for the same persona, Coqui keeps the newest one and archives/closes the older duplicates before responding.

**Request Body**

```json
{
  "model_role": "orchestrator",
  "persona_id": "caelum"
}
```

Group-session resolve requests use the same endpoint:

```json
{
  "group_enabled": true,
  "members": ["caelum", "nova"],
  "group_max_rounds": 4
}
```

| Field | Type | Required | Default | Description |
|-------|------|----------|---------|-------------|
| `model_role` | string | No | `"orchestrator"` | Role used only when a new session must be created. A reused session keeps its role unless the persona no longer allows it, in which case it falls back to `orchestrator`. |
| `persona_id` | string | No | `null` | Personality persona scope. Omit to resolve the no-persona session pool. |
| `group_enabled` | bool | No | `false` | When `true`, resolve the group-session pool for the supplied member composition. |
| `members` | array<string> | When `group_enabled=true` | — | Group member persona names. Order is normalized, so the same set resolves the same active session. |
| `group_max_rounds` | int | No | `3` | Used only when a new group session must be created. Existing sessions keep their stored round cap. |

**Response `200`** — existing session reused. **Response `201`** — new session created. Both bodies are the [session object](#session-object) plus `created` and `closed_session_ids`, as for `POST /api/v1/sessions`:

```json
{
  "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "persona_id": "caelum",
  "status": "active",
  "created": false,
  "closed_session_ids": ["f0e1d2c3b4a5968778695a4b3c2d1e0f"]
}
```

(Trimmed to the fields that matter here.)

#### `GET /api/v1/sessions/{id}`

Returns one surfaced session as a [session object](#session-object), including `members` and the full `group_members` roster. Hidden background sessions are treated as not found on this user-facing endpoint.

**Response `200`**

```json
{
  "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "model_role": "orchestrator",
  "model": "openai/gpt-5",
  "title": "Refactor auth",
  "persona_id": "caelum",
  "active_project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "kind": "chat",
  "pinned": false,
  "workspace": null,
  "version": 3,
  "status": "active",
  "is_closed": 0,
  "is_archived": 0,
  "closed_at": null,
  "archived_at": null,
  "closure_reason": null,
  "session_type": "interactive",
  "session_origin": "user",
  "group_members": [],
  "members": ["caelum"],
  "created_at": "2026-02-16T14:30:00+00:00",
  "updated_at": "2026-02-16T15:45:12+00:00",
  "token_count": 12450
}
```

(Trimmed; see [Session object](#session-object) for every field.)

#### `GET /api/v1/sessions/{id}/summary`

Return a compact dashboard view for a session without fetching every child collection separately.

**Response `200`**

```json
{
  "session": {
    "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "persona_id": "caelum",
    "status": "active"
  },
  "counts": {
    "messages": {
      "total": 24,
      "active": 18,
      "summarized": 6
    },
    "turns": 4,
    "child_runs": 2,
    "tasks": {
      "total": 3,
      "by_status": {
        "completed": 2,
        "failed": 1
      }
    },
    "artifacts": {
      "total": 2,
      "persistent": 1,
      "by_type": {
        "code": 1,
        "plan": 1
      }
    }
  },
  "latest_turn": {
    "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
    "turn_number": 4,
    "status": "completed",
    "content": "Summary complete",
    "tools_used": ["read_file", "apply_patch"],
    "created_at": "2026-02-16T15:43:00+00:00",
    "completed_at": "2026-02-16T15:45:12+00:00"
  },
  "latest_message_at": "2026-02-16T15:45:12+00:00",
  "latest_task_at": "2026-02-16T15:44:20+00:00",
  "latest_activity_at": "2026-02-16T15:45:12+00:00"
}
```

`session` is the full stored [session object](#session-object) (without `members`) and `latest_turn` is a full [turn record](#get-apiv1sessionsidturns); both are trimmed here. `persistent` counts artifacts linked to a project.

**Response `404`**

```json
{
  "error": "Session not found",
  "code": "session_not_found"
}
```

#### `PATCH /api/v1/sessions/{id}`

Update session metadata. Persona, role, and group settings are fixed after creation; use the member endpoints below for group rosters.

Closed sessions are read-only. This endpoint returns `409 session_closed` when clients try to modify them.

**Request Body**

```json
{
  "title": "My refactoring session",
  "pinned": true,
  "model": "anthropic/claude-sonnet-4"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `title` | string | No | New session title (cannot be empty) |
| `pinned` | bool | No | Pin or unpin the session |
| `status` | string | No | `active`, `archived`, or `closed` (see the lifecycle notes above) |
| `model` | string or `null` | No | Model override. `null` clears it so the session inherits from its role |
| `workspace` | string or `null` | No | Rooted workspace. Must be an existing directory inside the Coqui workspace or a read-write mount. `null` or `""` clears it |

Send at least one field. Any other key, an empty body, or a body that is not a JSON object returns `422 validation_error`. An unknown key reads `Unexpected field(s): …` with `details.unexpected_fields`.

Send `If-Match: <version>` (the session's `version`, optionally quoted or `W/`-prefixed) to guard the write. A stale version returns `409 version_conflict` with `details: {expected, actual}` and changes nothing. Each applied `PATCH` increments `version` by one.

**Response `200`**

Returns the updated stored [session object](#session-object) (without `members`):

```json
{
  "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "model_role": "orchestrator",
  "model": "anthropic/claude-sonnet-4",
  "title": "My refactoring session",
  "pinned": true,
  "version": 4,
  "status": "active",
  "updated_at": "2026-02-16T15:45:12+00:00"
}
```

(Trimmed.)

**Response `422`** — empty title:

```json
{
  "error": "title cannot be empty",
  "code": "validation_error",
  "details": { "field": "title" }
}
```

**Response `404`**

```json
{
  "error": "Session not found",
  "code": "session_not_found"
}
```

#### `GET /api/v1/sessions/{id}/members`

Return the normalized member list for a group session. A non-group session returns `400 validation_error`.

**Response `200`**

```json
{
  "session_id": "b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5e6",
  "group_enabled": true,
  "group_composition_key": "caelum|nova",
  "group_max_rounds": 4,
  "members": [
    {
      "persona_id": "caelum",
      "order": 0,
      "joined_at": "2026-02-16T14:30:00+00:00"
    },
    {
      "persona_id": "nova",
      "order": 1,
      "joined_at": "2026-02-16T14:30:00+00:00"
    }
  ],
  "count": 2
}
```

#### `PUT /api/v1/sessions/{id}/members`

Replace the full member list for an existing group session.

**Request Body**

```json
{
  "members": ["caelum", "iris"],
  "confirm_close_active_group_session": true
}
```

#### `POST /api/v1/sessions/{id}/members`

Add one member to an existing group session. Adding an existing member returns `409 conflict`.

**Request Body**

```json
{
  "persona_id": "iris",
  "confirm_close_active_group_session": true
}
```

#### `DELETE /api/v1/sessions/{id}/members/{persona}`

Remove one member from an existing group session. Removing a non-member returns `404 not_found`; a group must keep at least two members (`400 validation_error`). An optional JSON body may carry `confirm_close_active_group_session`.

For the mutating member endpoints, the response body is the updated stored [session object](#session-object). If the requested membership change would collide with another active group session composition, Coqui returns `409 group_session_active` until the client confirms closure with `confirm_close_active_group_session=true`. Closed sessions return `409 session_closed`.

#### `DELETE /api/v1/sessions/{id}`

Delete a session and all its associated data. Session-only artifact files are removed with it.

**Response `200`**

```json
{
  "deleted": true,
  "id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6"
}
```

A session that owns project-linked artifacts returns `409 conflict` (`Session has project-linked artifacts. Detach them from the project first.`) and nothing is deleted. Closed sessions return `409 session_closed`.

#### `GET /api/v1/sessions/{id}/project`

Get the session's active project, if one is set. This route and `PATCH /api/v1/sessions/{id}/project` are registered only when the server has a project store, which a normal boot provides.

**Response `200`**

```json
{
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "active_project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "project": {
    "id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "title": "Career Ops",
    "slug": "career-ops",
    "status": "active"
  }
}
```

`project` is the stored project record (trimmed here), or `null` when none is active.

#### `PATCH /api/v1/sessions/{id}/project`

Set or clear the session's active project.

**Request Body**

```json
{
  "project_slug": "career-ops"
}
```

Alternative clear form:

```json
{
  "clear": true
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `project_id` | string | No | Project ID to activate |
| `project_slug` | string | No | Project slug to activate |
| `clear` | bool | No | Clear the active project instead of setting one |

Provide exactly one of `project_id`, `project_slug`, or `clear=true`. Combining them returns `400 validation_error`; providing none returns `400 missing_field`; an unknown project returns `404 not_found`. The response has the same shape as `GET`.

Closed sessions are read-only. This endpoint returns `409 session_closed` when clients try to modify them.

#### Conversation Summarization

Compress older conversation history into a concise summary, preserving recent turns and workflow state (artifacts).

**Request Body**

```json
{
  "keep_recent": 10,
  "focus": "database migration"
}
```

Conversation summarization is currently REPL-first and agent-tool driven. The HTTP API does not expose a summarize endpoint in the current router.

#### `GET /api/v1/sessions/{id}/messages`

Reads message history for one surfaced session. Hidden background sessions are treated as not found on this user-facing endpoint.

List all messages in a session, ordered chronologically. `tool_calls` is the stored JSON string (or `null`). `attachments` lists the typed `{content_ref, mime_type}` references sent with the message and is `[]` when there are none.

**Response `200`**

```json
{
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "messages": [
    {
      "id": "m1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "turn_id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "role": "user",
      "content": "List the files in the current directory",
      "tool_calls": null,
      "tool_call_id": null,
      "actor_name": null,
      "actor_role": null,
      "created_at": "2026-02-16T14:30:05+00:00",
      "attachments": []
    },
    {
      "id": "m2a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "turn_id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "role": "assistant",
      "content": "I'll list the files for you.",
      "tool_calls": "[{\"id\":\"call_abc\",\"name\":\"list_dir\",\"arguments\":{\"path\":\".\"}}]",
      "tool_call_id": null,
      "actor_name": null,
      "actor_role": null,
      "created_at": "2026-02-16T14:30:07+00:00",
      "attachments": []
    },
    {
      "id": "m3a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "turn_id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "role": "tool",
      "content": "README.md\nsrc/\ntests/\ncomposer.json",
      "tool_calls": null,
      "tool_call_id": "call_abc",
      "actor_name": null,
      "actor_role": null,
      "created_at": "2026-02-16T14:30:08+00:00",
      "attachments": []
    }
  ],
  "count": 3
}
```

#### `POST /api/v1/sessions/{id}/messages`

Send a prompt to the agent. This is the **core endpoint** for interacting with Coqui.

By default, the response is a **Server-Sent Event (SSE) stream** that delivers text tokens, tool calls, tool results, and questions as the agent works, then the final turn record. Append `?stream=false` for a blocking JSON response with the full turn result.

To stop a turn, close the connection (this also applies to `?stream=false`). The server sends `SIGTERM` to the turn's `turn:run` process, which stops between streamed chunks. The turn process is marked `failed` with error `Cancelled via SIGTERM`, a `cancelled` turn event is stored, and the stored `complete` result carries `error: "Cancelled"`. The `turns` row is finalized with status `cancelled`.

**Request Body**

```json
{
  "prompt": "What files are in the src directory?",
  "attachments": [{ "content_ref": "f1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6", "mime_type": "image/png" }]
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `prompt` | string | Yes | The user prompt to send to the agent |
| `attachments` | object[] | No | Typed `attachment.json` references (`{content_ref, mime_type}`) to content-addressed blobs from prior uploads (see [Files](#files)) |

When `attachments` are provided, each `content_ref` is resolved from the content-addressed store and attached to the message. Image blobs (JPEG, PNG, GIF, WebP) are sent to the LLM as vision content. Text and document blobs are read and injected as context blocks in the prompt. An unknown `content_ref` is rejected with `404 content_not_found`; an entry without a string `content_ref` is rejected with `400 validation_error`.

Closed sessions reject new prompts with `409 session_closed`. The same read-only guard also applies to message deletion and the other session-scoped mutation endpoints. This gives clients a clean handoff state after a persona-scoped conversation has been archived and closed.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `stream` | string | `"true"` | Set to `"false"` for a blocking JSON response |
| `since` | string | unset | SSE cursor; the stream sends only frames after it. `since_id` is a legacy alias. The `Last-Event-ID` header takes precedence over both |

**Response `200` (SSE Stream)**

The response uses `Content-Type: text/event-stream`. Each frame follows the SSE format:

```
id: <cursor>
event: <event_type>
data: <json_payload>

```

Frames are separated by a blank line. `id` is an opaque cursor (a zero-padded event number). The stream ends after the `done` frame and the connection closes.

A client can send the last `id` it saw as `Last-Event-ID` (or `?since=`) and the server sends only frames after it. Every `POST` still starts a new turn, so this does not reattach to a turn that is already running.

Session title generation is queued after the interactive turn completes. The live SSE stream is not kept open for title generation, so clients should treat session titles as eventually consistent and refresh session detail later if they need the generated title.

**SSE Event Types**

| Event | Description | Data Shape |
|-------|-------------|------------|
| `token` | Streaming text token from the model | `{"text": "token"}` |
| `tool_call` | Agent is calling a tool | `{"name": "list_dir", "tool_call_id": "call_abc", "arguments": {"path": "."}}`. `tool_call_id` and `arguments` are omitted when absent; `arguments` is always an object |
| `tool_result` | Tool execution completed | `{"tool_call_id": "call_abc", "result": "..."}`. `result` is the tool output, cut to 2,000 characters. Results with no `tool_call_id` are not sent |
| `question` | Agent asked the user a structured question (see [Questions](#questions)); the turn suspends until it is answered | `{"question_id": "q_ab12cd", "prompt": "...", "options": [{"value": "staging"}], "suggested": "staging"}`. Only `question_id` is always present. Answer it via `POST /sessions/{id}/turns/{turnId}/answer`. |
| `done` | Terminal frame. The turn record | See below |
| `error` | Terminal frame, sent only when the server fails to read the turn's events | `{"error": "The agent turn stream failed", "code": "internal_error"}` (may carry `details`) |

Nothing else reaches this stream. Reasoning, iterations, batches, child agents, reviews, warnings, budget warnings, summaries, memory extraction, notifications, loop events, group lifecycle events, agent errors, and cancellations are stored as turn events only. Read them from [`GET /api/v1/sessions/{id}/turns/{turnId}/events`](#get-apiv1sessionsidturnsturnidevents) after the turn, or use `?stream=false` for the full result.

**`done` Event Data**

The `done` frame carries the turn record:

```json
{
  "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "actor_persona_id": null,
  "turn_number": 1,
  "user_prompt": "What files are in the src directory?",
  "response_text": "Here are the directories inside `src/`: ...",
  "prompt_tokens": 1250,
  "completion_tokens": 340,
  "total_tokens": 1590,
  "iterations": 2,
  "duration_ms": 4521,
  "tools_used": ["list_dir"],
  "status": "completed",
  "created_at": "2026-02-16T14:30:05Z",
  "completed_at": "2026-02-16T14:30:10Z",
  "model": "openai/gpt-5"
}
```

| Field | Type | Description |
|-------|------|-------------|
| `id`, `session_id` | string | Turn and session IDs |
| `actor_persona_id` | string or `null` | Persona that ran the turn |
| `turn_number` | int | Position in the session |
| `user_prompt` | string | The prompt |
| `response_text` | string or `null` | Final response. On a failed turn this holds the error text |
| `prompt_tokens`, `completion_tokens`, `total_tokens` | int | Token usage |
| `iterations` | int | Model loop iterations |
| `duration_ms` | int | End-to-end execution time |
| `tools_used` | string[] or `null` | Unique tool names; `null` when none |
| `status` | string | `running`, `completed`, `failed` (a provider failure, a thrown run, or a crashed `turn:run` process), or `cancelled` (a Stop) |
| `created_at`, `completed_at` | string | UTC timestamps; `completed_at` may be `null` |
| `model` | string | Omitted when unknown |

**Example SSE Stream**

```
id: 00000000000000000003
event: tool_call
data: {"name":"list_dir","tool_call_id":"call_abc","arguments":{"path":"src"}}

id: 00000000000000000004
event: tool_result
data: {"tool_call_id":"call_abc","result":"Agent/\nApi/\nCommand/\nConfig/\n"}

id: 00000000000000000006
event: token
data: {"text":"Here"}

id: 00000000000000000007
event: token
data: {"text":" are the directories inside `src/`: ..."}

id: 00000000000000000010
event: done
data: {"id":"t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6","session_id":"a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6","actor_persona_id":null,"turn_number":1,"user_prompt":"What files are in the src directory?","response_text":"Here are the directories inside `src/`: ...","prompt_tokens":1250,"completion_tokens":340,"total_tokens":1590,"iterations":2,"duration_ms":4521,"tools_used":["list_dir"],"status":"completed","created_at":"2026-02-16T14:30:05Z","completed_at":"2026-02-16T14:30:10Z","model":"openai/gpt-5"}

```

Cursor gaps are normal: stored events that are not sent (such as `iteration`) still use event numbers.

**Response `200` (Blocking JSON — `?stream=false`)**

When streaming is disabled, the server blocks until the agent completes and returns the full turn result. This is the same object the turn stores as its internal `complete` event:

```json
{
  "content": "Here are the files in the src directory...",
  "iterations": 2,
  "prompt_tokens": 1250,
  "completion_tokens": 340,
  "total_tokens": 1590,
  "duration_ms": 4521,
  "tools_used": ["list_dir"],
  "child_agent_count": 0,
  "restart_requested": false,
  "iteration_limit_reached": false,
  "budget_exhausted": false,
  "context_usage": {
    "max_tokens": 128000,
    "reserved_tokens": 8192,
    "used_tokens": 24500,
    "usage_percent": 20.4,
    "available_tokens": 95308,
    "effective_budget": 119808,
    "breakdown": {
      "system": 5000,
      "memory": 1200,
      "user": 800,
      "assistant": 7000,
      "tool": 9000,
      "summary": 1500
    }
  },
  "file_edits": [
    {
      "file_path": "/workspace/src/Example.php",
      "operation": "update"
    }
  ],
  "actor_responses": null,
  "error": null,
  "review_feedback": null,
  "review_approved": null,
  "background_tasks": {
    "agents": [
      {
        "id": "task_123",
        "status": "running",
        "title": "Refactor auth",
        "role": "coder",
        "started_at": "2026-04-21T12:00:00+00:00",
        "created_at": "2026-04-21T11:59:30+00:00"
      }
    ],
    "tools": [],
    "total_count": 1
  }
}
```

| Field | Type | Description |
|-------|------|-------------|
| `content` | string | Final response text |
| `iterations` | int | Total model loop iterations used by the turn |
| `duration_ms` | int | End-to-end execution time in milliseconds |
| `prompt_tokens` | int | Estimated input token usage |
| `completion_tokens` | int | Estimated output token usage |
| `total_tokens` | int | Sum of prompt and completion tokens |
| `tools_used` | string[] | Unique tool names invoked during the turn |
| `child_agent_count` | int | Number of child agents spawned |
| `restart_requested` | bool | Whether the turn requested a Coqui restart |
| `iteration_limit_reached` | bool | Whether the turn stopped because the iteration cap was reached |
| `budget_exhausted` | bool | Whether the turn stopped because the context budget was exhausted, or because the model's responses passed 32 MiB in one turn (php-agents' default run cap; `content` is then `Response size limit reached.`) |
| `context_usage` | object or `null` | Structured context-window usage data for frontend progress-bar rendering |
| `file_edits` | object[] or `null` | Files edited during the turn with operation type |
| `actor_responses` | object[] or `null` | Per-member replies for group turns |
| `review_feedback` | string or `null` | Post-turn automated review feedback when available |
| `review_approved` | bool or `null` | Review verdict when post-turn review ran |
| `background_tasks` | object or `null` | Active background agent/tool summary. Tool entries carry `tool_name` instead of `role`. `started_at` and `created_at` are included so clients can compute elapsed durations. |
| `error` | string or `null` | Error summary when the turn fails |

When the turn fails, the body keeps `content` and `error` and zeroes the counters. A stopped turn reads `error: "Cancelled"`. If no result was recorded, the body is `{"error": "Internal error", "code": "internal_error"}`, still with status `200`.

**Provider errors**

When the model provider rejects a request, the turn's `error` reads `Provider error: ` plus the provider status, followed by the provider's own message when it sent one:

```
Provider error: Provider returned HTTP 401

API response: Invalid API key
```

The provider message is redacted and length-bounded. For a 5xx the body is not read, so only the status line appears. A `429`, a 5xx, or a network failure first fails over to the configured fallback models; the error reaches the client only when no fallback succeeds.

A provider can also report an error inside a stream that already returned `200`. That turn error reads `Provider error: <type>: <message>`, for example `Provider error: overloaded_error: Overloaded`. If no output has streamed yet, it fails over too, unless the type blames the request (`invalid_request_error`, `authentication_error`, `permission_error`, `invalid_api_key`, `not_found_error`). Once output has streamed, it ends the turn without failing over.

Clients see it in the blocking body's `error`, in the stored `complete` and `error` turn events, and in the turn record's `response_text` (including the SSE `done` frame).

**Group session turn routing**

When the target session is group-enabled, message execution stays orchestrator-managed but fans out across the session members inside a single stored turn.

- Prompts without explicit member mentions default to all group members in stored order.
- `@name` narrows the responder set to the mentioned members in mention order.
- `@everyone` and `@group` expand to all eligible members.
- Historical message records and turn payloads expose `actor_name` and `actor_role` so clients can label who produced each assistant or tool message.

Group lifecycle events such as `group_round_start`, `group_actor_start`, `group_actor_end`, and `group_round_end`, plus actor metadata on per-agent events, are stored as turn events (not sent on the live stream). Read them from the turn events endpoint to reconstruct the same responder-selection story shown in the REPL.

**Prompt Size Limit**

The `prompt` field is limited to **1 MiB** (1,048,576 bytes). Prompts exceeding this limit return a `413` error with code `payload_too_large`.

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `400` | `missing_field` | Missing or empty `prompt` field |
| `400` | `validation_error` | An `attachments` entry without a string `content_ref` |
| `413` | `payload_too_large` | Prompt exceeds 1 MiB size limit |
| `404` | `session_not_found` | Session does not exist |
| `404` | `content_not_found` | An attachment `content_ref` does not exist |
| `409` | `agent_busy` | Session already has an active agent run |
| `409` | `session_closed` | Session is closed and cannot be mutated |
| `500` | `internal_error` | The turn process could not be started |

#### `DELETE /api/v1/sessions/{id}/messages/{messageId}`

Delete a specific message from a session.

**Response `200`**

```json
{
  "deleted": true,
  "message_id": "m1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6"
}
```

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `404` | `session_not_found` | Session does not exist |
| `404` | `not_found` | Message not found in this session |
| `409` | `session_closed` | Session is closed |

### Files

Files are content-addressed blobs. An upload persists the bytes once (deduplicated by SHA-256) and returns a `content_ref`; a message references them by typed `attachments[]` of `{content_ref, mime_type}` for multimodal context. Images are sent to the LLM via vision APIs; text and document blobs are injected as context in the prompt. Content is immutable and shared — there is no per-session mutable file list, so the collection is create-and-read only (no list or delete endpoint).

**Supported MIME types:**

| Category | Types |
|----------|-------|
| Images | `image/jpeg`, `image/png`, `image/gif`, `image/webp` |
| Text | `text/plain`, `text/markdown`, `text/csv`, `text/html`, `text/xml`, `text/x-php`, `text/javascript` |
| Documents | `application/json`, `application/xml`, `application/pdf`, `application/x-yaml` |

**Limits:**

- Maximum blob size: **50 MiB** per upload (one blob per request)

#### `POST /api/v1/sessions/{id}/files`

Upload a single content blob to a session, either as `multipart/form-data` (the first uploaded file is stored) or as a raw binary body (the bytes are the body, the MIME type is the request `Content-Type`).

The blob is stored content-addressed: the response is a CAP `content.json` object keyed by the SHA-256 of the bytes. Re-uploading identical bytes returns the existing object (the same `content_ref`).

Closed or archived sessions are read-only: the upload endpoint returns `409 session_closed` when clients try to add content to a historical session.

**Request**

Multipart:

```bash
curl -X POST http://127.0.0.1:3300/api/v1/sessions/{id}/files \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -F "files[]=@screenshot.png"
```

Raw binary:

```bash
curl -X POST http://127.0.0.1:3300/api/v1/sessions/{id}/files \
  -H "Authorization: Bearer YOUR_API_KEY" \
  -H "Content-Type: image/png" \
  --data-binary @screenshot.png
```

**Response `201`**

```json
{
  "content_ref": "f1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "mime_type": "image/png",
  "size": 245760,
  "sha256": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
  "created_at": "2026-02-16T14:30:05Z"
}
```

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `400` | `missing_field` | No multipart file and an empty request body |
| `400` | `validation_error` | Disallowed MIME type, or a failed multipart part |
| `404` | `session_not_found` | Session does not exist |
| `413` | `payload_too_large` | Blob exceeds the 50 MiB maximum |

#### `GET /api/v1/sessions/{id}/files/{fileId}`

Download a content blob by its `content_ref` (the `{fileId}` path segment). Returns the stored bytes with appropriate headers.

**Response `200`**

Returns the full blob with:
- `Content-Type`: the blob's MIME type
- `Content-Length`: byte length
- `Accept-Ranges`: `bytes`

**Response `206` (partial)**

When the request carries a single `Range: bytes=a-b` header (`b` optional, defaults to the last byte), the response is the requested slice with:
- `Content-Range`: `bytes a-b/total`
- `Content-Length`: slice length
- `Accept-Ranges`: `bytes`

A malformed, multi-range, or unsatisfiable `Range` is ignored and the full blob is returned with `200`.

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `404` | `session_not_found` | Session does not exist |
| `404` | `content_not_found` | No blob for that `content_ref` |

### Turns

A turn represents a single request-response cycle within a session. Each turn contains the user prompt, agent response, token usage, timing, and tool usage metadata.

#### `GET /api/v1/sessions/{id}/turns`

Reads turn history for one surfaced session. Hidden background sessions are treated as not found on this user-facing endpoint.

List turns for a session, ordered by turn number.

Each turn is the stored row merged with the turn result recorded when it finished, so historical turns carry the same summary fields as the `?stream=false` body (`content`, `context_usage`, `file_edits`, `error`, and so on). Those fields default to `false`/`null` when no result was recorded. Group turns also carry `actor_responses`. The SSE `done` frame is a narrower projection of the same turn.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `limit` | int | `50` | Max turns to return (capped at 200) |

**Response `200`**

```json
{
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "turns": [
    {
      "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "actor_persona_id": null,
      "turn_number": 1,
      "user_prompt": "List the files in the current directory",
      "response_text": "Here are the files...",
      "model": "openai/gpt-5",
      "prompt_tokens": 1250,
      "completion_tokens": 340,
      "total_tokens": 1590,
      "iterations": 2,
      "duration_ms": 4521,
      "tools_used": ["list_dir"],
      "status": "completed",
      "child_agent_count": 0,
      "turn_process_id": "tp1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "created_at": "2026-02-16T14:30:05+00:00",
      "completed_at": "2026-02-16T14:30:10+00:00",
      "content": "Here are the files...",
      "restart_requested": false,
      "iteration_limit_reached": false,
      "budget_exhausted": false,
      "context_usage": {
        "max_tokens": 128000,
        "reserved_tokens": 8192,
        "used_tokens": 24500,
        "usage_percent": 20.4,
        "available_tokens": 95308,
        "effective_budget": 119808,
        "breakdown": {
          "system": 5000,
          "memory": 1200,
          "user": 800,
          "assistant": 7000,
          "tool": 9000,
          "summary": 1500
        }
      },
      "file_edits": [
        {
          "file_path": "/workspace/src/Example.php",
          "operation": "update"
        }
      ],
      "error": null,
      "review_feedback": null,
      "review_approved": null,
      "background_tasks": null,
      "actor_responses": null
    }
  ],
  "count": 1
}
```

#### `GET /api/v1/sessions/{id}/turns/{turnId}`

Get a single turn with its associated messages and its stored event log. The turn fields match the list entries above. `messages` holds the turn's message records; `events` holds the stored turn events (see the events endpoint below) and is `[]` when the turn has no turn process.

For group-enabled turns, `actor_responses` preserves the grouped per-member reply order that was used to compose the final `content` field, and nested messages carry `actor_name` / `actor_role`.

A turn from another session returns `404 turn_not_found`.

**Response `200`**

```json
{
  "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "turn_number": 1,
  "user_prompt": "Good morning, team",
  "response_text": "Good morning. I can take the first pass. ...",
  "content": "Good morning. I can take the first pass. ...",
  "status": "completed",
  "turn_process_id": "tp1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "actor_responses": [
    {
      "actor_name": "alex-hormozi",
      "actor_role": "orchestrator",
      "content": "Good morning. I can take the first pass.",
      "round": 1
    },
    {
      "actor_name": "trinity",
      "actor_role": "orchestrator",
      "content": "I agree with the plan and can review the follow-up.",
      "round": 1
    }
  ],
  "error": null,
  "created_at": "2026-02-16T14:30:05+00:00",
  "completed_at": "2026-02-16T14:30:10+00:00",
  "messages": [
    {
      "id": "m1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "role": "user",
      "content": "Good morning, team",
      "tool_calls": null,
      "tool_call_id": null,
      "actor_name": null,
      "actor_role": null,
      "created_at": "2026-02-16T14:30:05+00:00"
    }
  ],
  "events": [
    {
      "id": 1,
      "event_type": "group_round_start",
      "data": {
        "round": 1,
        "responders": ["alex-hormozi", "trinity"],
        "max_rounds": 3,
        "selection_source": "default_all",
        "selection_rationale": "No explicit member mentions were provided, so all group members respond in stored order."
      },
      "created_at": "2026-02-16T14:30:06+00:00"
    },
    {
      "id": 2,
      "event_type": "iteration",
      "data": {
        "number": 1,
        "actor_name": "alex-hormozi",
        "actor_role": "orchestrator"
      },
      "created_at": "2026-02-16T14:30:09+00:00"
    }
  ]
}
```

(Trimmed; the remaining turn fields are as in the list example.)

#### `GET /api/v1/sessions/{id}/turns/{turnId}/events`

Get the stored event log for a turn without the nested message payload. This is useful when the client wants to reconstruct progress UI from historical runs.

These are Coqui's internal event names, not the live SSE frames. The live stream maps `text_delta` to `token` and `complete` to `done`, passes `tool_call`, `tool_result`, and `question` through in its own shape, and drops the rest (see **SSE Event Types** under `POST /api/v1/sessions/{id}/messages`). Every event of the turn is returned, oldest first. `id` is the same event number the live stream encodes as its cursor.

| Event | Data | Meaning |
|-------|------|---------|
| `agent_start` | `{}` | Agent run began |
| `iteration` | `{"number": 1}` | Model loop iteration |
| `reasoning` | `{"content": "..."}` | Model reasoning token |
| `text_delta` | `{"content": "..."}` | Response text token |
| `tool_call` | `{"id": "call_abc", "tool": "list_dir", "arguments": {...}}` | Tool call |
| `tool_result` | `{"tool_call_id": "call_abc", "content": "...", "success": true}` | Tool result (`content` cut to 2,000 characters) |
| `batch_start`, `batch_end` | batch metadata | Parallel tool batch |
| `child_start`, `child_end` | `{"role": "coder", "depth": 0}`, `{"depth": 0}` | Child agent |
| `review_start`, `review_end` | `{"round": 1, "max_rounds": 2, "depth": 0}`, verdict fields | Automated review round |
| `done` | `{"content": "..."}` | Agent produced its answer (mid-run; not the terminal record) |
| `warning` | `{"message": "..."}` | Non-fatal warning |
| `budget_warning` | `{"usage_percent": 92.5, "threshold_percent": 90.0}` | Context budget nearly used |
| `summary`, `memory_extraction`, `notification` | event metadata | Auto-summarization, memory extraction, workflow notification |
| `question` | `{"id", "prompt", "format", "options", "allow_other", "suggested", "header"}` | Structured question (the live `question` frame is a projection of this) |
| `loop_start` … `loop_complete` | loop metadata | Loop lifecycle |
| `group_round_start`, `group_actor_start`, `group_actor_end`, `group_round_end` | round and actor metadata | Group coordination |
| `error` | `{"message": "..."}` | Agent or process error, including provider errors |
| `cancelled` | `{"message": "Task cancelled"}` | A Stop ended the run. Recorded instead of an `error` |
| `complete` | the turn result | Terminal result; the same object as the `?stream=false` body |
| `title` | `{"title": "..."}` | Generated session title, appended after the turn |

Events from a group member also carry `actor_name` and `actor_role`. For group turns the most useful events are:

- `group_round_start` — selected responders for one coordination round, including `selection_source` and `selection_rationale`
- `group_actor_start` — the member currently beginning a response segment
- `group_actor_end` — the completed member segment plus its next-responder handoff metadata
- `group_round_end` — the aggregate next responder list chosen for the following round

**Response `200`**

```json
{
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "turn_id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "events": [
    {
      "id": 1,
      "event_type": "group_round_start",
      "data": {
        "round": 1,
        "responders": ["alex-hormozi", "trinity"],
        "max_rounds": 3,
        "selection_source": "default_all",
        "selection_rationale": "No explicit member mentions were provided, so all group members respond in stored order."
      },
      "created_at": "2026-02-16T14:30:06+00:00"
    },
    {
      "id": 2,
      "event_type": "group_actor_start",
      "data": {
        "round": 1,
        "actor_name": "alex-hormozi",
        "actor_role": "orchestrator"
      },
      "created_at": "2026-02-16T14:30:10+00:00"
    }
  ],
  "count": 2
}
```

### Configuration

The HTTP API exposes configuration inspection, one narrow safe context-toggle mutation, plus dry-run validation. Broad config editing and role definition changes remain REPL-first.

#### `GET /api/v1/config`

Returns the full Coqui configuration. API keys in provider configs are masked as `"***"`.

**Response `200`**

```json
{
  "agents": {
    "defaults": {
      "workspace": "~/.coqui/.workspace",
      "model": {
        "primary": "openai/gpt-5"
      },
      "roles": {
        "orchestrator": "openai/gpt-5",
        "coder": "openai/gpt-5",
        "reviewer": "openai/gpt-5"
      }
    }
  },
  "models": {
    "mode": "merge",
    "providers": {
      "openai": {
        "baseUrl": "https://api.openai.com/v1",
        "api": "openai-completions",
        "apiKey": "***",
        "models": ["..."]
      }
    }
  }
}
```

#### `GET /api/v1/config/context`

Get the supported app-facing context settings from `openclaw.json` with their effective values, runtime defaults, field metadata, and current API restart state.

This endpoint is intentionally narrow. It only exposes the high-impact context settings that are safe to edit from client applications.

**Response `200`**

```json
{
  "context": {
    "conversationHistoryInSystemPrompt": false,
    "autoSummarizeMode": "token",
    "autoSummarizeThreshold": 64,
    "autoSummarizeTurnThreshold": 32,
    "autoSummarizeKeepRecent": 15
  },
  "defaults": {
    "conversationHistoryInSystemPrompt": false,
    "autoSummarizeMode": "token",
    "autoSummarizeThreshold": 64,
    "autoSummarizeTurnThreshold": 32,
    "autoSummarizeKeepRecent": 15
  },
  "fields": {
    "autoSummarizeMode": {
      "key": "autoSummarizeMode",
      "dot_key": "agents.defaults.context.autoSummarizeMode",
      "label": "Auto-Summarize Mode",
      "description": "Choose whether Coqui summarizes based on token budget, turn count, or only when you request it manually.",
      "type": "enum",
      "options": ["token", "turn", "manual"],
      "configured": false,
      "default": "token",
      "value": "token",
      "resettable": true,
      "restart_required": true,
      "requires_restart": true
    }
  },
  "restart": {
    "required": false,
    "reason": null,
    "source": null,
    "required_at": null,
    "context": [],
    "supported": true,
    "managed_by_launcher": true,
    "pid": 12345,
    "started_at": "2026-05-10T00:00:00Z"
  }
}
```

#### `PATCH /api/v1/config/context`

Update explicitly allowed context settings without reopening the full setup wizard.

This endpoint currently supports:

- `conversationHistoryInSystemPrompt`
- `autoSummarizeMode`
- `autoSummarizeThreshold`
- `autoSummarizeTurnThreshold`
- `autoSummarizeKeepRecent`

When enabled, Coqui keeps the normal replayed message history and also appends a final `Conversation History` system-prompt block built from the active stored messages.

Changes are written to `openclaw.json`, but the running process still needs a restart before the new settings affect turns.

Use the optional `reset` array to remove specific keys from `openclaw.json` and fall back to runtime defaults.

**Request Body**

```json
{
  "conversationHistoryInSystemPrompt": true,
  "autoSummarizeMode": "turn",
  "autoSummarizeTurnThreshold": 12,
  "autoSummarizeKeepRecent": 8
}
```

Reset selected values to defaults:

```json
{
  "reset": [
    "autoSummarizeMode",
    "autoSummarizeKeepRecent"
  ]
}
```

**Response `200`**

```json
{
  "context": {
    "conversationHistoryInSystemPrompt": true,
    "autoSummarizeMode": "turn",
    "autoSummarizeThreshold": 64,
    "autoSummarizeTurnThreshold": 12,
    "autoSummarizeKeepRecent": 8
  },
  "updated": [
    "conversationHistoryInSystemPrompt",
    "autoSummarizeMode",
    "autoSummarizeTurnThreshold",
    "autoSummarizeKeepRecent"
  ],
  "reset": [],
  "restart_required": true,
  "restart": {
    "required": true,
    "reason": "Agent context configuration changed. Restart the API server to apply the new behavior cleanly.",
    "source": "api.config.context.update",
    "required_at": "2026-05-10T00:00:00Z",
    "context": {
      "updated_keys": [
        "conversationHistoryInSystemPrompt",
        "autoSummarizeMode",
        "autoSummarizeTurnThreshold",
        "autoSummarizeKeepRecent"
      ]
    },
    "supported": true,
    "managed_by_launcher": true,
    "pid": 12345,
    "started_at": "2026-05-10T00:00:00Z"
  }
}
```

#### `POST /api/v1/config/validate`

Dry-run validation of a config object without saving. Use this to validate config changes before committing them.

**Request Body**

The complete `openclaw.json` content.

**Response `200`** — valid:

```json
{
  "valid": true
}
```

**Response `200`** — invalid:

```json
{
  "valid": false,
  "errors": [
    "agents.defaults.model.primary is required and must be a non-empty string",
    "agents.defaults.mounts[0].access must be \"ro\" or \"rw\""
  ]
}
```

#### `GET /api/v1/config/roles`

Returns all roles with full metadata. The response merges three layers:

1. **System roles** (e.g. `orchestrator`) — always present, `is_system: true`, `editable: false`.
2. **Config roles** — defined in `openclaw.json` under `agents.defaults.roles`.
3. **Custom roles** — user-created role files in `roles/`.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `persona` | string | unset | Resolve models and role overrides for this persona and drop roles its `preferences.json` policy disallows. An unknown persona returns `400 validation_error` |
| `selectable` | bool | `false` | Exclude template-only roles such as internal utility roles |
| `limit` | int | `50` | Page size (capped at 100) |
| `cursor` | string | unset | `next_cursor` from the previous page |

Roles are sorted by name.

**Response `200`**

```json
{
  "data": [
    {
      "name": "coder",
      "display_name": "Coder",
      "description": "Writes and refactors code",
      "access_level": "full",
      "is_builtin": false,
      "is_system": false,
      "editable": true,
      "version": 2,
      "model": "openai/gpt-5",
      "persona": null,
      "selectable": true,
      "persona_override": false
    },
    {
      "name": "orchestrator",
      "display_name": "Orchestrator",
      "description": "Primary system role with full tool access...",
      "access_level": "full",
      "is_builtin": true,
      "is_system": true,
      "editable": false,
      "version": 1,
      "model": "openai/gpt-5",
      "persona": null,
      "selectable": true,
      "persona_override": false
    }
  ],
  "next_cursor": null,
  "persona": null,
  "selectable_only": false
}
```

(Role entries are trimmed; they carry the role's stored metadata plus `version`, `model`, `persona`, `selectable`, and `persona_override`.)

#### `GET /api/v1/roles`

App-facing alias for `GET /api/v1/config/roles`.

Unlike the config route, this alias defaults to `selectable=true` so picker UIs get switchable roles by default.

#### `GET /api/v1/config/roles/{name}`

Get a single role with full details. System roles return metadata without instructions. Custom roles include the full instruction text.

Supports `?persona={name}` to resolve persona-specific role overrides and effective models. A role the persona disallows returns `404 role_not_found`.

**Response `200`** (custom role):

```json
{
  "name": "coder",
  "display_name": "Coder",
  "description": "Writes and refactors code",
  "version": 1,
  "access_level": "full",
  "is_builtin": false,
  "is_system": false,
  "editable": true,
  "model": "openai/gpt-5",
  "instructions": "You are a coding specialist...",
  "persona": null,
  "persona_override": false,
  "selectable": true
}
```

#### `GET /api/v1/roles/{name}`

App-facing alias for `GET /api/v1/config/roles/{name}`.

**Response `404`**

```json
{
  "error": "Role 'nonexistent' not found",
  "code": "role_not_found"
}
```

#### `PUT /api/v1/roles/{name}`

Create or update a custom role file (`workspace/roles/{name}.md`). Like the loop definition write path, it branches on optimistic-concurrency precondition headers, and a precondition is mandatory:

- `If-None-Match: *` — **create**; fails with `409 conflict` if the role already exists.
- `If-Match: <version>` — **update**; fails with `409 version_conflict` if the stored `version` differs, or `404 role_not_found` if the role does not exist.
- neither header — `409 conflict` (a precondition is required).

**Request**

```json
{
  "name": "researcher",
  "access_level": "readonly",
  "model": "openai/gpt-4.1",
  "toolkits": ["web"],
  "max_iterations": 40,
  "instructions": "You research topics and cite sources."
}
```

`name` and `access_level` are required. `model`, `toolkits`, `max_iterations`, `gate` and `instructions` are optional. The server owns `version`, so a body carrying `version` or `id` is rejected.

**Response `201`** (create) or `200` (update) — the stored role (`name`, `access_level`, `version`, `model`, `toolkits`, `max_iterations`).

**Errors**

- `422 validation_error` — invalid `{name}`, an invalid body, or a body carrying a server-owned field.
- `409 role_reserved` — `{name}` is a system or reserved role name.
- `409 role_builtin` — `{name}` is a built-in role shipped with Coqui.
- `409 conflict` — the role already exists (on create), or no precondition header was supplied.
- `409 version_conflict` — the `If-Match` version does not match the stored one.

Deleting roles remains a REPL-only operation.

#### `GET /api/v1/config/personas`

Lists discovered personas so clients can offer a persona picker instead of manual text entry. Personas are sorted by name and paged with `limit` (default 50, capped at 100) and `cursor`.

**Response `200`**

```json
{
  "data": [
    {
      "name": "caelum",
      "display_name": "Caelum",
      "description": "A calm companion.",
      "version": 1,
      "model": "anthropic/claude-sonnet-4-20250514",
      "is_default": true,
      "allowed_roles": ["analyst", "orchestrator"],
      "role_restrictions": {
        "allow": ["orchestrator", "analyst"],
        "deny": []
      },
      "has_role_restrictions": true
    },
    {
      "name": "trinity",
      "display_name": "Trinity",
      "description": "A precise hacker and guide.",
      "version": 3,
      "model": null,
      "is_default": false,
      "allowed_roles": ["analyst", "orchestrator"],
      "role_restrictions": {
        "allow": [],
        "deny": []
      },
      "has_role_restrictions": false
    }
  ],
  "next_cursor": null,
  "default_persona": "caelum"
}
```

#### `GET /api/v1/config/persona-preferences/schema`

Returns the curated, app-facing schema for the first-class persona preferences editor.

This endpoint exists so the app can render domain-specific sections and controls without exposing raw `preferences.json` structure or internal inspection fields directly.

**Response `200`**

```json
{
  "version": 1,
  "sections": [
    {
      "id": "communication_style",
      "label": "Communication Style",
      "description": "How the persona speaks, collaborates, and frames feedback.",
      "fields": [
        {
          "id": "response_style",
          "label": "Response Style",
          "storage_path": "prompt_directives.response_style",
          "input": "suggested_text",
          "description": "Choose how the persona should sound in normal replies.",
          "suggestions": [
            "structured and measured",
            "brief and exact",
            "commercial and outcome-first"
          ]
        }
      ]
    },
    {
      "id": "planning_reasoning",
      "label": "Planning and Reasoning",
      "fields": []
    },
    {
      "id": "capabilities_tools",
      "label": "Capabilities and Tools",
      "fields": []
    },
    {
      "id": "roles_autonomy",
      "label": "Roles and Autonomy",
      "fields": [
        {
          "id": "allow_roles",
          "input": "multi_select",
          "options": [
            {"value": "analyst", "label": "Analyst"},
            {"value": "orchestrator", "label": "Orchestrator"}
          ]
        }
      ]
    }
  ],
  "deferred": {
    "advanced_editor": true,
    "unsupported_fields_hidden": true
  }
}
```

#### `GET /api/v1/config/personas/{name}`

Return a single persona record with picker-friendly policy details.

**Response `200`**

```json
{
  "name": "caelum",
  "display_name": "Caelum",
  "description": "A calm companion.",
  "version": 1,
  "model": "anthropic/claude-sonnet-4-20250514",
  "is_default": true,
  "allowed_roles": ["analyst", "orchestrator"],
  "role_restrictions": {
    "allow": ["orchestrator", "analyst"],
    "deny": []
  },
  "has_role_restrictions": true,
  "preferences": {
    "is_valid": true,
    "validation_errors": [],
    "features": {
      "artifacts": true,
      "projects": true,
      "loops": true,
      "background_tasks": true
    },
    "prompt_sections": {
      "soul": true,
      "backstory": true,
      "context": true,
      "base": true,
      "memory": true,
      "preferences": true,
      "tools": true,
      "security": true,
      "done": true,
      "deferred_toolkits": true,
      "project_context": true
    },
    "roles": {
      "allow": ["orchestrator", "analyst"],
      "deny": []
    },
    "labels": []
  },
  "preference_values": {
    "prompt_directives": {
      "response_style": "structured and measured"
    },
    "behavior": {
      "planning_mode": "deliberate"
    },
    "prompts": {
      "features": {
        "artifacts": true,
        "projects": true,
        "loops": true,
        "background_tasks": true
      },
      "roles": {
        "allow": ["orchestrator", "analyst"],
        "deny": []
      }
    }
  },
  "preference_document": {
    "prompt_directives": {
      "response_style": "structured and measured"
    },
    "behavior": {
      "planning_mode": "deliberate"
    },
    "prompts": {
      "features": {
        "artifacts": true,
        "projects": true,
        "loops": true,
        "background_tasks": true
      },
      "roles": {
        "allow": ["orchestrator", "analyst"],
        "deny": []
      },
      "prompt_sections": {
        "tools": true
      }
    }
  },
  "soul": "# Caelum\n\nA calm companion."
}
```

`preferences` remains the inspection-oriented summary. `preference_values` is the curated value payload intended for app-side preference editors. `preference_document` is the raw persisted preference document for clients that need to merge curated edits without dropping unsupported keys.

**Response `404`** — `not_found`, persona not found.

#### `GET /api/v1/personas`

App-facing alias for `GET /api/v1/config/personas`.

#### `GET /api/v1/personas/{name}`

App-facing alias for `GET /api/v1/config/personas/{name}`.

#### `POST /api/v1/personas`

Create a new persona. The body is a strict CAP persona authoring object.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `name` | string | Yes | Lowercase persona slug: letters, numbers, hyphens, or underscores |
| `avatar` | object | Yes | Avatar descriptor (any JSON object) |
| `model` | string | Yes | Model ID, written to the `soul.md` frontmatter |
| `allowed_roles` | string[] | Yes | Non-empty list of role names that includes `orchestrator` |
| `soul` | string | Yes | Markdown body for `soul.md` |
| `backstory` | string or `null` | No | Markdown written to `backstory.md` |
| `context` | string[] or `null` | No | Context entries |
| `preferences` | object or `null` | No | Preferences object |

Any other key (including the old `description` shortcut) returns `422 validation_error` with `details.unexpected_fields`. `avatar`, `allowed_roles`, `context`, and `preferences` are stored in the persona's `identity.json`.

**Request Body**

```json
{
  "name": "nova",
  "avatar": { "emoji": "🌟" },
  "model": "anthropic/claude-sonnet-4",
  "allowed_roles": ["orchestrator", "coder"],
  "soul": "# Nova\n\nA bold collaborative strategist.",
  "backstory": "## Origins\n\nBuilt for focused strategic support."
}
```

**Response `201`**

The persona as a CAP `persona.json` object. The new persona is visible in subsequent list and detail requests without a server restart.

```json
{
  "id": "persona_nova",
  "name": "Nova",
  "avatar": { "emoji": "🌟" },
  "model": "anthropic/claude-sonnet-4",
  "allowed_roles": ["orchestrator", "coder"],
  "soul": "# Nova\n\nA bold collaborative strategist.",
  "backstory": "## Origins\n\nBuilt for focused strategic support.",
  "context": null,
  "preferences": null,
  "version": 1,
  "created_at": "2026-05-10T00:00:00Z",
  "updated_at": "2026-05-10T00:00:00Z"
}
```

`name` here is the display name from `soul.md`; the slug is in `id` after `persona_`. When `soul.md` declares no model, `model` reads `anthropic/claude-sonnet-4`.

**Response `409`** — `conflict`, persona already exists.

**Response `422`** — `validation_error`: invalid or missing fields, a body that is not a JSON object, or unexpected fields.

#### `PATCH /api/v1/personas/{name}`

Update an existing persona. Send any of `avatar`, `model`, `allowed_roles`, `soul`, `backstory`, `context`, or `preferences`, with the same rules as `POST`. `backstory`, `context`, and `preferences` accept `null` to clear them. `soul` replaces the `soul.md` body and keeps the model frontmatter.

`name` may be sent only if it equals the current slug; renaming returns `422 validation_error`. Any other key or an empty body returns `422 validation_error`.

Send `If-Match: <version>` to guard the write. A stale version returns `409 version_conflict` with `details: {expected_version, current_version}`. Each successful `PATCH` increments `version`.

**Request Body**

```json
{
  "soul": "# Caelum\n\nA calmer guide for long-running conversations.",
  "backstory": null,
  "preferences": {
    "prompts": {
      "features": {
        "projects": false,
        "loops": true
      }
    }
  }
}
```

**Response `200`**

The updated persona as a CAP `persona.json` object (same shape as the `POST` response).

**Response `404`** — `not_found`, persona not found.

#### `DELETE /api/v1/personas/{name}`

Delete a persona directory that is no longer needed.

This initial slice intentionally refuses to delete the configured default persona so the app cannot leave the workspace pointing at a broken default persona.

**Response `200`**

```json
{
  "deleted": true,
  "name": "trinity"
}
```

**Response `404`** — `not_found`, persona not found.

**Response `409`** — `conflict`, the requested persona is still the configured default persona.

> **Breaking change:** the persona-scoped backstory source-management routes (`GET`/`PUT`/`DELETE /api/v1/personas/{name}/backstory/entries`, `POST /api/v1/personas/{name}/backstory/folders`, and `GET /api/v1/personas/{name}/backstory`) have been removed from core. Source-file backstory generation now lives in the optional `coqui-toolkit-backstory` package. `PATCH /api/v1/personas/{name}` above still accepts a `backstory` field that writes `backstory.md` content directly.

#### `GET /api/v1/config/models`

Lists all configured models as CAP model objects, resolved from saved model metadata and Coqui's shared fallback resolver.

**Response `200`**

```json
{
  "models": [
    {
      "id": "openai/gpt-5",
      "display_name": "gpt-5",
      "context_window": 272000,
      "max_output_tokens": 8192,
      "tokenizer_hint": "o200k_base",
      "capabilities": ["tools"]
    },
    {
      "id": "anthropic/claude-sonnet-4-20250514",
      "display_name": "claude-sonnet-4-20250514",
      "context_window": 200000,
      "max_output_tokens": 16000,
      "tokenizer_hint": "claude",
      "capabilities": ["tools", "thinking"]
    }
  ],
  "count": 2,
  "primary": "openai/gpt-5"
}
```

| Field | Type | Description |
|-------|------|-------------|
| `id` | string | Provider-prefixed model ID |
| `display_name` | string or `null` | Model name, `null` when blank |
| `context_window` | int | Context window in tokens |
| `max_output_tokens` | int or `null` | Output budget, `null` when unknown |
| `tokenizer_hint` | string | `claude`, `o200k_base`, `cl100k_base`, or `unknown` |
| `capabilities` | string[] | Any of `tools`, `vision`, `thinking` |

### Credentials

Credential values are **never** returned by the API. Only key names and existence are exposed.

#### `GET /api/v1/credentials`

List all stored credential keys.

**Response `200`**

```json
{
  "credentials": [
    {
      "key": "OPENAI_API_KEY",
      "is_set": true
    },
    {
      "key": "BRAVE_API_KEY",
      "is_set": true
    }
  ],
  "count": 2
}
```

#### `POST /api/v1/credentials`

Set or update a credential. The value is stored in the workspace `.env` file and made available immediately via `putenv()`.

**Request Body**

```json
{
  "key": "BRAVE_API_KEY",
  "value": "BSA1234567890abcdef"
}
```

| Field | Type | Required | Validation |
|-------|------|----------|------------|
| `key` | string | Yes | Must be `UPPER_SNAKE_CASE` (e.g. `MY_API_KEY`) |
| `value` | string | Yes | The credential value |

A missing `key` or `value` returns `400 missing_field`.

**Response `201`**

```json
{
  "key": "BRAVE_API_KEY",
  "set": true
}
```

**Response `400`**

```json
{
  "error": "Invalid key format. Use UPPER_SNAKE_CASE (e.g. MY_API_KEY)",
  "code": "invalid_format"
}
```

#### `DELETE /api/v1/credentials/{key}`

Delete a credential.

**Response `200`**

```json
{
  "key": "BRAVE_API_KEY",
  "deleted": true
}
```

**Response `404`**

```json
{
  "error": "Credential not found",
  "code": "not_found"
}
```

#### `GET /api/v1/credentials/requirements`

List all credential requirements declared by installed toolkit packages. Returns each credential's metadata (name, description, whether it's optional) merged with its current set-status.

This endpoint enables onboarding wizards and management UIs to show users which credentials are needed, where to obtain them, and which ones are already configured.

**Response `200`**

```json
{
  "requirements": [
    {
      "key": "OPENAI_API_KEY",
      "description": "OpenAI API key — get one at https://platform.openai.com/api-keys",
      "optional": false,
      "is_set": true
    },
    {
      "key": "BRAVE_SEARCH_API_KEY",
      "description": "Brave Search API key — free at https://brave.com/search/api/",
      "optional": false,
      "is_set": false
    },
    {
      "key": "GITHUB_TOKEN",
      "description": "Optional GitHub personal access token for enhanced rate limits",
      "optional": true,
      "is_set": false
    }
  ],
  "count": 3
}
```

| Field | Type | Description |
|-------|------|-------------|
| `key` | string | Environment variable name (UPPER_SNAKE_CASE) |
| `description` | string | Human-readable description including where to obtain the credential |
| `optional` | boolean | When `true`, missing credential does not block tool execution |
| `is_set` | boolean | Whether the credential is currently configured on the instance |

### Child Runs

Child runs track sub-agent (delegated) invocations within a session. A child run is a first-class, typed resource (`child-run.json`): it carries `role`, nullable `model` (null ⇒ inherit the parent's model), `prompt`, nullable `result`, a closed-set `status`, the split token triad (`prompt_tokens` / `completion_tokens` / `total_tokens`), `created_at`, and nullable `completed_at`.

`status` is one of `pending`, `running`, `completed`, `failed`, `cancelled`.

#### `GET /api/v1/sessions/{id}/child-runs`

List all child runs for a session, each as a `child-run.json` resource.

**Response `200`**

```json
{
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "child_runs": [
    {
      "id": "cr1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "parent_session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "parent_turn_id": null,
      "role": "coder",
      "model": "anthropic/claude-sonnet-4-20250514",
      "prompt": "Implement the ServerHandler class...",
      "result": "I've created the ServerHandler class...",
      "status": "completed",
      "prompt_tokens": 120,
      "completion_tokens": 45,
      "total_tokens": 165,
      "created_at": "2026-02-16T14:32:15Z",
      "completed_at": "2026-02-16T14:32:19Z"
    }
  ],
  "count": 1
}
```

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `404` | `session_not_found` | Session does not exist |

#### `POST /api/v1/sessions/{id}/child-runs`

Spawn a child run. This is a **gated Core operation**: only a top-level, full-access orchestrator session may spawn a child. Any other session (a delegated/child role, or a non-full access level) is rejected `403 forbidden` — children do not nest.

The child runs **synchronously** (sync-execute-then-report): the row is recorded `running`, the child is executed via the in-process child-agent path, and the terminal `completed`/`failed` transition (with `completed_at` and the token triad) is recorded before the response is written. The response is therefore `202` with an already-terminal `child-run.json` resource. A child that fails during execution still returns `202` with `status: "failed"` — the failure is captured in the resource, not surfaced as an HTTP error.

> **Note:** the HTTP-spawned child is **text-only** — it runs with its provider, role, and prompt but **no toolkits** (no filesystem, shell, edit, or memory tools). Its `result` is the model's response to the prompt, not the outcome of tool-driven work. This differs from the in-agent `spawn_agent` tool, whose child is granted an access-level toolkit graph. Toolkit-equipped HTTP child runs are out of scope for this endpoint's current revision.

**Request Body**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `role` | string | Yes | The child role to spawn (e.g. `coder`, `reviewer`). Resolved to a model via the role resolver. |
| `prompt` | string | Yes | The task prompt handed to the child. |

```json
{
  "role": "coder",
  "prompt": "Implement the ServerHandler class..."
}
```

**Response `202`** — a `child-run.json` resource (see the list example above) with a terminal `status`.

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `400` | `missing_field` | `role` or `prompt` is missing/empty |
| `403` | `forbidden` | The session is not a top-level, full-access orchestrator session (`details.model_role` names its role) |
| `404` | `session_not_found` | Session does not exist |

#### `GET /api/v1/sessions/{id}/child-runs/{childRunId}`

Fetch a single child run as a `child-run.json` resource.

**Response `200`** — the `child-run.json` resource.

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `404` | `session_not_found` | Session does not exist |
| `404` | `not_found` | No child run with that id belongs to the session |

#### `GET /api/v1/sessions/{id}/child-runs/{childRunId}/events`

Stream a child run's typed lifecycle as **Server-Sent Events** (`text/event-stream`). Each frame is a `sse-childrun-event.json` record: `{ event, data }` discriminated by the SSE `event:` name, plus the optional `id:` transport cursor. The event name is drawn from the closed set `started`, `token`, `message`, `done` (plus a terminal `error` frame that reuses `sse-error.json`).

Because child runs execute **synchronously** (see the spawn endpoint above), the row is already terminal by the time the stream is opened and there is no per-token/message event store for children. The stream therefore replays **deterministically** from the finalized row:

1. `started` — `{ "child_run_id": "…" }`
2. `done` (terminal) — the full `child-run.json` resource, then the stream closes.

The handler ignores `Last-Event-ID`, `?since`, and `?since_id`. A child run has no incremental frames to resume past, so every connection gets the same `started` → `done` replay. If the server cannot read the finished row, it sends a terminal `error` frame (`{"error": "The child-run event stream failed", "code": "internal_error"}`) instead of `done`.

**Response `200`** — `Content-Type: text/event-stream`.

```
id: 00000000000000000001
event: started
data: {"child_run_id":"cr1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6"}

id: 00000000000000000002
event: done
data: {"id":"cr1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6","parent_session_id":"a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6","role":"coder","status":"completed", "...": "…"}
```

This SSE route is never idempotency-recorded: the middleware detects `text/event-stream` and passes the live stream through untouched.

**Error Responses**

| Status | Code | Condition |
|--------|------|-----------|
| `404` | `session_not_found` | Session does not exist |
| `404` | `not_found` | No child run with that id belongs to the session |

### Server

Server endpoints provide runtime status, restart-state visibility, and database-level statistics. These are useful for monitoring and debugging the API server.

#### `GET /api/v1/server/info`

Runtime information including version, uptime, memory usage, and active workload.

**Response `200`**

```json
{
  "version": "0.5.0",
  "php_version": "8.4.2",
  "uptime_seconds": 3621,
  "active_sessions": 2,
  "memory": {
    "usage_bytes": 52428800,
    "peak_bytes": 67108864
  },
  "runtime": {
    "workspace_id": "3f2a9c1d8e7b6a50",
    "database_id": "9b8c7d6e5f4a3b21"
  },
  "tasks": {
    "active": 1,
    "pending": 0,
    "last_tick_at": "2026-04-22T21:56:20Z"
  },
  "loops": {
    "last_tick_at": "2026-04-22T21:56:20Z",
    "last_reconcile_at": "2026-04-22T21:55:00Z"
  },
  "restart": {
    "required": false,
    "reason": null,
    "source": null,
    "required_at": null,
    "context": [],
    "supported": true,
    "managed_by_launcher": true,
    "pid": 21093,
    "started_at": "2026-04-22T20:59:23Z"
  }
}
```

`runtime` holds short fingerprints of the workspace and database paths. `tasks`, `loops`, and `restart` appear only when the task manager, loop manager, and launcher lifecycle controller are present.

#### `GET /api/v1/server/instance`

Capability-discovery document (the CAP `InstanceInfo` object). Clients read it once at connect time to learn which protocol profiles, transport bindings, models and limits this instance offers, instead of probing individual endpoints.

**Response `200`**

```json
{
  "protocol_version": "0.5.0",
  "name": "coqui",
  "profiles": ["artifacts", "questions", "skills", "schedules", "mcp", "remote"],
  "bindings": ["in-process", "http-sse"],
  "persona_count": 3,
  "default_model": "ollama/qwen3:latest",
  "models": [{ "id": "ollama/qwen3:latest", "context_window": 40960 }],
  "mcp": { "transports": ["stdio"] },
  "auth": { "required": true, "scheme": "bearer" },
  "limits": { "max_page_size": 100, "max_payload_bytes": 52428800, "max_content_bytes": 52428800 },
  "api": { "base_path": "/api/v1", "api_major": "1" },
  "builtin_toolkits": ["shell", "fs", "web", "vision"],
  "schedules": { "dialect": "posix-5field" }
}
```

`protocol_version`, `profiles` and `bindings` are always present. Optional fields are omitted when their source is unavailable. `auth` is omitted entirely, and the `remote` profile is not advertised, when the server runs without an API key. `profiles` is an open set, so clients should ignore profile names they do not recognize. Each `models` entry carries the model's `id`, `display_name`, `context_window`, `max_output_tokens`, `tokenizer_hint` and `capabilities`; the example is abbreviated.

Returns `500 internal_error` when instance discovery is unavailable in the current environment.

#### `POST /api/v1/server/restart`

Request a launcher-managed API restart. This endpoint is accepted only when the API process was started under `coqui` with restart support enabled.

**Response `202`**

```json
{
  "accepted": true,
  "message": "API restart requested.",
  "restart": {
    "required": true,
    "reason": "API restart requested by operator.",
    "source": "api.server.restart",
    "required_at": "2026-04-22T20:59:23Z",
    "context": [],
    "supported": true,
    "managed_by_launcher": true,
    "pid": 16819,
    "started_at": "2026-04-22T20:58:24Z"
  }
}
```

When the process is not launcher-managed, the endpoint returns `409 conflict` with the current restart state in `details`. Without a lifecycle controller it returns `409 conflict` with no details.

#### `GET /api/v1/server/stats`

Database-level statistics from SQLite.

**Response `200`**

```json
{
  "database": {
    "sessions": 42,
    "messages": 1580,
    "turns": 210,
    "audit_entries": 890,
    "db_size_bytes": 2097152
  },
  "tables": {
    "ok": true,
    "missing": []
  }
}
```

The `tables` field validates that all expected database tables exist. If any are missing, `ok` is `false` and the table names are listed in `missing`.

### Projects

A project is a lightweight named working scope backed by a workspace directory (`projects/<slug>-<id>/`). Projects organize work across sessions, loops, and tasks. Sessions track an `active_project_id`, and loops resolve or auto-create a project for their run.

These routes are registered only when the server has a project store, which a normal boot provides.

A project record has `id`, `title`, `slug`, `description`, `status` (`active`, `completed`, or `archived`), `directory` (its path inside the workspace), `created_at`, and `updated_at`. Single-project responses wrap it as `{"project": {...}}`; the list returns `{"projects": [...], "count": n}`, and delete returns its own confirmation.

#### `GET /api/v1/projects`

List projects, optionally filtered by status.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `status` | string | `null` | Filter by `active`, `completed`, or `archived` |
| `limit` | int | `50` | Max projects to return (1 to 200) |

**Response `200`**

```json
{
  "projects": [
    {
      "id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "title": "Career Ops",
      "slug": "career-ops",
      "description": "Career workflow system",
      "status": "active",
      "created_at": "2026-04-22T20:59:23+00:00",
      "updated_at": "2026-04-22T20:59:23+00:00"
    }
  ],
  "count": 1
}
```

#### `POST /api/v1/projects`

Create a new project.

**Request Body**

```json
{
  "title": "Career Ops",
  "slug": "career-ops",
  "description": "Career workflow system"
}
```

`title` and `slug` are required (`400 missing_field`). An invalid or duplicate slug returns `400 validation_error`.

**Response `201`**

```json
{
  "project": {
    "id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "title": "Career Ops",
    "slug": "career-ops",
    "description": "Career workflow system",
    "status": "active",
    "created_at": "2026-04-22T20:59:23+00:00",
    "updated_at": "2026-04-22T20:59:23+00:00"
  }
}
```

#### `GET /api/v1/projects/{idOrSlug}`

Get a project by ID or slug. Returns `{"project": {...}}`, or `404 not_found`.

#### `PATCH /api/v1/projects/{idOrSlug}`

Update project fields.

Supported fields:

- `title`
- `description`
- `status` (`active`, `completed`, or `archived`)

Any other key returns `400 validation_error` (`Unknown project patch fields: …`). An empty body also returns `400 validation_error`; an empty `title` or `status` returns `400 missing_field`.

**Response `200`**

Returns the same detail payload as `GET /api/v1/projects/{idOrSlug}`.

#### `DELETE /api/v1/projects/{idOrSlug}`

Permanently delete an archived project.

Projects must be archived before deletion; otherwise the endpoint returns `409 conflict`. Deletion clears any session `active_project_id` references pointing at that project.

**Response `200`**

```json
{
  "deleted": true,
  "id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6"
}
```

#### `POST /api/v1/projects/{idOrSlug}/archive`

Archive a project.

**Response `200`**

Returns the same detail payload as `GET /api/v1/projects/{idOrSlug}` with `project.status = "archived"`.

#### `POST /api/v1/projects/{idOrSlug}/activate`

Activate a project.

**Response `200`**

Returns the same detail payload as `GET /api/v1/projects/{idOrSlug}` with `project.status = "active"`.

### Background Tasks

Background tasks run long-running agent work in separate processes. Each task gets its own dedicated session and runs via `bin/coqui task:run`. Tasks are managed by the `BackgroundTaskManager` which handles process lifecycle, concurrency limits, and crash recovery.

Task execution depends on the API server process being up and healthy. The REPL can create and monitor tasks, but it does not execute them itself.

For architecture details, see [BACKGROUND-TASKS.md](BACKGROUND-TASKS.md).

#### `POST /api/v1/tasks`

Create a new background task. The task is started immediately if under the concurrency limit, otherwise queued as pending.

**Request Body**

```json
{
  "prompt": "Refactor the authentication module",
  "role": "coder",
  "persona": "caelum",
  "title": "Auth refactor",
  "parent_session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "max_iterations": 25,
  "project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6"
}
```

| Field | Type | Required | Default | Description |
|-------|------|----------|---------|-------------|
| `prompt` | string | Yes | — | The task prompt (max 1 MiB) |
| `role` | string | No | `"orchestrator"` | Agent role for the task. Must be a known role. |
| `persona` | string | No | `null` | Explicit persona for the task session. Must exist under `personas/{name}/soul.md`. If `parent_session_id` is provided, it must match the parent session persona. |
| `title` | string | No | `null` | Human-readable title for the task |
| `parent_session_id` | string | No | `null` | Link the task to a parent session (must exist). The task inherits that session's persona when one is set. |
| `max_iterations` | int | No | `25` | Maximum agent iterations. Values outside 1–512 are clamped |
| `project_id` | string | No | `null` | Attach the task to an existing project |

When `parent_session_id` is provided, it must refer to a writable session. Closed or archived parent sessions return `409 session_closed`.

**Response `201`**

```json
{
  "id": "t1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6",
  "session_id": "s1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6",
  "status": "running",
  "prompt": "Refactor the authentication module",
  "role": "coder",
  "persona": "caelum",
  "title": "Auth refactor",
  "project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "created_at": "2026-02-16T14:30:00+00:00"
}
```

The `status` field is `"running"` if the task started immediately, or `"pending"` if queued due to the concurrency limit.

**Response `400`** — missing prompt:

```json
{
  "error": "Missing or empty \"prompt\" field",
  "code": "missing_field"
}
```

**Response `404`** — unknown role:

```json
{
  "error": "Unknown role \"nonexistent\". Use GET /api/v1/config/roles to see available roles.",
  "code": "role_not_found"
}
```

Other errors: `413 payload_too_large` (prompt over 1 MiB), `404 not_found` (unknown `project_id`), `404 session_not_found` / `409 session_closed` (parent session), and `400 validation_error` (unknown persona, a persona that conflicts with the parent session's, or a role the persona disallows).

#### `GET /api/v1/tasks`

List background tasks, newest first, optionally filtered by status. Each entry is the stored task row with `metadata` decoded to an object (or `null`).

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `status` | string | `null` | Filter by status: `pending`, `running`, `completed`, `failed`, `cancelled` |
| `limit` | int | `50` | Max tasks to return (capped at 200) |

**Response `200`**

```json
{
  "tasks": [
    {
      "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "session_id": "s1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
      "parent_session_id": null,
      "pid": 48211,
      "status": "running",
      "title": "Auth refactor",
      "prompt": "Refactor the authentication module",
      "role": "coder",
      "metadata": null,
      "max_iterations": 25,
      "created_at": "2026-02-16T14:30:00+00:00",
      "started_at": "2026-02-16T14:30:01+00:00",
      "completed_at": null,
      "cancelled_at": null
    }
  ],
  "count": 1,
  "counts": {
    "running": 1,
    "completed": 5,
    "cancelled": 1
  }
}
```

`counts` covers all tasks and lists only statuses that have at least one task.

#### `GET /api/v1/tasks/{id}`

Get the full stored task row, plus live process status.

**Response `200`**

```json
{
  "id": "t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "session_id": "s1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6",
  "parent_session_id": null,
  "pid": 48211,
  "status": "running",
  "title": "Auth refactor",
  "prompt": "Refactor the authentication module",
  "role": "coder",
  "metadata": null,
  "result": null,
  "error": null,
  "max_iterations": 25,
  "project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "created_at": "2026-02-16T14:30:00+00:00",
  "started_at": "2026-02-16T14:30:01+00:00",
  "completed_at": null,
  "cancelled_at": null,
  "process_alive": true
}
```

The row also carries internal columns such as `tool_name`, `tool_arguments`, `schedule_id`, and `max_execution_seconds` (trimmed here). `process_alive` indicates whether the task's child process is still running.

**Response `404`**

```json
{
  "error": "Task not found",
  "code": "not_found"
}
```

#### `GET /api/v1/tasks/{id}/events`

Stream task events via Server-Sent Events. The server sends stored events first, then polls every second, and closes the stream when the task reaches a terminal state (`completed`, `failed`, or `cancelled`).

Stored events carry an `id:` cursor (a zero-padded event number). To resume, send the last cursor as `Last-Event-ID`, or as `?since=` (`?since_id=` is a legacy alias); the header wins. The opening `connected` frame and the closing `done {status}` frame have no `id`.

**Response `200`** (SSE stream)

```
event: connected
data: {"task_id":"t1a2b3c4d5e6f7a8b9c0d1e2f3a4b5c6"}

id: 00000000000000000001
event: iteration
data: {"number":1}

id: 00000000000000000002
event: tool_call
data: {"id":"call_abc","tool":"read_file","arguments":{"path":"src/Auth.php"}}

id: 00000000000000000003
event: tool_result
data: {"content":"<?php ...","success":true}

id: 00000000000000000004
event: done
data: {"content":"Refactor complete."}

event: done
data: {"status":"completed"}
```

Agent events are `agent_start` `{}`, `iteration` `{number}`, `reasoning` `{content}`, `text_delta` `{content}`, `tool_call` `{id, tool, arguments}`, `tool_result` `{content, success}` (content cut to 2,000 characters), `agent_done` `{content}`, `error` `{message}`, `cancelled` `{message: "Task cancelled"}`, `child_start`, and `child_end`. The task manager adds lifecycle events such as `completed`, `failed`, `cancel_requested`, and `budget_exhausted`.

`done` `{status}` is always the single terminal frame; the agent's own final text arrives earlier as `agent_done`. If the server fails to read events, it sends a terminal `error` frame (`{"error": "The task event stream failed", "code": "internal_error"}`) and closes.

**Response `404`**

```json
{
  "error": "Task not found",
  "code": "not_found"
}
```

#### `POST /api/v1/tasks/{id}/input`

Inject user input into a running task's conversation. The input is queued and consumed by the task process on its next iteration. Only works for tasks with status `running`.

**Request Body**

```json
{
  "content": "Focus on the login handler first"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `content` | string | Yes | The input text to inject (cannot be empty, max 1 MiB) |

An empty `content` returns `400 missing_field`; more than 1 MiB returns `413 payload_too_large`.

**Response `201`**

```json
{
  "id": "i1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6",
  "task_id": "t1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6",
  "content": "Focus on the login handler first",
  "status": "queued"
}
```

**Response `409`** — task not running:

```json
{
  "error": "Cannot add input to task with status \"completed\" — task must be running",
  "code": "conflict"
}
```

#### `POST /api/v1/tasks/{id}/cancel`

Cancel a running or pending task. Pending tasks are cancelled immediately. For a running task the server sends `SIGTERM` to the worker's process group; `cancelling` means the signal was sent, not that the task has stopped yet. Poll `GET /tasks/{id}` for the terminal `status` rather than matching cancellation text.

**Response `200`**

```json
{
  "id": "t1a2b3c4d5e6f7g8h9i0j1k2l3m4n5o6",
  "status": "cancelling",
  "message": "Cancellation signal sent"
}
```

**Response `409`** — task already in terminal state:

```json
{
  "error": "Task already in terminal state \"completed\"",
  "code": "conflict"
}
```

**Concurrency Configuration**

The maximum number of concurrent background tasks is configurable via `openclaw.json`:

```json
{
  "api": {
    "tasks": {
      "maxConcurrent": 1
    }
  }
}
```

Tasks exceeding the concurrency limit are queued as `pending` and started automatically when a slot becomes available.

### Artifacts

Artifacts are versioned content objects scoped to a session. They are used for structured planning, code generation, and handoff between roles. Content lives in a workspace file; the row tracks a `version` counter.

Session-scoped artifact creation and mutation are available through the HTTP API. Closed sessions reject artifact writes with `409 session_closed`.

An artifact object is the stored row with `metadata` decoded to an object (or `null`):

| Field | Type | Description |
|-------|------|-------------|
| `id`, `session_id` | string | Artifact and session IDs |
| `turn_id` | string or `null` | Turn that created it, if any |
| `title`, `type` | string | Title and category |
| `content` | string | Current content (empty in list rows) |
| `language`, `filepath` | string or `null` | Format hint and file path |
| `version` | int | Bumped on each content change |
| `metadata` | object or `null` | Includes `tags` and `summary` when set |
| `project_id` | string or `null` | Linked project |
| `path`, `content_hash`, `created_by` | string or `null` | Storage and provenance columns |
| `created_at`, `updated_at` | string | Timestamps |

#### `POST /api/v1/sessions/{id}/artifacts`

Create a new artifact in a session.

**Request Body**

```json
{
  "title": "Database migration plan",
  "content": "## Steps\n1. ...",
  "type": "plan",
  "language": "markdown",
  "project_id": "p1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "tags": ["database", "migration"],
  "summary": "Initial migration rollout plan"
}
```

| Field | Type | Required | Default | Description |
|-------|------|----------|---------|-------------|
| `title` | string | Yes | — | Artifact title |
| `content` | string | Yes | — | Initial artifact content |
| `type` | string | No | `"document"` | Artifact category |
| `language` | string | No | `null` | Optional language or format hint |
| `metadata` | object | No | `{}` | Base metadata object |
| `tags` | string[] | No | — | Convenience shorthand for `metadata.tags` |
| `summary` | string | No | — | Convenience shorthand for `metadata.summary` |
| `project_id` | string | No | `null` | Link the artifact to a project |

Other keys are ignored. A missing `title` or a missing or non-string `content` returns `400 missing_field`. Bad `metadata` or `tags` returns `400 validation_error`; an unknown `project_id` returns `404 not_found`.

**Response `201`**

Returns the artifact object.

#### `GET /api/v1/sessions/{id}/artifacts`

List artifacts for a session, most recently updated first.

**Query Parameters**

| Parameter | Type | Description |
|-----------|------|-------------|
| `type` | string | Filter by artifact type (e.g. `code`, `plan`, `document`) |
| `limit` | int | Page size (default 50, capped at 100) |
| `cursor` | string | `next_cursor` from the previous page |

**Response `200`**

```json
{
  "data": [
    {
      "id": "c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "turn_id": null,
      "title": "Database migration plan",
      "type": "plan",
      "content": "",
      "language": "markdown",
      "filepath": "artifacts/plan/database-migration-plan-c4d5e6f7.md",
      "version": 1,
      "metadata": { "tags": ["database", "migration"], "summary": "Initial migration rollout plan" },
      "project_id": null,
      "path": "artifacts/plan/database-migration-plan-c4d5e6f7.md",
      "content_hash": "9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08",
      "created_by": null,
      "created_at": "2026-02-16T14:30:00Z",
      "updated_at": "2026-02-16T14:35:00Z"
    }
  ],
  "next_cursor": null
}
```

The list reads at most the 200 most recently updated artifacts and pages within that window, so `next_cursor: null` can arrive before older artifacts are reached. List rows carry the stored `content` column, which is empty because content lives in the file at `path`. `GET` on a single artifact reads the file content.

#### `GET /api/v1/sessions/{id}/artifacts/{artifactId}`

Get a specific artifact with its current content.

**Response `200`**

Returns the artifact object.

**Response `404`**

```json
{
  "error": "Artifact not found",
  "code": "not_found"
}
```

#### `PATCH /api/v1/sessions/{id}/artifacts/{artifactId}`

Patch an artifact's title, content, metadata, or project link.

If `content` is included, the artifact's content is replaced and its `version` counter is bumped (the canonical file is rewritten). Without `content`, only metadata changes.

Allowed keys are `title`, `content`, `metadata`, `tags`, `summary`, and `project_id`. Any other key returns `400 validation_error` (`Unknown artifact patch fields: …`); an empty body also returns `400 validation_error`.

**Request Body**

```json
{
  "title": "Database migration plan v2",
  "content": "## Updated Steps\n1. ...",
  "tags": ["database", "migration", "rollback"],
  "summary": "Expanded rollout plan"
}
```

**Response `200`**

Returns the artifact object.

#### `DELETE /api/v1/sessions/{id}/artifacts/{artifactId}`

Delete an artifact (and its canonical file, if filesystem-backed).

**Response `200`**

```json
{
  "deleted": true,
  "id": "c4d5e6f7a8b9c0d1e2f3a4b5c6d7e8f9"
}
```

### Questions

Structured questions let an agent ask the user one validated question via the `ask_user` tool. On an interactive API turn the question is streamed as a `question` SSE event (see the [message-send endpoint](#post-apiv1sessionsidmessages) SSE event table) and the turn suspends until it is answered over these endpoints; in a `block`-mode loop the question escalates the loop to `blocked` (see [LOOPS.md](LOOPS.md)). These routes are **CORE authenticated** (never public) and never behind the optional `questions` profile. See [QUESTIONS.md](QUESTIONS.md) for the full feature guide.

#### `GET /api/v1/sessions/{id}/questions`

List the session's **pending** (unanswered) questions.

**Response `200`**

```json
{
  "questions": [
    {
      "id": "q_ab12cd",
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "request": {
        "id": "q_ab12cd",
        "prompt": "Overwrite the existing config file?",
        "format": "single_select",
        "options": [{"label": "Yes"}, {"label": "No"}],
        "allow_other": false,
        "suggested": {"selected": ["No"], "text": null},
        "header": null
      },
      "responder_kind": "suspending",
      "status": "pending",
      "answer": null,
      "loop_id": null,
      "stage_id": null
    }
  ]
}
```

#### `POST /api/v1/sessions/{id}/questions/{questionId}/answer`

Answer a pending question. The body carries the answer in the shape the question expects: `selected` labels for selects, `text` for free-text (or the "Other" value when `allow_other` is set).

**Request Body**

```json
{
  "selected": ["No"],
  "text": null
}
```

| Field | Type | Description |
|-------|------|-------------|
| `selected` | string[] | Chosen option labels (empty for free-text / Other). |
| `text` | string | Free-text answer, or the "Other" value on a select. |

**Response `200`**

```json
{ "answered": true }
```

Answering a `block`-mode loop question reopens the blocked loop stage (the escalation is cleared, the rework breaker is reset, and the answer is injected into the reopened stage prompt).

**Error responses**

| Status | Code | Meaning |
|--------|------|---------|
| `404` | `question_not_found` | Question not found in this session. |
| `409` | `conflict` | Question already answered (no longer pending). |
| `422` | `question_invalid_answer` | Answer is not valid for this question (fails `QuestionResponse::isValidFor`). |

The `request.format` is `single_select`, `multi_select`, or `free_text`. A `409 conflict` (`Question could not be answered`) is also returned if the answer cannot be recorded, for example when it was answered concurrently.

#### `POST /api/v1/sessions/{id}/turns/{turnId}/answer`

Answer the pending question raised by an interactive turn — the **Core answer path** a client reaches after receiving a `question` SSE event. The event's `data.question_id` correlates the frame to the pending question; the client answers by posting the answer body to the turn. This route is CORE (never behind the optional `questions` profile), so answering a turn's blocking question never requires that capability.

`{turnId}` here is the turn **process** id (`turn_process_id`), not the turn row `id`. The turn row is created when the turn starts, so a client can read it from `latest_turn.turn_process_id` in the session summary or from `GET /sessions/{id}/turns` while the question is pending. If you only have the `question_id`, use the question-id endpoint above instead.

The request body is identical to the question-id answer endpoint above (`selected` / `text`), and both endpoints share a single validate-and-record path.

**Request Body**

```json
{
  "selected": ["No"],
  "text": null
}
```

**Response `200`**

```json
{ "answered": true }
```

**Error responses**

| Status | Code | Meaning |
|--------|------|---------|
| `404` | `not_found` | No question is pending for this turn. |
| `409` | `conflict` | The turn's question is already answered. |
| `422` | `validation_error` | Answer is not valid for this question (fails `QuestionResponse::isValidFor`). |

### Schedules

Schedules enable autonomous, timer-driven execution via cron-style expressions. The API server evaluates due schedules every 60 seconds and creates background tasks automatically. A circuit breaker auto-disables schedules after consecutive failures.

Schedule evaluation only happens inside the API server event loop. If the API server is not running, schedules remain persisted but no due work is dispatched.

Filesystem-backed schedules synced from `workspace/schedules/*.json` remain read-only from mutation endpoints. When a schedule comes from a JSON file, update, delete, enable, disable, and trigger requests return `409 conflict` with `details.source_path`. An unknown schedule ID returns `404 not_found`.

#### `POST /api/v1/schedules`

Create a schedule.

The request body is the strict CAP authoring shape: `name`, `cron`, `persona_id`, and a kind-discriminated `action`. Any other field is rejected `422 validation_error`. `action` is a typed union:

- `{"kind": "turn", "prompt": "..."}` — dispatch a one-shot turn each tick.
- `{"kind": "loop", "definition_name": "research"}` — dispatch a loop definition each tick.

A `loop` action without `definition_name`, a `turn` action without `prompt`, or an unknown `kind` is rejected `422 validation_error`. A duplicate `name` returns `409 conflict`. An invalid `name` or `cron`, an empty `persona_id`, or a non-object `action` returns `400 validation_error`.

**Request Body**

```json
{
  "name": "daily-review",
  "cron": "0 9 * * 1-5",
  "persona_id": "01J00000000000000000000P01",
  "action": { "kind": "turn", "prompt": "Review recent changes." }
}
```

**Response `201`** — the created ScheduledTask object.

```json
{
  "id": "a1b2c3d4",
  "name": "daily-review",
  "cron": "0 9 * * 1-5",
  "persona_id": "01J00000000000000000000P01",
  "action": { "kind": "turn", "prompt": "Review recent changes." },
  "status": "enabled",
  "last_run_at": null,
  "next_run_at": "2026-02-17T09:00:00Z",
  "created_at": "2026-02-10T12:00:00Z",
  "updated_at": "2026-02-10T12:00:00Z"
}
```

The scheduler advertises the cron dialect it parses (a standard 5-field POSIX/Vixie expression) via instance-info `schedules.dialect: "posix-5field"` so a client can judge whether a `cron` string is portable.

#### `GET /api/v1/schedules`

List all schedules with optional filters.

**Query Parameters**

| Parameter | Type | Description |
|-----------|------|-------------|
| `enabled` | `0` or `1` | Filter by enabled/disabled status |
| `created_by` | string | Filter by creator (e.g. `"agent"`, `"api"`) |
| `limit` | int | Page size (default 50, capped at 100) |
| `cursor` | string | `next_cursor` from the previous page |

**Response `200`**

Each item is a ScheduledTask object, sorted by `next_run_at` (unscheduled last). Results are cursor-paginated (`data` / `next_cursor`). `stats` covers all schedules.

```json
{
  "data": [
    {
      "id": "a1b2c3d4",
      "name": "daily-review",
      "cron": "0 9 * * 1-5",
      "persona_id": "01J00000000000000000000P01",
      "action": { "kind": "turn", "prompt": "Review recent changes." },
      "status": "enabled",
      "last_run_at": "2026-02-16T09:00:00Z",
      "next_run_at": "2026-02-17T09:00:00Z",
      "created_at": "2026-02-10T12:00:00Z",
      "updated_at": "2026-02-16T09:01:00Z"
    }
  ],
  "next_cursor": null,
  "stats": {
    "total": 3,
    "enabled": 2,
    "disabled": 1,
    "total_runs": 42
  }
}
```

#### `GET /api/v1/schedules/upcoming`

List enabled schedules that are due within a bounded window.

**Query Parameters**

| Parameter | Type | Description |
|-----------|------|-------------|
| `hours` | integer | Look-ahead window in hours. Defaults to `24`, max `720`. |

Returns at most 20 schedules, soonest first. These are stored rows, not ScheduledTask objects. `hours` below 1 returns `400 validation_error`.

**Response `200`**

```json
{
  "schedules": [
    {
      "id": "a1b2c3d4",
      "name": "daily-review",
      "description": null,
      "cron": "0 9 * * 1-5",
      "role": "orchestrator",
      "next_run_at": "2026-02-17T09:00:00Z",
      "last_status": "completed"
    }
  ],
  "count": 1,
  "hours": 24
}
```

#### `GET /api/v1/schedules/stats`

Return aggregate schedule counts without fetching the full schedule list.

**Response `200`**

```json
{
  "total": 3,
  "enabled": 2,
  "disabled": 1,
  "total_runs": 42
}
```

#### `GET /api/v1/schedules/{id}`

Get a schedule by ID.

**Response `200`** — the ScheduledTask object.

**Response `404`** — `not_found`, schedule not found.

#### `GET /api/v1/schedules/{id}/runs`

List recent background task runs triggered by a schedule. `schedule` is the full stored schedule row (`description`, `action_kind`, `prompt`, `definition_name`, `role`, `max_iterations`, `enabled`, `created_by`, `timezone`, `run_count`, `failure_count`, `max_failures`, `metadata`, `source`, `source_path`, and so on), not a ScheduledTask object; it is trimmed below. Each run is a task row with `metadata` decoded. A `limit` below 1 returns `400 validation_error`.

**Query Parameters**

| Parameter | Type | Description |
|-----------|------|-------------|
| `limit` | integer | Maximum runs to return. Defaults to `20`, max `100`. |

**Response `200`**

```json
{
  "schedule": {
    "id": "a1b2c3d4",
    "name": "daily-review"
  },
  "runs": [
    {
      "id": "task_123",
      "session_id": "sess_123",
      "status": "completed",
      "title": "Weekday review",
      "prompt": "Review recent changes.",
      "result": "Review complete",
      "error": null,
      "metadata": {
        "source": "schedule"
      },
      "created_at": "2026-02-17T09:00:00Z",
      "completed_at": "2026-02-17T09:01:00Z"
    }
  ],
  "count": 1,
  "counts": {
    "completed": 1
  }
}
```

**Response `404`** — schedule not found.

#### `PATCH /api/v1/schedules/{id}`

Update a mutable schedule (partial). The strict CAP patch shape accepts any subset of `name`, `cron`, `persona_id`, `action`, and `status` (`enabled` | `disabled`); at least one field is required. Any other field is rejected `422 validation_error`. When `action` is supplied it is re-validated as the kind-discriminated union. `status` routes through the same enable/disable path that recomputes `next_run_at` (the dedicated action endpoints below remain available).

**Request Body**

```json
{
  "cron": "0 10 * * 1-5",
  "action": { "kind": "loop", "definition_name": "research" }
}
```

**Response `200`** — the updated ScheduledTask object.

**Response `409`** — filesystem-backed schedule.

#### `DELETE /api/v1/schedules/{id}`

Delete a mutable schedule.

**Response `200`**

```json
{
  "deleted": true
}
```

**Response `409`** — filesystem-backed schedule.

#### `POST /api/v1/schedules/{id}/enable`

Enable a mutable schedule and recompute its next run time.

**Response `200`** — `{"schedule": {...}}` holding the full stored schedule row (not a ScheduledTask object; `enabled` is `1`).

#### `POST /api/v1/schedules/{id}/disable`

Disable a mutable schedule.

**Response `200`** — `{"schedule": {...}}` holding the full stored schedule row.

#### `POST /api/v1/schedules/{id}/trigger`

Force a mutable schedule to run on the next scheduler tick. `schedule` is the full stored schedule row (trimmed below).

**Response `200`**

```json
{
  "schedule": {
    "id": "a1b2c3d4",
    "name": "daily-review",
    "next_run_at": "2026-02-16T09:15:00Z"
  },
  "message": "Schedule will fire on the next API scheduler tick."
}
```

**Response `409`** — filesystem-backed schedule.

### Loops

Loops are fully automated, multi-iteration workflows that string together existing agent roles in sequence. Each role processes the output of the previous one, repeating until a termination condition is met.

Loop stage advancement only happens while the API server is running. `LoopManager` advances stages asynchronously and spawns the background tasks that execute them.

The loop routes exist only when the server has a loop store and loop discovery, which a normal boot provides. `POST /loops`, `PATCH`/`DELETE /loops/{id}`, and the pause, resume, stop, skip-stage, and retry actions also need the loop executor, which starts only when a project store is present too.

A loop object is the stored `loops` row: `id`, `definition_name`, `persona_id`, `session_id`, `goal`, `status`, `current_iteration`, `current_stage`, `max_iterations`, `deadline`, `termination_criteria`, `configuration` (JSON string), `origin` (`conversation` or `headless`), `started_at`, `completed_at`, `last_activity_at`, `rework_attempts`, `dispatch_state`, `last_dispatch_error`, and `metadata`, plus a derived `escalation` (the `metadata.escalation` object or `null`). There is no `project_id`, `created_at`, or `updated_at` column.

#### `POST /api/v1/loops`

Create and start a loop.

Use `session_id` when the loop should inherit the session's active project and downstream persona context. Use `project_id` or `project_slug` to pin the loop to a project directly. When no project is supplied, the loop resolves or auto-creates one for its run.

When `session_id` is provided, it must refer to a writable session. Closed or archived sessions return `409 session_closed`.

**Headless start.** Omit `session_id` (send just `{definition, goal}`, optionally a project) to start a loop with no conversation. Coqui auto-provisions a hidden, loop-owned work-scope session whose active project is the loop's project, so cross-stage artifacts stay project-scoped exactly as they do for chat-started loops. Such loops record `metadata.origin: "headless"` (vs `"conversation"` when a `session_id` is supplied); see the `origin`/`headless` fields on the loop read endpoints below.

**Request Body**

```json
{
  "definition": "harness",
  "goal": "Implement loop lifecycle endpoints",
  "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
  "project_slug": "career-ops",
  "parameters": {
    "subject": "loop lifecycle API"
  },
  "max_iterations": 3
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `definition` | string | Yes | Loop definition name |
| `goal` | string | Yes | What the loop should achieve |
| `session_id` | string | No | Conversation session to attach to |
| `project_id` / `project_slug` | string | No | Pin the loop to a project; send at most one |
| `parameters` | object | No | Definition parameters; values must be scalars |
| `max_iterations` | int | No | Override the definition's iteration cap (at least 1) |

**Errors**

- `400 missing_field` — `definition` or `goal` is missing.
- `404 not_found` — unknown definition or project.
- `400 validation_error` — both `project_id` and `project_slug`, non-object `parameters`, a non-scalar parameter value, or `max_iterations` below 1.
- `422 validation_error` with `details.capability: "artifacts"` — the definition requires durable artifacts but the session persona has the artifacts capability disabled.
- `404 session_not_found` / `409 session_closed` — bad `session_id`.

**Response `201`**

The normalized loop state (the same shape as `GET /api/v1/loops/{id}`):

```json
{
  "loop": {
    "id": "abc123",
    "definition_name": "harness",
    "persona_id": null,
    "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
    "goal": "Implement loop lifecycle endpoints",
    "status": "running",
    "current_iteration": 1,
    "current_stage": 0,
    "max_iterations": 3,
    "origin": "conversation",
    "dispatch_state": "pending",
    "metadata": {
      "dispatch": {
        "status": "pending"
      }
    },
    "escalation": null
  },
  "iteration": {
    "id": "iter123",
    "loop_id": "abc123",
    "iteration_number": 1,
    "status": "running",
    "outcome_summary": null,
    "started_at": "2026-02-16T14:00:00Z",
    "completed_at": null
  },
  "stages": [
    {
      "id": "stage123",
      "iteration_id": "iter123",
      "stage_index": 0,
      "role": "plan",
      "task_id": null,
      "artifact_id": null,
      "metadata": null,
      "status": "pending",
      "result_summary": null,
      "started_at": null,
      "completed_at": null,
      "verdict": null
    }
  ]
}
```

(The loop object is trimmed; see the field list above.)

#### `GET /api/v1/loops`

List all loops with optional status filter.

**Query Parameters**

| Parameter | Type | Description |
| --- | --- | --- |
| `status` | string | Filter by status: `running`, `paused`, `completed`, `failed`, `cancelled` |
| `headless` | boolean | Filter by origin: `true`/`1` returns only headless loops, `false`/`0` only conversation loops |

Loops are sorted by `started_at`, newest first. Each entry is the raw loop row (`metadata` and `configuration` stay JSON strings) plus a derived `headless` boolean and the decoded `escalation`. `active` counts running loops.

**Response `200`**

```json
{
  "loops": [
    {
      "id": "abc123",
      "definition_name": "harness",
      "persona_id": null,
      "session_id": "a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6",
      "goal": "Implement a new caching layer",
      "status": "running",
      "current_iteration": 2,
      "current_stage": 1,
      "max_iterations": 4,
      "origin": "conversation",
      "started_at": "2026-02-16T14:00:00Z",
      "completed_at": null,
      "last_activity_at": "2026-02-16T14:30:00Z",
      "rework_attempts": 0,
      "dispatch_state": "running",
      "last_dispatch_error": null,
      "metadata": "{\"dispatch\":{\"status\":\"running\"}}",
      "headless": false,
      "escalation": null
    }
  ],
  "count": 1,
  "active": 1
}
```

(Trimmed: rows also carry `deadline`, `termination_criteria`, and `configuration`.)

#### `GET /api/v1/loops/active/count`

Return the number of currently running loops.

**Response `200`**

```json
{
  "active": 1
}
```

#### `GET /api/v1/loops/definitions`

List available loop definitions, sorted by name and paged with `limit` (default 50, capped at 100) and `cursor`.

**Response `200`**

```json
{
  "data": [
    {
      "name": "harness",
      "version": 1,
      "builtin": true,
      "description": "Generator-evaluator pattern",
      "parameters": [
        {
          "name": "subject",
          "description": "What to work on",
          "required": true
        }
      ],
      "roles": [
        {
          "role": "plan",
          "prompt": "Plan work for {{subject}}.",
          "max_iterations": null
        },
        {
          "role": "reviewer",
          "prompt": "Review progress for {{subject}}.",
          "max_iterations": null
        }
      ],
      "termination": {
        "type": "evaluation_bound",
        "value": {
          "criteria": "Explicit approval required",
          "max_review_rounds": 4
        }
      }
    }
  ],
  "next_cursor": null
}
```

Each entry's `builtin` flag is `true` when a definition of that name ships in
`config/loops/` (seeded into the workspace on boot). Built-ins are editable and
deletable like any other definition; a deleted built-in re-seeds on the next
boot.

#### `GET /api/v1/loops/definitions/{name}`

Get one loop definition. The response is the stored authoring file plus a
server-assigned `version` token (the on-disk file never stores `version`).

**Response `200`** — the definition object, including `version`.

**Errors**

- `400 validation_error` — `{name}` is not a valid definition name.
- `404 not_found` — no definition with that name exists.

`{name}` must match `^[a-z0-9][a-z0-9_-]*$` (the name becomes a filename, so
this is a strict path-traversal guard).

#### `PUT /api/v1/loops/definitions/{name}`

The single write path for a loop definition. It branches on the optimistic-
concurrency precondition headers — a precondition is mandatory:

- `If-None-Match: *` — **create**; fails with `409 conflict` if a definition
  with that name already exists.
- `If-Match: <version>` — **update**; fails with `409 version_conflict` if the
  stored `version` differs, or `404 content_not_found` if it does not exist.
- neither header — `409 conflict` (a precondition is required).

The path `{name}` is authoritative and becomes the filename
(`workspace/loops/{name}.json`). The body is a strict authoring shape: the
server-owned `version` is assigned on create and incremented on each update, so
a body carrying `version` (or any other server-owned field) is rejected.

**Request**

```json
{
  "name": "my-loop",
  "description": "My custom loop",
  "roles": [
    { "role": "plan", "prompt": "Plan work for {{subject}}." }
  ],
  "termination_condition": { "type": "iteration_bound", "value": 3 }
}
```

**Response `201`** (create) or `200` (update) — the stored definition, including
its current `version`.

**Errors**

- `422 validation_error` — invalid `{name}`, an invalid structure (e.g. empty
  `roles`, missing `termination_condition`), or a body carrying a server-owned
  field such as `version`.
- `409 conflict` — the definition already exists (on create), or no precondition
  header was supplied.
- `409 version_conflict` — the `If-Match` version does not match the stored one.
- `404 content_not_found` — `If-Match` update of a definition that does not exist.

#### `DELETE /api/v1/loops/definitions/{name}`

Delete a loop definition file. Deleting a built-in removes it from the
workspace; it re-seeds from `config/loops/` on the next boot.

**Response `200`**

```json
{ "deleted": true, "name": "my-loop" }
```

**Errors**

- `400 validation_error` — invalid `{name}`.
- `404 not_found` — no definition with that name exists.

#### `GET /api/v1/loops/{id}/history`

Get the full iteration timeline for a loop, including stage-level results. `loop` is the normalized loop object; each history entry is the stored iteration row plus `duration_seconds`, `stage_count`, `completed_stage_count`, and its stage rows (trimmed below).

**Response `200`**

```json
{
  "loop": {
    "id": "abc123",
    "status": "completed"
  },
  "history": [
    {
      "id": "iter123",
      "iteration_number": 1,
      "status": "needs_rework",
      "duration_seconds": 120,
      "stage_count": 2,
      "completed_stage_count": 1,
      "stages": [
        {
          "id": "stage123",
          "role": "plan",
          "status": "completed"
        },
        {
          "id": "stage124",
          "role": "reviewer",
          "status": "failed"
        }
      ]
    }
  ],
  "count": 1
}
```

**Response `404`** — loop not found.

#### `GET /api/v1/loops/{id}/metrics`

Return aggregate counts and timing summaries for a loop.

**Response `200`**

```json
{
  "loop_id": "abc123",
  "status": "completed",
  "current_iteration": 2,
  "duration_seconds": 300,
  "iterations": {
    "total": 2,
    "by_status": {
      "needs_rework": 1,
      "completed": 1
    }
  },
  "stages": {
    "total": 4,
    "by_status": {
      "completed": 3,
      "failed": 1
    },
    "by_role": {
      "plan": 2,
      "reviewer": 2
    }
  },
  "timings": {
    "total_iteration_seconds": 240,
    "average_iteration_seconds": 120,
    "iteration_timings": [
      {
        "iteration": 1,
        "duration_seconds": 120.0,
        "stage_count": 2,
        "completed_stages": 1
      }
    ]
  }
}
```

**Response `404`** — loop not found.

#### `GET /api/v1/loops/{id}/live`

Return a CAP `loop-live.json` snapshot of a loop: its status, position, budget, and the stages of the current iteration. It is a pure read.

Intended for dashboards and status pollers. Pair it with the
[`GET /api/v1/loops/{id}/events`](#get-apiv1loopsidevents) SSE stream below and
refetch this snapshot on each nudge.

**Response `200`**

```json
{
  "loop_id": "abc123",
  "status": "running",
  "current_iteration": 1,
  "current_stage": 1,
  "budget": {
    "tokens_used": 18240,
    "iterations_used": 1,
    "max_iterations": 4,
    "elapsed_ms": 95210
  },
  "stages": [
    {
      "stage_index": 0,
      "role": "plan",
      "status": "done",
      "result_summary": "planned"
    },
    {
      "stage_index": 1,
      "role": "reviewer",
      "status": "running",
      "result_summary": null
    }
  ]
}
```

Statuses use the CAP vocabulary. A loop in `needs_rework` reads `blocked`. Stage `completed` reads `done`, `failed` reads `blocked`, and `needs_rework` reads `needs_context`. `budget.tokens_used` sums the tokens of the loop's stage task turns, `budget.elapsed_ms` runs from start to completion (or to now while running), and `iterations_used` equals `current_iteration`.

**Response `404`** — loop not found.

#### `GET /api/v1/loops/{id}/events`

Server-Sent Events stream of lightweight nudges for a running loop, so a client can watch progress without fixed-interval polling. The stream carries **signals only** — on each nudge the client re-fetches `GET /loops/{id}/live` for the full snapshot (that endpoint stays the single source of truth).

**Response `200`** — `Content-Type: text/event-stream`. Unknown loop → `404`.

| Event | Fires when | `data` |
|---|---|---|
| `connected` | on open | `{"loop_id": "<id>"}` |
| `stage_changed` | on open, and whenever iteration, stage, or status changes (incl. pause/resume) | `{"iteration": N, "stage_index": N, "status": "<status>"}` |
| `activity` | new task events, position unchanged (coalesced to one per tick) | `{"cursor": <max_event_id>}` |
| `done` | loop is `completed`/`failed`/`cancelled` (sent at once if it already is) — stream then closes | `{"status": "<status>"}` |

Each frame's `id:` is the loop's latest task-event number, zero-padded (`0` when there is none). The handler ignores `Last-Event-ID`, `?since`, and `?since_id`: a reconnect starts again with `connected` and a fresh `stage_changed` (or `done`), so re-sync by refetching `/live`. If the server fails to read the loop, the stream closes without an `error` frame. `role`/`model`/budget are intentionally not in the payload — read them from `/live`.

#### `GET /api/v1/loops/{id}`

Get detailed loop status: the loop object (with `metadata` decoded to an object and `configuration` left as a JSON string), its latest iteration row (or `null`), and that iteration's stage rows (`metadata` and `verdict` decoded).

**Response `200`**

```json
{
  "loop": {
    "id": "abc123",
    "definition_name": "harness",
    "goal": "Implement a new caching layer",
    "status": "running",
    "current_iteration": 2,
    "current_stage": 1,
    "origin": "conversation",
    "configuration": "{...}",
    "metadata": {
      "dispatch": {
        "status": "running"
      }
    },
    "escalation": null
  },
  "iteration": {
    "id": "iter456",
    "loop_id": "abc123",
    "iteration_number": 2,
    "status": "running"
  },
  "stages": [
    {
      "id": "stage123",
      "iteration_id": "iter456",
      "stage_index": 0,
      "role": "plan",
      "status": "completed"
    },
    {
      "id": "stage124",
      "iteration_id": "iter456",
      "stage_index": 1,
      "role": "reviewer",
      "status": "pending"
    }
  ]
}
```

#### `PATCH /api/v1/loops/{id}`

Update operator-editable loop fields without redefining the loop configuration.

Supported fields:

- `goal`
- `max_iterations`
- `metadata`
- `labels` (stored under `metadata.labels`)

`max_iterations` may be set to `null` to clear the override. Active loops can be edited, but `max_iterations` cannot be lowered below the current iteration number.

**Request Body**

```json
{
  "goal": "Ship loop edit and delete support",
  "max_iterations": 4,
  "metadata": {
    "dispatch": {
      "operator_note": "Keep the patch scope narrow."
    }
  },
  "labels": ["backend", "app-api"]
}
```

**Response `200`**

Returns the same normalized loop state payload as `GET /api/v1/loops/{id}`.

Any other key returns `400 validation_error` (`Unknown loop patch fields: …`); an empty body also returns `400 validation_error`.

**Response `409`**

Returned when `max_iterations` is lower than the loop's current iteration.

#### `DELETE /api/v1/loops/{id}`

Delete a terminal loop and all of its iterations and stages.

Running and paused loops cannot be deleted.

**Response `200`**

```json
{
  "deleted": true,
  "id": "abc123"
}
```

**Response `409`**

Returned when the loop is still `running` or `paused`.

#### `POST /api/v1/loops/{id}/pause`

Pause a running loop.

**Response `200`**

```json
{
  "id": "abc123",
  "status": "paused"
}
```

**Response `409`** — loop is not currently running.

#### `POST /api/v1/loops/{id}/resume`

Resume a paused loop.

**Response `200`**

```json
{
  "id": "abc123",
  "status": "running"
}
```

**Response `409`** — loop is not currently paused.

#### `POST /api/v1/loops/{id}/stop`

Cancel a running or paused loop.

**Response `200`**

```json
{
  "id": "abc123",
  "status": "cancelled"
}
```

**Response `409`** — loop is already terminal.

#### `POST /api/v1/loops/{id}/skip-stage`

Skip the first non-completed stage on the current iteration and reopen the loop so the manager can continue from the next pending stage.

This is an operator recovery action for loops that are no longer actively running. Running stages cannot be skipped because there is still work in flight.

**Response `200`**

Returns the same normalized loop state payload as `GET /api/v1/loops/{id}`.

**Response `409`**

Returned when:

- the loop is still `running`
- there is no current iteration to recover
- there is no non-completed stage left to skip
- the current actionable stage is already `running`

#### `GET /api/v1/loops/{id}/iterations`

List all iterations for a loop.

**Response `200`**

```json
{
  "iterations": [
    {
      "id": "iter123",
      "loop_id": "abc123",
      "iteration_number": 1,
      "status": "completed",
      "started_at": "2026-02-16T14:00:00Z",
      "completed_at": "2026-02-16T14:15:00Z"
    }
  ],
  "count": 1
}
```

#### `GET /api/v1/loops/{id}/iterations/{iterationId}`

Get a specific iteration with all its stage rows. Stage `metadata` and `verdict` are decoded; there is no stage `output` field (`result_summary` holds the short result, and the full work lives in the stage's task and artifact).

**Response `200`**

```json
{
  "iteration": {
    "id": "iter123",
    "loop_id": "abc123",
    "iteration_number": 1,
    "status": "completed",
    "outcome_summary": "Plan approved",
    "started_at": "2026-02-16T14:00:00Z",
    "completed_at": "2026-02-16T14:15:00Z"
  },
  "stages": [
    {
      "id": "stage123",
      "iteration_id": "iter123",
      "stage_index": 0,
      "role": "plan",
      "task_id": "task456",
      "artifact_id": null,
      "metadata": null,
      "status": "completed",
      "result_summary": "planned",
      "started_at": "2026-02-16T14:00:00Z",
      "completed_at": "2026-02-16T14:05:00Z",
      "verdict": null
    }
  ]
}
```

**Response `404`** — `not_found`, the iteration does not exist or belongs to another loop.

#### `POST /api/v1/loops/{id}/iterations/{iterationId}/retry`

Reset the latest failed or needs-rework iteration back to a runnable state.

This clears the iteration's stage execution records, restores the loop to `running`, resets `rework_attempts`, and leaves dispatch metadata in a pending state so the loop manager can resume from stage `0` on the next tick.

An optional body `{"note": "..."}` is stored as `metadata.pending_guidance` for the next attempt. The loop may be in any state except `running` (for example `blocked`, `paused`, `cancelled`, or `failed`).

**Response `200`**

Returns the same normalized loop state payload as `GET /api/v1/loops/{id}`.

**Response `409`**

Returned when:

- the target iteration is not the latest iteration
- the loop is still `running`
- the iteration is not in `failed` or `needs_rework`

An unknown loop or iteration returns `404 not_found`.

### Audit Log

The audit log records approval decisions and questions — auto-approvals, approvals, denials, blocks, and structured questions — **not** all tool or API activity. Secrets are redacted at write time before any entry is stored, so both `arguments` and `reason` are already sanitized when read back. These endpoints are read-only; there is no export endpoint.

#### `GET /api/v1/audit`

List audit entries across all sessions, filtered and paginated. Entries are ordered newest first.

**Query Parameters**

| Parameter | Type | Description |
| --- | --- | --- |
| `session_id` | string | Filter to a single session |
| `tool_name` | string | Filter by tool name (exact match) |
| `action` | string | Filter by action (exact match), e.g. `auto_approved`, `approved`, `denied`, `blocked`, `question_asked`, `question_answered` |
| `after` | string | Only entries at or after this timestamp (inclusive, `>=`). Any string parseable as a date/time; a non-parseable value returns `400 validation_error` |
| `before` | string | Only entries strictly before this timestamp (exclusive, `<`). Same parsing and error behavior as `after` |
| `limit` | integer | Maximum entries to return. Clamped to `1`–`500`; defaults to `100` |
| `offset` | integer | Number of entries to skip; floored at `0`; defaults to `0` |

**Response `200`**

```json
{
  "entries": [
    {
      "id": "128",
      "session_id": "sess_123",
      "turn_id": "turn_456",
      "tool_name": "shell",
      "action": "approved",
      "reason": "User approved shell execution",
      "arguments": {
        "command": "ls -la"
      },
      "created_at": "2026-02-16T14:30:00Z"
    }
  ],
  "total": 1,
  "limit": 100,
  "offset": 0
}
```

`entries` holds the current page; `total` is the count of all entries matching the filters, ignoring `limit`/`offset`. Each entry's `arguments` is the decoded JSON object; if the stored payload cannot be decoded it is returned as `{"_raw": "..."}`.

**Response `400`**

Returned when `after` or `before` is not a parseable timestamp (`validation_error`).

#### `GET /api/v1/sessions/{id}/audit`

Session-scoped convenience view. Identical to `GET /api/v1/audit` except the session is taken from the path; a `session_id` query parameter is ignored. All other filters (`tool_name`, `action`, `after`, `before`, `limit`, `offset`) apply.

**Response `200`**

Same envelope as the global route, with an added `session_id` key echoing the path segment:

```json
{
  "session_id": "sess_123",
  "entries": [],
  "total": 0,
  "limit": 100,
  "offset": 0
}
```

**Response `404`**

Returned when the session does not exist (`session_not_found`).

Both routes require authentication; requests without a valid API key return `401 unauthorized`, like every other authenticated route.

## Toolkit Management

Toolkit visibility controls which tools appear in the agent's context window and how they are represented. Each toolkit (Composer package) and each individual tool can be set to one of three visibility tiers:

| Tier | Description |
|------|-------------|
| `enabled` | Full tool schema in the agent's context (default) |
| `stub` | Minimal schema in context; agent discovers full details via `tool_search` |
| `disabled` | Tool not instantiated; invisible to the agent |

Visibility state is persisted in `workspace/toolkit-visibility.json`. Packages or tools not listed in that file default to `enabled`.

### Protected Tools

Some tools have fixed visibility floors and cannot be demoted below a certain tier:

| Constant | Tools | Restriction |
|----------|-------|-------------|
| `ALWAYS_ENABLED` | `tool_search`, `credentials` | Can never be stubbed or disabled |
| `CANNOT_DISABLE` | `spawn_agent`, `vision_analyze`, `restart_coqui` | Can be stubbed, but never disabled |

Requests that violate these guards return `403 Forbidden`.

---

#### `GET /api/v1/toolkits`

List all registered toolkit packages and individual tools with their current visibility. Pass `?persona={name}` to compute token counts with that persona's policy applied.

**Response `200`**

```json
{
  "toolkits": [
    {
      "package": "coquibot/core-toolkit",
      "classes": ["CoquiBot\\CoreToolkit\\CoreToolkit"],
      "visibility": "enabled",
      "tokens": 1250
    },
    {
      "package": "acme/vision-toolkit",
      "classes": ["Acme\\Vision\\VisionToolkit"],
      "visibility": "stub",
      "tokens": 340
    }
  ],
  "tools": [
    {
      "name": "spawn_agent",
      "visibility": "enabled",
      "protected": "cannot_disable"
    },
    {
      "name": "tool_search",
      "visibility": "enabled",
      "protected": "always_enabled"
    },
    {
      "name": "php_execute",
      "visibility": "enabled"
    }
  ],
  "persona": null,
  "persona_policy": null,
  "prompt_tokens": 4250,
  "tool_tokens": 1830,
  "total_tokens": 6080
}
```

| Field | Type | Description |
|-------|------|-------------|
| `toolkits[].tokens` | int | Estimated token count for this toolkit's guidelines and tool schemas |
| `prompt_tokens` | int | Estimated token count for the system prompt text |
| `tool_tokens` | int | Estimated token count for all tool schemas (standalone + toolkit) |
| `total_tokens` | int | Sum of `prompt_tokens` and `tool_tokens` |

The `protected` field is `"always_enabled"` or `"cannot_disable"`, and is omitted for unprotected tools. `tools` lists only tools that have a stored visibility entry. `persona` echoes the query and `persona_policy` summarizes that persona's policy (or `null`).

---

#### `POST /api/v1/toolkits/visibility`

Set the visibility of a package or an individual tool.

**Request Body**

```json
{
  "target": "package",
  "name": "acme/vision-toolkit",
  "visibility": "stub"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `target` | string | Yes | `"package"` or `"tool"` |
| `name` | string | Yes | Package name (e.g. `vendor/pkg`) or tool name (e.g. `spawn_agent`) |
| `visibility` | string | Yes | `"enabled"`, `"stub"`, or `"disabled"` |

**Response `200`** — success:

```json
{
  "target": "package",
  "name": "acme/vision-toolkit",
  "visibility": "stub",
  "note": "Restart the Coqui server to apply visibility changes."
}
```

The change is saved at once but applies after a server restart.

**Response `400`** — a non-object body or a missing field returns `missing_field`; an unknown `visibility` or `target` returns `invalid_format`:

```json
{
  "error": "Required fields: \"target\" (package|tool), \"name\", \"visibility\" (enabled|stub|disabled).",
  "code": "missing_field"
}
```

**Response `403`** — guard violation (e.g. attempting to disable `spawn_agent`):

```json
{
  "error": "Tool \"spawn_agent\" cannot be disabled",
  "code": "forbidden"
}
```

---

### MCP Servers

The MCP client engine and this API surface ship in Coqui core by default (`CoquiBot\Coqui\Mcp\*`) — every endpoint below works fully without any additional package installed, with one exception: `POST /api/v1/mcp/servers/{name}/auth` (browser-based OAuth) requires the optional [`coquibot/coqui-toolkit-mcp-client`](https://github.com/carmelosantana/coqui-toolkit-mcp-client) package. When that package is not installed, calling the `/auth` endpoint returns an error explaining that OAuth requires the management toolkit.

MCP server management is available over HTTP and uses the same shared MCP runtime service as the optional `mcp` tool and `/mcp` REPL command (when the management toolkit is installed). These endpoints are intended for operator flows such as adding or updating servers, linking credentials, inspecting discovered tools, and verifying connectivity.

The API keeps MCP auditing live-only for now: each server snapshot includes the latest connection attempt, latest connectivity test result, durations, timestamps, the current `loadingMode`, and last discovered tool count, but does not persist a historical delivery-style audit ledger.

Server snapshots now also include an optional operator-facing `description`. This is intended for app and dashboard UX where a short human label helps distinguish multiple MCP definitions. `PATCH /api/v1/mcp/servers/{name}` can also rename a server by sending a new `name` value.

#### `GET /api/v1/mcp/servers`

List configured MCP servers with current live status and audit fields.

#### `POST /api/v1/mcp/servers`

Create a new MCP server definition.

**Request Body**

```json
{
  "name": "github",
  "description": "Primary GitHub tools",
  "command": "npx",
  "args": ["-y", "@modelcontextprotocol/server-github"]
}
```

The response includes the normalized server snapshot plus a `runtime.applied` field. Values are currently `live` or `next_turn`.

#### `GET /api/v1/mcp/servers/{name}`

Return one MCP server snapshot including description, command, args, env links, live connection state, discovered tool count, and the current live audit fields.

#### `PATCH /api/v1/mcp/servers/{name}`

Update an existing MCP server. The patch body may rename the server, update its description, or change its command and args.

**Request Body**

```json
{
  "name": "fetch-prod",
  "description": "Production fetch server",
  "command": "uvx",
  "args": ["mcp-server-fetch"]
}
```

#### `DELETE /api/v1/mcp/servers/{name}`

Remove a configured MCP server definition.

#### `POST /api/v1/mcp/servers/{name}/enable`

Enable a disabled MCP server.

#### `POST /api/v1/mcp/servers/{name}/disable`

Disable and disconnect an MCP server.

#### `POST /api/v1/mcp/servers/{name}/promote`

Force one MCP server toolkit to load eagerly on future turns. The response includes the refreshed server snapshot, `loading_mode`, and `runtime.applied`.

#### `POST /api/v1/mcp/servers/{name}/demote`

Force one MCP server toolkit to stay deferred on future turns. The response includes the refreshed server snapshot, `loading_mode`, and `runtime.applied`.

#### `POST /api/v1/mcp/servers/{name}/auto`

Return one MCP server toolkit to automatic budget-gated loading. The response includes the refreshed server snapshot, `loading_mode`, and `runtime.applied`.

#### `POST /api/v1/mcp/servers/{name}/connect`

Connect a configured server immediately and return the refreshed snapshot plus `duration_ms`.

#### `POST /api/v1/mcp/servers/{name}/disconnect`

Disconnect a configured server immediately.

#### `POST /api/v1/mcp/servers/{name}/refresh`

Reconnect and refresh one server's discovered tool list.

#### `POST /api/v1/mcp/servers/{name}/test`

Run a lightweight connectivity test by reconnecting and verifying tool discovery. The response returns the refreshed server snapshot and `duration_ms`.

#### `GET /api/v1/mcp/servers/{name}/tools`

List the discovered MCP tool definitions for one server, including namespaced tool names and input schema metadata.

#### `GET /api/v1/mcp/tools/search?query=<term>&server=<optional-name>`

Search discovered MCP tool names and descriptions. This is an operator-facing inspection endpoint and complements the agent-facing `tool_search` runtime behavior.

#### `POST /api/v1/mcp/servers/{name}/env`

Create or update one server env link.

**Request Body**

```json
{
  "key": "GITHUB_TOKEN",
  "value": "ghp_xxx"
}
```

For secret-link-only flows, send `placeholder` instead of `value`.

#### `POST /api/v1/mcp/servers/{name}/auth`

Run browser-based OAuth for one server and store the resulting access token as an env link. **Requires the optional `coquibot/coqui-toolkit-mcp-client` package.** Core ships no OAuth implementation; when the toolkit is not installed, this endpoint returns an error stating that OAuth requires the management toolkit.

**Request Body**

```json
{
  "auth_url": "https://auth.example.com/authorize",
  "token_url": "https://auth.example.com/token",
  "client_id": "coqui-mcp",
  "scopes": ["repo", "read:user"]
}
```

MCP server mutations hot-apply where possible and do not require a full API restart. Loading-mode changes affect future agent assembly, so they take effect on the next turn even when the config write itself is applied immediately.

---

#### `GET /api/v1/server/prompt`

Return the fully constructed system prompt that the agent would receive on its next turn, together with tool and toolkit counts plus prompt-source metadata. Useful for debugging context size, inspecting which files are contributing to the prompt, and tracking which folders are consuming the prompt budget.

**Query Parameters**

| Param | Type | Default | Description |
|-------|------|---------|-------------|
| `role` | string | `orchestrator` | Role scope to resolve before rendering the prompt preview |
| `persona` | string | `null` | Optional persona scope to apply while rendering the prompt preview |
| `session_id` | string | `null` | Optional session to inspect. When `conversationHistoryInSystemPrompt` is enabled, Coqui uses this to render the real `Conversation History` block with stored timestamps, summary/full markers, tool markers, and actor-backed `@speaker` labels |

**Response `200`**

```json
{
  "persona": "caelum",
  "session_id": null,
  "role": "orchestrator",
  "resolved_model": "ollama/qwen3:latest",
  "prompt": "You are Coqui, an autonomous AI agent...\n\n## Available Tools\n...",
  "tool_count": 42,
  "toolkit_count": 7,
  "prompt_tokens": 4250,
  "tool_tokens": 1830,
  "total_tokens": 6080,
  "toolkit_breakdown": [
    {
      "name": "MemoryToolkit",
      "class": "CoquiBot\\Coqui\\Toolkit\\MemoryToolkit",
      "guidelines_tokens": 320,
      "tools_tokens": 480,
      "total_tokens": 800
    }
  ],
  "prompt_sources": {
    "files": [
      {
        "scope": "project",
        "path": "prompts/base.md",
        "tokens": 510,
        "size_bytes": 2921,
        "last_modified_at": "2026-04-18T20:45:00+00:00",
        "section_count": 1,
        "sections": [
          {
            "id": "prompt.base",
            "title": "Base Prompt",
            "group": "identity",
            "tokens": 510
          }
        ]
      }
    ],
    "folders": [
      {
        "scope": "project",
        "path": "prompts",
        "tokens": 2170,
        "file_count": 6,
        "size_bytes": 11842,
        "last_modified_at": "2026-04-18T20:45:00+00:00"
      }
    ],
    "synthetic": [
      {
        "source_type": "generated",
        "source": null,
        "label": "Core Memories",
        "tokens": 160,
        "section_count": 1,
        "sections": [
          {
            "id": "context.core-memories",
            "title": "Core Memories",
            "group": "memory",
            "tokens": 160
          }
        ]
      }
    ],
    "file_backed_tokens": 4090,
    "synthetic_tokens": 160,
    "last_modified_at": "2026-04-18T20:45:00+00:00"
  }
}
```

When `session_id` is omitted, prompt inspection renders the static role/persona/toolkit context only. When it is provided, session-aware prompt inspection can include the active conversation-history section and corresponding prompt-budget section. This is the same session-aware path used by `/prompt export` in the REPL.

| Field | Type | Description |
|-------|------|-------------|
| `persona` | string\|null | Explicit persona scope used to render the prompt preview |
| `session_id` | string\|null | Session used for session-aware sections, echoed from the query |
| `role` | string | Effective role used to render the prompt preview |
| `resolved_model` | string\|null | Exact resolved model string for the requested `role` + `persona` scope |
| `prompt` | string | Full rendered system prompt text |
| `tool_count` | int | Number of tools currently in the agent's context (enabled + stub) |
| `toolkit_count` | int | Number of toolkit packages contributing tools |
| `prompt_tokens` | int | Estimated token count for the system prompt text |
| `tool_tokens` | int | Estimated token count for all tool schemas (standalone + toolkit) |
| `total_tokens` | int | Sum of `prompt_tokens` and `tool_tokens` |
| `toolkit_breakdown` | array | Per-toolkit token breakdown with guidelines and tool schema counts |
| `budget` | object | Full prompt budget snapshot, including prompt sections and loading decisions |
| `prompt_sources` | object | File, folder, and synthetic-source breakdown for prompt token usage |
| `persona_policy` | object\|null | Summary of the persona's policy, when a persona applies |

The example omits `budget` and `persona_policy`. A failure to build the preview returns `500 internal_error`.

#### `GET /api/v1/server/budget`

Return the prompt and toolkit budget preview the `/budget` REPL command renders: how many tokens the system prompt and tool schemas cost, which toolkits were loaded eagerly or deferred, and how each prompt section fared against the budget.

**Query Parameters**

| Param | Type | Description |
|-------|------|-------------|
| `role` | string | Preview the budget for a specific role (default: orchestrator) |
| `persona` | string | Preview the budget with a specific persona applied |
| `session_id` | string | Make the preview session-aware (active project, conversation history section) |

**Response `200`** — top-level fields:

| Field | Description |
|-------|-------------|
| `role`, `model` | The role and model the preview was built for |
| `tool_count`, `toolkit_count` | Number of tools and toolkits in the assembled agent |
| `prompt_tokens`, `tool_tokens`, `total_tokens` | Estimated token cost of the system prompt, the tool schemas, and both |
| `toolkit_breakdown` | Per-toolkit token cost |
| `prompt_sections` | Per-section inclusion decisions for the system prompt |
| `applied_loading_modes`, `loading_decisions`, `deferred_toolkits`, `toolkit_budget` | How the toolkit token budget (`agents.defaults.toolkitTokenBudget`) was applied |
| `context_window` | The effective context window, or `null` when unknown |

Returns `500 internal_error` if the preview cannot be built.

#### `GET /api/v1/sessions/{id}/budget`

Budget breakdown for an existing session, in the CAP budget-observability shape. The session's stored role and persona are used, so the result matches what the agent sees on that session's next turn.

**Response `200`**

```json
{
  "sections": [
    { "name": "Identity", "included": true, "estimated_tokens": 412, "priority": 0, "shed_reason": null },
    { "name": "Conversation History", "included": false, "estimated_tokens": 0, "priority": 2, "shed_reason": "over_budget" }
  ],
  "total_estimated_tokens": 5120,
  "model_context_window": 131072
}
```

- `priority` is the shed rank: `0` critical (pinned), `1` workflow (pinned), `2` volatile (shed first), `3` unknown.
- `estimated_tokens` is `0` for a section that was not included; `total_estimated_tokens` sums the included sections.
- `model_context_window` falls back to `8192` when the model's context window is unknown.

Returns `404 session_not_found` for an unknown session and `500 internal_error` if the breakdown cannot be built.

#### `GET /api/v1/server/commands`

Return the runtime slash-command catalog that powers REPL help output. This is the HTTP equivalent of `/help` for clients that want to expose command discovery or contextual help without scraping documentation.

**Response `200`**

```json
{
  "sections": [
    {
      "name": "Context & Inspection",
      "commands": [
        {
          "name": "/prompt",
          "usage": "/prompt [export]",
          "description": "Show the rendered system prompt, source breakdowns, or export it to the workspace.",
          "help_description": "Show the rendered system prompt, source breakdowns, or export it to the workspace.",
          "aliases": [],
          "first_arguments": ["export"],
          "section": "Context & Inspection"
        }
      ]
    }
  ],
  "commands": [
    {
      "name": "/help",
      "usage": "/help",
      "description": "Show the command reference.",
      "help_description": "Show the command reference.",
      "aliases": [],
      "first_arguments": [],
      "section": "System & Exit"
    }
  ],
  "count": 31
}
```

| Field | Type | Description |
|-------|------|-------------|
| `sections` | array | Commands grouped by the same help-section headings used in the REPL |
| `commands` | array | Flat list of command metadata for search/filter UIs |
| `count` | int | Total number of commands returned |

> **Breaking change:** `GET /api/v1/server/backstory` has been removed from core. It returned generated `backstory.md` content and source-manifest metadata for the source-file backstory generator, which now lives in the optional `coqui-toolkit-backstory` package. `PATCH /api/v1/personas/{name}` still accepts a `backstory` field that writes `backstory.md` content directly.

## Middleware

### Rate Limiting

The API enforces per-IP rate limiting using an in-memory token bucket. When the limit is exceeded, requests receive `429 Too Many Requests`.

**Default:** 30 requests per 60 seconds per IP.

Configure via `openclaw.json`:

```json
{
  "api": {
    "rateLimit": {
      "maxRequests": 30,
      "windowSeconds": 60
    }
  }
}
```

**Response headers** (on every counted request):

| Header | Description |
|--------|-------------|
| `X-RateLimit-Limit` | Maximum requests allowed per window |
| `X-RateLimit-Remaining` | Remaining requests in current window |

**Rate limited response (`429`):**

```json
{
  "error": "Too many requests. Please try again later.",
  "code": "rate_limited",
  "details": { "retry_after": 2 }
}
```

The response includes a `Retry-After` header (and `details.retry_after`) with the number of seconds to wait: the window divided by the request limit, rounded up.

Exempt endpoints: `GET /api/v1/health`, `OPTIONS` (preflight).

### Request Size Limit

Request bodies are limited to **50 MiB** (52,428,800 bytes). Requests exceeding this limit receive `413 Payload Too Large`.

```json
{
  "error": "Request body exceeds maximum size of 52,428,800 bytes",
  "code": "payload_too_large"
}
```

Only `POST`, `PUT`, and `PATCH` requests are checked. Prompt-bearing fields such as session message prompts, task prompts, and task follow-up input enforce their own stricter **1 MiB** per-field limit.

### Content-Type Enforcement

`POST`, `PUT`, and `PATCH` requests with a body must send a `Content-Type` containing `json` or `multipart/form-data`. Other content types receive `415 Unsupported Media Type`. Requests with an empty body pass. `POST /api/v1/sessions/{id}/files` is exempt so it can take a raw binary body.

```json
{
  "error": "Content-Type must be application/json or multipart/form-data",
  "code": "unsupported_media_type"
}
```

### Idempotency Keys

These creator routes honour an `Idempotency-Key` header: `POST /sessions`, `POST /sessions/{id}/members`, `POST /sessions/{id}/files`, `POST /sessions/{id}/artifacts`, `POST /personas`, `POST /tasks`, `POST /schedules`, and `POST /loops`. The first request runs and its buffered response is stored; a later request with the same key replays that stored response without running the handler again. Streaming responses are never stored. Other routes, including `POST /sessions/{id}/messages`, ignore the header.

A replay also requires the same concrete path and body (multipart bodies compare their fields and file contents). Reusing a key for a different session or a different body returns `409 conflict` without running the handler.

## CORS

With an API key, the server includes CORS headers on all responses and by default allows all origins (`*`); the bearer key still guards every request. Without an API key, the server sends **no** CORS headers by default, refuses any `Host` header other than `127.0.0.1`, `localhost` or `[::1]` (a DNS-rebinding guard), and refuses browser requests that carry an `Origin` you have not listed (`403 forbidden`). Clients that send no `Origin` (curl, the CLI, SDKs) are unaffected. Allow specific browser origins with the `--cors-origin` flag:

```bash
coqui --api-only --cors-origin "http://localhost:3000,https://myapp.com"
```

Preflight `OPTIONS` requests are handled automatically with a `204` response. Browser requests may send the headers `Content-Type`, `Authorization`, and `Accept`. Other headers, including `Idempotency-Key`, `If-Match`, and `Last-Event-ID`, are not in the allowed list, so cross-origin browser code cannot use them.

## Safety

The API server enforces the same layered safety model as the terminal REPL:

1. **Catastrophic Blacklist** — hardcoded patterns that are always checked, in every mode, against destructive commands (`rm -rf /`, `shutdown`, fork bombs, etc.). They cannot be turned off, but they match command text, so a command written to avoid them is not caught. `exec` is host execution, not an isolation boundary; see [Layered Safety](FEATURES.md#layered-safety).
2. **Script Sanitizer** — static analysis of generated PHP code. Blocks `eval`, `exec`, `system`, etc. Disabled with `--unsafe`.
3. **Auto-Approval** — in API mode, tool executions are auto-approved (no interactive prompt). The catastrophic blacklist still applies.

## Concurrency

Each prompt submission runs in a separate `turn:run` child process, and the server polls SQLite for its events, so the ReactPHP event loop stays responsive while agent turns execute. Only one agent run per session is allowed at a time — concurrent requests to the same session return `409 agent_busy`.

## REPL Command Mapping

The API overlaps with the REPL, but it does **not** mirror every slash command. The current HTTP surface focuses on session execution plus read-heavy inspection.

The `/mcp` REPL command itself comes from the optional `coquibot/coqui-toolkit-mcp-client` package (see [docs/COMMANDS.md](COMMANDS.md)), but every API equivalent listed below is core and works whether or not that package is installed.

| REPL Command | API Equivalent | Notes |
|---|---|---|
| `/new` | `POST /api/v1/sessions` | Creates a new session |
| `/sessions` | `GET /api/v1/sessions` | Lists all sessions |
| `/history` | `GET /api/v1/sessions/{id}/messages` | Lists all messages in a session |
| `/model` | `GET /api/v1/config/models` | Lists configured models and the primary model |
| `/config` | `GET /api/v1/config` | Returns current configuration (sanitized) |
| `/config history on\|off` | `PATCH /api/v1/config/context` | Toggles conversation-history system-prompt mode and requires restart |
| `/tasks` | `GET /api/v1/tasks` | Lists background tasks |
| `/task <id>` | `GET /api/v1/tasks/{id}` | Gets task detail |
| `/task-cancel <id>` | `POST /api/v1/tasks/{id}/cancel` | Cancels a running or pending task |
| `/projects` | `GET /api/v1/projects` | Lists projects |
| `—` | `GET /api/v1/server/info` | Returns server runtime status |
| `/toolkits` | `GET /api/v1/toolkits` | Lists all toolkit packages and tools with visibility |
| `/toolkits enable <pkg>` | `POST /api/v1/toolkits/visibility` | Sets package or tool visibility to enabled |
| `/toolkits stub <pkg>` | `POST /api/v1/toolkits/visibility` | Sets package or tool visibility to stub |
| `/toolkits disable <pkg>` | `POST /api/v1/toolkits/visibility` | Sets package or tool visibility to disabled |
| `/mcp list` | `GET /api/v1/mcp/servers` | Lists configured MCP servers with live status |
| `/mcp status <name>` | `GET /api/v1/mcp/servers/{name}` | Shows one MCP server snapshot |
| `/mcp tools <name>` | `GET /api/v1/mcp/servers/{name}/tools` | Lists discovered MCP tools for one server |
| `/mcp search <query> [server]` | `GET /api/v1/mcp/tools/search` | Searches discovered MCP tools |
| `/mcp add <name> <command> [args...]` | `POST /api/v1/mcp/servers` | Creates an MCP server definition |
| `/mcp update <name> <command> [args...]` | `PATCH /api/v1/mcp/servers/{name}` | Updates an MCP server definition |
| `/mcp remove <name>` | `DELETE /api/v1/mcp/servers/{name}` | Deletes an MCP server definition |
| `/mcp enable <name>` | `POST /api/v1/mcp/servers/{name}/enable` | Enables an MCP server |
| `/mcp disable <name>` | `POST /api/v1/mcp/servers/{name}/disable` | Disables an MCP server |
| `/mcp promote <name>` | `POST /api/v1/mcp/servers/{name}/promote` | Forces eager loading for one MCP server toolkit |
| `/mcp demote <name>` | `POST /api/v1/mcp/servers/{name}/demote` | Forces deferred loading for one MCP server toolkit |
| `/mcp auto <name>` | `POST /api/v1/mcp/servers/{name}/auto` | Returns one MCP server toolkit to automatic loading |
| `/mcp connect <name>` | `POST /api/v1/mcp/servers/{name}/connect` | Connects an MCP server immediately |
| `/mcp disconnect <name>` | `POST /api/v1/mcp/servers/{name}/disconnect` | Disconnects an MCP server immediately |
| `/mcp refresh <name>` | `POST /api/v1/mcp/servers/{name}/refresh` | Reconnects and refreshes MCP tools |
| `/mcp test <name>` | `POST /api/v1/mcp/servers/{name}/test` | Tests MCP connectivity and tool discovery |
| `/mcp set-env <name> <ENV_KEY>` | `POST /api/v1/mcp/servers/{name}/env` | Links a secret or env placeholder to an MCP server |
| `/help` | `GET /api/v1/server/commands` | Returns the runtime slash-command catalog |
| `/prompt` | `GET /api/v1/server/prompt` | Outputs the fully constructed system prompt |
| persona preference schema | `GET /api/v1/config/persona-preferences/schema` | Returns the curated app-facing preference editor schema |
| `/budget` | `GET /api/v1/server/budget` | Returns prompt and toolkit budget info |
| `/audit` | `GET /api/v1/audit` | Lists audit entries (approval decisions and questions) with filters |
| `/loops` | `GET /api/v1/loops` | Lists all loops with status and progress |
| `/loops definitions` | `GET /api/v1/loops/definitions` | Shows available loop definitions |
| `/loops status <id>` | `GET /api/v1/loops/{id}` | Detailed status of a specific loop |
| `/loops pause <id>` | `POST /api/v1/loops/{id}/pause` | Pauses a running loop |
| `/loops resume <id>` | `POST /api/v1/loops/{id}/resume` | Resumes a paused loop |
| `/loops stop <id>` | `POST /api/v1/loops/{id}/stop` | Cancels a running or paused loop |
| loop skip-stage (API only) | `POST /api/v1/loops/{id}/skip-stage` | Skips the current blocked stage and reopens the loop |
| loop retry (API only) | `POST /api/v1/loops/{id}/iterations/{iterationId}/retry` | Retries the latest failed iteration |
| `/schedules` | `GET /api/v1/schedules` | Lists schedules |
| `/schedules status <id>` | `GET /api/v1/schedules/{id}` | Shows schedule details |
| `/schedules enable <id>` | `POST /api/v1/schedules/{id}/enable` | Enables a mutable schedule |
| `/schedules disable <id>` | `POST /api/v1/schedules/{id}/disable` | Disables a mutable schedule |
| `/schedules trigger <id>` | `POST /api/v1/schedules/{id}/trigger` | Forces a mutable schedule to run on the next tick |

Mutating REPL workflows such as `/config edit`, `/roles update`, and most schedule management remain REPL-first by design. The narrow `PATCH /api/v1/config/context` route is the exception for safe context toggles that still require restart.

## Quick Reference

| Method | Endpoint | Auth | Description |
|--------|----------|------|-------------|
| `GET` | `/api/v1/health` | No | Server liveness check |
| `GET` | `/api/v1/sessions` | Yes | List sessions |
| `POST` | `/api/v1/sessions` | Yes | Create session |
| `POST` | `/api/v1/sessions/resolve` | Yes | Resolve the latest interactive session for a scope, or create one |
| `GET` | `/api/v1/sessions/{id}` | Yes | Get session |
| `GET` | `/api/v1/sessions/{id}/summary` | Yes | Compact dashboard view of a session |
| `PATCH` | `/api/v1/sessions/{id}` | Yes | Update session metadata |
| `DELETE` | `/api/v1/sessions/{id}` | Yes | Delete session |
| `GET` | `/api/v1/sessions/{id}/members` | Yes | List group session members |
| `PUT` | `/api/v1/sessions/{id}/members` | Yes | Replace the group session member list |
| `POST` | `/api/v1/sessions/{id}/members` | Yes | Add a group session member |
| `DELETE` | `/api/v1/sessions/{id}/members/{persona}` | Yes | Remove a group session member |
| `GET` | `/api/v1/sessions/{id}/budget` | Yes | Prompt budget breakdown for a session (CAP budget shape) |
| `GET` | `/api/v1/sessions/{id}/project` | Yes | Get the session active project |
| `PATCH` | `/api/v1/sessions/{id}/project` | Yes | Set or clear the session active project |
| `GET` | `/api/v1/sessions/{id}/messages` | Yes | List messages |
| `POST` | `/api/v1/sessions/{id}/messages` | Yes | Send prompt (`SSE` by default, `?stream=false` for blocking) |
| `DELETE` | `/api/v1/sessions/{id}/messages/{messageId}` | Yes | Delete a message |
| `POST` | `/api/v1/sessions/{id}/files` | Yes | Upload a content blob (multipart or raw binary) |
| `GET` | `/api/v1/sessions/{id}/files/{fileId}` | Yes | Download a blob by `content_ref` (Range-aware) |
| `GET` | `/api/v1/sessions/{id}/turns` | Yes | List turns |
| `GET` | `/api/v1/sessions/{id}/turns/{turnId}` | Yes | Get turn with messages |
| `GET` | `/api/v1/sessions/{id}/turns/{turnId}/events` | Yes | List stored turn events |
| `GET` | `/api/v1/sessions/{id}/child-runs` | Yes | List child runs |
| `POST` | `/api/v1/sessions/{id}/child-runs` | Yes | Spawn a child run (gated: top-level full-access only; `202`, sync-execute) |
| `GET` | `/api/v1/sessions/{id}/child-runs/{childRunId}` | Yes | Get a single child run |
| `GET` | `/api/v1/sessions/{id}/child-runs/{childRunId}/events` | Yes | Stream a child run's lifecycle events (SSE) |
| `GET` | `/api/v1/config` | Yes | Get config (sanitized) |
| `GET` | `/api/v1/config/context` | Yes | Get the supported app-facing context settings with defaults, metadata, and restart state |
| `PATCH` | `/api/v1/config/context` | Yes | Update supported context settings such as `conversationHistoryInSystemPrompt` and auto-summarize controls |
| `POST` | `/api/v1/config/validate` | Yes | Validate a candidate config payload |
| `GET` | `/api/v1/config/roles` | Yes | List all roles |
| `GET` | `/api/v1/config/roles/{name}` | Yes | Get role detail |
| `GET` | `/api/v1/roles` | Yes | List selectable roles (app-facing alias of `/config/roles`) |
| `GET` | `/api/v1/roles/{name}` | Yes | Get role detail (app-facing alias of `/config/roles/{name}`) |
| `PUT` | `/api/v1/roles/{name}` | Yes | Create (If-None-Match: *) or update (If-Match: version) a custom role |
| `GET` | `/api/v1/config/personas` | Yes | List personas for a picker |
| `GET` | `/api/v1/config/personas/{name}` | Yes | Get one persona with picker policy details |
| `GET` | `/api/v1/config/persona-preferences/schema` | Yes | Schema for the persona preferences editor |
| `GET` | `/api/v1/config/models` | Yes | List available models |
| `GET` | `/api/v1/personas` | Yes | List discovered personas for app pickers |
| `GET` | `/api/v1/personas/{name}` | Yes | Get persona detail |
| `POST` | `/api/v1/personas` | Yes | Create a persona |
| `PATCH` | `/api/v1/personas/{name}` | Yes | Update a persona (soul, model, roles, backstory, context, preferences) |
| `DELETE` | `/api/v1/personas/{name}` | Yes | Delete a non-default persona |
| `GET` | `/api/v1/credentials` | Yes | List credential keys |
| `GET` | `/api/v1/credentials/requirements` | Yes | List declared credential requirements |
| `POST` | `/api/v1/credentials` | Yes | Set a credential |
| `DELETE` | `/api/v1/credentials/{key}` | Yes | Delete a credential |
| `POST` | `/api/v1/tasks` | Yes | Create background task |
| `GET` | `/api/v1/tasks` | Yes | List tasks |
| `GET` | `/api/v1/tasks/{id}` | Yes | Get task detail |
| `POST` | `/api/v1/projects` | Yes | Create project |
| `GET` | `/api/v1/projects` | Yes | List projects |
| `GET` | `/api/v1/projects/{idOrSlug}` | Yes | Get project detail |
| `PATCH` | `/api/v1/projects/{idOrSlug}` | Yes | Update project |
| `DELETE` | `/api/v1/projects/{idOrSlug}` | Yes | Delete archived project |
| `POST` | `/api/v1/projects/{idOrSlug}/archive` | Yes | Archive project |
| `POST` | `/api/v1/projects/{idOrSlug}/activate` | Yes | Activate project |
| `GET` | `/api/v1/tasks/{id}/events` | Yes | Stream task events (SSE) |
| `POST` | `/api/v1/tasks/{id}/input` | Yes | Inject input into running task |
| `POST` | `/api/v1/tasks/{id}/cancel` | Yes | Cancel a task |
| `GET` | `/api/v1/server/stats` | Yes | Database and server statistics |
| `GET` | `/api/v1/server/info` | Yes | Server runtime status: version, memory, tasks, loops, restart state |
| `GET` | `/api/v1/server/instance` | Yes | CAP `InstanceInfo` capability-discovery document |
| `POST` | `/api/v1/server/restart` | Yes | Restart a launcher-managed API process |
| `GET` | `/api/v1/server/commands` | Yes | Get runtime slash-command metadata (`/help` equivalent) |
| `GET` | `/api/v1/server/prompt` | Yes | Get the rendered system prompt, optionally session-aware via `session_id` |
| `GET` | `/api/v1/server/budget` | Yes | Get prompt and toolkit budget state, optionally session-aware via `session_id` |
| `GET` | `/api/v1/toolkits` | Yes | List toolkits and tools with visibility |
| `POST` | `/api/v1/toolkits/visibility` | Yes | Set package or tool visibility |
| `GET` | `/api/v1/mcp/servers` | Yes | List MCP servers with live status and audit fields |
| `POST` | `/api/v1/mcp/servers` | Yes | Create an MCP server |
| `GET` | `/api/v1/mcp/servers/{name}` | Yes | Get one MCP server snapshot |
| `PATCH` | `/api/v1/mcp/servers/{name}` | Yes | Update one MCP server |
| `DELETE` | `/api/v1/mcp/servers/{name}` | Yes | Delete one MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/enable` | Yes | Enable an MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/disable` | Yes | Disable an MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/promote` | Yes | Force eager loading for one MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/demote` | Yes | Force deferred loading for one MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/auto` | Yes | Return one MCP server to automatic loading |
| `POST` | `/api/v1/mcp/servers/{name}/connect` | Yes | Connect an MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/disconnect` | Yes | Disconnect an MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/refresh` | Yes | Refresh discovered MCP tools |
| `POST` | `/api/v1/mcp/servers/{name}/test` | Yes | Test MCP connectivity |
| `GET` | `/api/v1/mcp/servers/{name}/tools` | Yes | List discovered tools for one MCP server |
| `GET` | `/api/v1/mcp/tools/search` | Yes | Search discovered MCP tools |
| `POST` | `/api/v1/mcp/servers/{name}/env` | Yes | Link env config to an MCP server |
| `POST` | `/api/v1/mcp/servers/{name}/auth` | Yes | Run browser-based OAuth for an MCP server (requires optional `coquibot/coqui-toolkit-mcp-client`) |
| `GET` | `/api/v1/schedules` | Yes | List schedules |
| `GET` | `/api/v1/schedules/{id}` | Yes | Get schedule |
| `POST` | `/api/v1/schedules` | Yes | Create schedule |
| `PATCH` | `/api/v1/schedules/{id}` | Yes | Update mutable schedule |
| `DELETE` | `/api/v1/schedules/{id}` | Yes | Delete mutable schedule |
| `POST` | `/api/v1/schedules/{id}/enable` | Yes | Enable mutable schedule |
| `POST` | `/api/v1/schedules/{id}/disable` | Yes | Disable mutable schedule |
| `POST` | `/api/v1/schedules/{id}/trigger` | Yes | Force mutable schedule to run on next tick |
| `GET` | `/api/v1/schedules/stats` | Yes | Aggregate schedule counts |
| `GET` | `/api/v1/schedules/upcoming` | Yes | Enabled schedules due within a window |
| `GET` | `/api/v1/schedules/{id}/runs` | Yes | Recent background task runs for a schedule |
| `POST` | `/api/v1/loops` | Yes | Create and start a loop |
| `GET` | `/api/v1/loops` | Yes | List loops |
| `GET` | `/api/v1/loops/active/count` | Yes | Number of running loops |
| `GET` | `/api/v1/loops/definitions` | Yes | List loop definitions |
| `GET` | `/api/v1/loops/definitions/{name}` | Yes | Get one loop definition (with version) |
| `PUT` | `/api/v1/loops/definitions/{name}` | Yes | Create (If-None-Match: *) or update (If-Match: version) a loop definition |
| `DELETE` | `/api/v1/loops/definitions/{name}` | Yes | Delete a loop definition |
| `GET` | `/api/v1/loops/{id}` | Yes | Get loop details |
| `PATCH` | `/api/v1/loops/{id}` | Yes | Update editable loop fields |
| `DELETE` | `/api/v1/loops/{id}` | Yes | Delete a terminal loop |
| `GET` | `/api/v1/loops/{id}/live` | Yes | CAP loop-live snapshot (status, budget, current stages) |
| `GET` | `/api/v1/loops/{id}/events` | Yes | Stream loop progress nudges (SSE) |
| `GET` | `/api/v1/loops/{id}/history` | Yes | Full iteration timeline with stage results |
| `GET` | `/api/v1/loops/{id}/metrics` | Yes | Aggregate loop counts and timings |
| `POST` | `/api/v1/loops/{id}/pause` | Yes | Pause a running loop |
| `POST` | `/api/v1/loops/{id}/resume` | Yes | Resume a paused loop |
| `POST` | `/api/v1/loops/{id}/stop` | Yes | Cancel a running or paused loop |
| `POST` | `/api/v1/loops/{id}/skip-stage` | Yes | Skip the current actionable non-running stage |
| `GET` | `/api/v1/loops/{id}/iterations` | Yes | List loop iterations |
| `GET` | `/api/v1/loops/{id}/iterations/{iterationId}` | Yes | Get iteration with stages |
| `POST` | `/api/v1/loops/{id}/iterations/{iterationId}/retry` | Yes | Retry the latest failed iteration |
| `GET` | `/api/v1/audit` | Yes | List audit entries with filters and pagination |
| `GET` | `/api/v1/sessions/{id}/audit` | Yes | List audit entries for one session |
| `POST` | `/api/v1/sessions/{id}/artifacts` | Yes | Create artifact |
| `GET` | `/api/v1/sessions/{id}/artifacts` | Yes | List artifacts |
| `GET` | `/api/v1/sessions/{id}/artifacts/{artifactId}` | Yes | Get artifact |
| `PATCH` | `/api/v1/sessions/{id}/artifacts/{artifactId}` | Yes | Update artifact title, content, metadata, or project link |
| `DELETE` | `/api/v1/sessions/{id}/artifacts/{artifactId}` | Yes | Delete artifact |
| `GET` | `/api/v1/sessions/{id}/questions` | Yes | List pending structured questions |
| `POST` | `/api/v1/sessions/{id}/questions/{questionId}/answer` | Yes | Answer a structured question by id |
| `POST` | `/api/v1/sessions/{id}/turns/{turnId}/answer` | Yes | Answer a turn's pending question (Core answer path) |

Mutation-heavy workflows for roles, summarization, and update continue to live primarily in the REPL and agent tool layer. API restart now exposes explicit restart-state metadata over HTTP for app clients.
