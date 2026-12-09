/**
 * Lightweight Mercure SSE client for Web (TypeScript / React).
 * Handles JWT renewal, exponential backoff, message ID deduplication, and cleanup.
 */
export interface MercureClientOptions {
  hubUrl: string;
  topics: string[];
  fetchToken: () => Promise<string>;
  onMessage: (event: { id: string | null; data: unknown }) => void;
  onError?: (error: unknown) => void;
  maxRetries?: number;
}

export function createMercureSubscriber(options: MercureClientOptions): () => void {
  let closed = false;
  let retryCount = 0;
  let lastEventId: string | null = null;
  let source: EventSource | null = null;
  let reconnectTimer: ReturnType<typeof setTimeout> | null = null;
  const seenIds = new Set<string>();

  const connect = async () => {
    if (closed) return;
    try {
      const token = await options.fetchToken();
      const url = new URL(options.hubUrl);
      options.topics.forEach((topic) => url.searchParams.append('topic', topic));
      url.searchParams.set('authorization', token);
      if (lastEventId) {
        url.searchParams.set('Last-Event-ID', lastEventId);
      }

      source = new EventSource(url.toString());
      source.onopen = () => {
        retryCount = 0;
      };
      source.onmessage = (ev) => {
        if (ev.lastEventId) {
          if (seenIds.has(ev.lastEventId)) return;
          seenIds.add(ev.lastEventId);
          if (seenIds.size > 500) {
            const first = seenIds.values().next().value;
            if (first !== undefined) seenIds.delete(first);
          }
          lastEventId = ev.lastEventId;
        }
        try {
          options.onMessage({ id: ev.lastEventId || null, data: JSON.parse(ev.data) });
        } catch {
          options.onMessage({ id: ev.lastEventId || null, data: ev.data });
        }
      };
      source.onerror = (err) => {
        options.onError?.(err);
        source?.close();
        scheduleReconnect();
      };
    } catch (err) {
      options.onError?.(err);
      scheduleReconnect();
    }
  };

  const scheduleReconnect = () => {
    if (closed) return;
    const maxRetries = options.maxRetries ?? 10;
    if (retryCount >= maxRetries) return;
    const delayMs = Math.min(30_000, 1_000 * 2 ** retryCount);
    retryCount += 1;
    reconnectTimer = setTimeout(() => {
      void connect();
    }, delayMs);
  };

  void connect();

  return () => {
    closed = true;
    if (reconnectTimer) clearTimeout(reconnectTimer);
    source?.close();
  };
}
