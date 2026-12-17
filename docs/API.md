---
title: Local chat API
description: "Connect a frontend to a workspace, retry messages and follow child agents over HTTP"
---

# Local chat API

Start the server explicitly in a trusted directory. This single-user interface uses PHP's built-in HTTP server on `127.0.0.1:3300`. Keep it on your machine. **The default bearer key grants access to conversations and to PHP, shell and file edits as the server user, including outside the workspace.** To force [read-only execution](TOOLKITS.md#request-a-sandbox), set `tools.sandbox` to `true` in the server config. Clients cannot override that setting.

```sh
export COQUI_API_KEY="$(php -r 'echo bin2hex(random_bytes(32));')"
bin/coqui api --workspace ./workspace
```

Use `--port` to change ports and `--config` to select a server configuration. A browser frontend on another origin needs an exact `COQUI_API_ORIGIN` such as `http://localhost:5173` set before launch. Keep the key out of URLs, shared frontend builds and version control. The server and workers use the local provider login. The HTTP bearer key is separate from provider credentials.

## Send and reconnect

In a shell with the same key, create a session and copy its `id` into the second request. All paths below use the `/api/v1` prefix.

```sh
api=http://127.0.0.1:3300/api/v1
auth="Authorization: Bearer $COQUI_API_KEY"
curl -sS -H "$auth" -H 'Content-Type: application/json' -d '{}' "$api/sessions"
session=REPLACE_WITH_SESSION_ID
curl -sS -H "$auth" -H 'Content-Type: application/json' \
  -d '{"prompt":"List this workspace","request_id":"example-1"}' "$api/sessions/$session/messages"
curl -sS -H "$auth" "$api/sessions/$session"
```

1. Save the session ID. The server selects the configured model, defaulting to `codex/default`.
2. Generate a fresh `request_id` per message. Use up to 128 ASCII letters, digits or `._:-`. Reuse it with the same prompt if the connection drops. The server returns `202` and a turn record on acceptance, or `200` and the original record on replay. Omitting the ID forfeits retry protection.
3. Poll the turn by its `id` while its status is `queued` or `running`. A `completed` turn has an `answer`. A `failed` turn may have an `error`, including instructions for ChatGPT sign-in. After resolving a failure, use a new request ID to run again.
4. After reconnecting, fetch the session snapshot. Render turns and children by ID. Each child has a separate session and can keep running during the next parent turn.

| Method and path | Response |
| --- | --- |
| `GET /health` | Server readiness. Provider sign-in is checked when a turn runs. |
| `GET /sessions` | `sessions` with the 20 most recently updated main sessions |
| `POST /sessions` | `201` with `id` and `model`. Send an empty JSON object. |
| `GET /sessions/{id}` | Session metadata, `turns` and `children` |
| `POST /sessions/{id}/messages` | A turn record. Send `prompt` and optional `request_id`. |
| `GET /sessions/{id}/messages` | `messages` with completed user and assistant text |
| `GET /sessions/{id}/turns` | `turns` in submission order |
| `GET /sessions/{id}/turns/{turn}` | One record with `id`, `session_id`, `request_id`, `prompt`, `status`, `answer` and `error` |
| `GET /sessions/{id}/children` | `children` with each child turn and result |

A session accepts one outstanding turn across CLI and HTTP. A different prompt with the same request ID, an occupied session, direct sends to a child or a different server model return `409`. Malformed requests return `400`, missing or incorrect keys `401`, unknown IDs `404` and bodies over 128 KiB `413`.

## Scope

A short-lived PHP process runs each submitted turn. A lost request can be retried with its ID. Interrupted workers are never reissued automatically. A queued turn that never starts expires on inspection after 60 seconds. Dead process detection for running turns requires the POSIX extension. A live but hung worker may still hold its session.

This is a smaller contract than the legacy API. Clients poll for results. There is no streaming, cancellation, queue daemon or automatic parent turn on completion. See the [T3 Code research](research/t3-code-api.md) for the design tradeoffs.
