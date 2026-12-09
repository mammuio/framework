/**
 * React Native / Expo SSE adapter example.
 * Note: React Native does not provide a standard browser EventSource.
 * Use `react-native-sse` (tested with Expo SDK 51+ / RN 0.74+) and fall back to REST polling
 * when the app is backgrounded or SSE is unavailable.
 */
export interface MobileRealtimeOptions {
  hubUrl: string;
  topics: string[];
  fetchToken: () => Promise<string>;
  fetchFallback: () => Promise<void>;
  onMessage: (payload: unknown) => void;
}

export function createMobileRealtimeHint(): string {
  return 'Use react-native-sse with AppState listener to pause SSE in background and trigger REST sync on foreground.';
}
