---
title: T3 Code’s frontend API and background agents
description: "How T3 Code handles concurrent runs, child results and reconnects, with a smaller HTTP design for Coqui"
---

# T3 Code’s frontend API and background agents

**Recommendation.** Keep Coqui’s terminal path independent. Let an optional HTTP frontend submit work, inspect durable state and reconnect without starting a second turn.

## Upstream T3 Code

Reviewed [pingdotgg/t3code at f6531e44](https://github.com/pingdotgg/t3code/commit/f6531e4484f9b1bb3ac8f1a44381204ba09a1913) on 2026-12-16. This describes that revision’s client contract. No local build or fork was assumed to match it.

**Sending a message.** Web, desktop and mobile share a [client runtime][architecture]. The workspace server [checks the protocol and authenticates the WebSocket upgrade at `/ws`][upgrade]. It owns provider processes. For example, [Codex uses its CLI login][signin] and the server adapter sends [`turn/start`][start] and handles [`turn/completed`][end].

The [client builds `message.dispatch`][client] with command, thread and message IDs plus delivery intent or queue mode. [`orchestration.dispatchCommand`][methods] returns [a sequence number][result]. The server [commits events, current state, a receipt and pending work together][commit] before workers call providers. The reply acknowledges that commit. A [matching receipt][receipt] lets a retry recover the original sequence.

**Concurrent turns.** [Dispatch locks are per thread][lock]. [Workers can run concurrently][worker]. Within a thread, [preparing, starting, running and waiting all count as active][policy]. A follow-up can [steer the current turn or queue on the server](https://t3.codes/docs/composer#send-while-the-agent-is-working). Even an immediate start [queues behind an active run][queue]. Stop or server restart [pauses the ordered queue until resumed][pause].

**Children.** [T3 distinguishes delegated and provider-native agents](https://t3.codes/docs/subagents). A delegated child has an interactive thread, its own approvals and at most the parent’s permissions. Parent Stop cascades. A provider-native child is read-only in T3 and routes approvals through the parent. For a local delegation, [the parent task links its originating run to a child thread][child]. [Result delivery has separate state][delivery], so [recovery can revisit unfinished deliveries][recovery] after the child finishes.

**Subscriptions and history.** [`orchestration.subscribeShell` and `orchestration.subscribeThread`][methods] are [streaming RPCs][streams]. The [shell is a partial index][shell]. Views [share one live subscription per open thread][cache]. Older items use [HTTP GET `/api/orchestration/threads/:threadId/history`][history] with a [page cursor][page]. That cursor serves a different purpose from the live event sequence. [The server retains only a limited event window][commit].

**Reconnect.** [One supervisor retries transient failures with backoff and jitter][retry]. [Subscriptions resume automatically, mutations do not][cache]. The client saves the cursor with applied state. The server [subscribes before reading history][snapshot], [replays after `afterSequence` through a fixed sequence, then streams live changes][replay]. Clients deduplicate overlap by sequence. A [stale or future cursor][snapshot] or [excessive replay][budget] triggers a fresh snapshot.

## What Coqui adopted

- The [local API](../API.md) shares [AgentRunner](../../src/Agent/AgentRunner.php) and [SessionStorage](../../src/Storage/SessionStorage.php) with the terminal. A unique session and request ID pair makes retries safe. The server returns `202` with a durable turn ID and runs the provider outside the transaction. A busy session rejects a second send with `409`.
- Each [child](../../src/Toolkit/BackgroundToolkit.php) gets a separate session linked to its parent session. Results remain readable through HTTP, `/jobs` or `agent_status`. Finishing a child never injects a message or spends another parent turn.
- Clients poll authenticated snapshots. If live updates become necessary, add resumable events with snapshot recovery on gaps. Cancellation, delivery acknowledgments, a global worker limit and per-turn child links remain future options.

[architecture]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/internals/01_architecture.md#L3-L21
[upgrade]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/ws.ts#L5008-L5029
[signin]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/user/providers-codex.md#L1-L12
[start]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Adapters/CodexAdapter.ts#L9105-L9119
[end]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Adapters/CodexAdapter.ts#L8631-L8655
[client]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/client-runtime/src/operations/commands.ts#L995-L1024
[methods]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/contracts/src/orchestrationV2.ts#L4402-L4425
[result]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/contracts/src/orchestrationV2.ts#L4530-L4533
[commit]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/internals/01_architecture.md#L30-L48
[receipt]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Orchestrator.ts#L18775-L18820
[lock]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Orchestrator.ts#L19206-L19230
[worker]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/EffectWorker.ts#L1108-L1120
[policy]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/CommandPolicy.ts#L132-L163
[queue]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Orchestrator.ts#L9108-L9121
[pause]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/user/composer.md#L156-L164
[child]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Orchestrator.ts#L11212-L11281
[delivery]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/contracts/src/orchestrationV2.ts#L843-L874
[recovery]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/Orchestrator.ts#L19734-L19779
[streams]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/contracts/src/rpc.ts#L2483-L2499
[shell]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/internals/09_connection-runtime.md#L43-L57
[cache]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/internals/09_connection-runtime.md#L70-L79
[history]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/contracts/src/environmentHttp.ts#L831-L873
[page]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/packages/client-runtime/src/state/threadHistoryHttp.ts#L18-L58
[snapshot]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/ws.ts#L1610-L1693
[replay]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/ws.ts#L1730-L1766
[budget]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/apps/server/src/orchestration-v2/ThreadStream.ts#L125-L143
[retry]: https://github.com/pingdotgg/t3code/blob/f6531e4484f9b1bb3ac8f1a44381204ba09a1913/docs/internals/09_connection-runtime.md#L7-L20
