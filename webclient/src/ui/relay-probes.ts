import type { RelayCandidate, RelaySample } from '../core/contracts';
import { SAMPLE_TTL } from '../core/relay-routing';

// Page-local only. Never wait for probes before issuing a real connection.
export class RelayProbes {
  private key = '';
  private started = 0;
  private readonly cache = new Map<string, { at: number; rtt: number }>();
  private running?: AbortController;

  update(rows: RelayCandidate[], version: number): RelaySample[] {
    if (document.hidden) {
      this.stop();
      return [];
    }
    const now = Date.now();
    const key = JSON.stringify([version, rows]);
    if (key !== this.key || now < this.started || now - this.started >= SAMPLE_TTL) {
      this.stop();
      this.key = key;
      this.started = now;
      if (rows.length && !document.hidden && typeof WebSocket !== 'undefined') {
        const controller = this.running = new AbortController();
        const pending = rows.slice(0, 16);
        const probe = async () => {
          while (pending.length && !controller.signal.aborted && !document.hidden) {
            const row = pending.shift()!;
            const rtt = await measure(row.ws_url, controller.signal);
            if (!controller.signal.aborted) this.cache.set(row.uid, { at: Date.now(), rtt });
          }
        };
        for (let i = 0; i < Math.min(4, rows.length); i++) void probe();
      }
    }
    const reports: RelaySample[] = [];
    for (const [uid, { at, rtt }] of this.cache) {
      if (now >= at && now - at < SAMPLE_TTL) reports.push([uid, rtt, rtt > 0, now - at]);
    }
    return reports;
  }

  stop(): void {
    this.running?.abort();
    this.running = undefined;
    this.cache.clear();
    this.key = '';
    this.started = 0;
  }
}

function measure(url: string, signal: AbortSignal): Promise<number> {
  return new Promise(resolve => {
    const start = performance.now();
    let ws: WebSocket;
    try {
      ws = new WebSocket(url);
    } catch {
      resolve(0);
      return;
    }
    const timeout = setTimeout(() => finish(0), 1500);
    const abort = () => finish(0);
    signal.addEventListener('abort', abort, { once: true });
    function finish(value: number) {
      clearTimeout(timeout);
      signal.removeEventListener('abort', abort);
      ws.onopen = ws.onerror = ws.onclose = null;
      try { ws.close(); } catch { /* already closed */ }
      resolve(value);
    }
    ws.onopen = () => finish(Math.max(1, Math.min(1500, Math.round(performance.now() - start))));
    ws.onerror = ws.onclose = abort;
  });
}
