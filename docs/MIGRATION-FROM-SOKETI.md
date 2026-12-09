# Migração de Soketi / Pusher para Mammu Realtime

Este guia documenta a transição gradual de Soketi (Pusher-compatible WebSockets) para o módulo `Mammu\Realtime` (suportando `PusherRealtimeTransport` e `MercureRealtimeTransport`).

## Inventário de Capacidades

| Recurso | Soketi / Pusher | Mercure (SSE) | Equivalência |
| :--- | :--- | :--- | :--- |
| Canais públicos | Sim | Sim | Direta |
| Canais privados | Sim (`private-*`) | Sim (JWT `mercure.subscribe`) | Direta |
| Publicação multi-tópico | Sim (até 100 canais) | Sim (múltiplos `topic`) | Direta |
| Presence channels | Sim (`presence-*`) | Não nativo | Usar `Mammu\Realtime\PresenceService` |
| Client events | Sim (`client-*`) | Não (SSE é unidirecional) | Usar endpoint HTTP REST |
| Replay / Last-Event-ID | Não nativo | Sim | Mercure superior |

## Estratégia de Dual Publishing e Rollout

1. **Fase 1**: Manter Soketi ativo e introduzir `PusherRealtimeTransport` via `Mammu\Realtime\RealtimeManager`.
2. **Fase 2**: Habilitar `PresenceService` independente (`CachePresenceStore` sobre PSR-16) para não depender de callbacks de disconnect.
3. **Fase 3**: Migrar clientes Web/Mobile para `MercureRealtimeTransport` com deduplicação por `messageId` e fallback REST.
4. **Rollback**: Alterar a configuração do driver de `mercure` para `pusher` sem remover o Soketi durante a janela de transição.
