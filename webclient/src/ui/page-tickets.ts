import type { SessionConfig } from '../core/contracts';
import type { RdGlobalConfig } from './common';

// The console issues a 60 s share ticket. Leave time for one missed ping.
const SHARE_LEASE_MS = 60_000;

/** One page owns all of its connections, including side panels and retries. */
export class PageTickets {
  private pending?: Promise<string | null>;
  private timer?: ReturnType<typeof setInterval>;
  private expiryTimer?: ReturnType<typeof setTimeout>;
  private deadline = Infinity;
  private controller?: AbortController;
  ended = false;

  constructor(private readonly cfg: RdGlobalConfig, private readonly onEnded: () => void) {
    // Never copy a render-time ticket into a reconnect or a separate panel.
    delete cfg.signalToken;
    const share = cfg.share;
    if (share) {
      this.extendLease(Date.now());
      const seconds = Math.min(20, Math.max(5, share.pingSeconds));
      this.timer = setInterval(() => void this.refresh(), seconds * 1000);
      window.addEventListener('pagehide', this.pageHidden);
      document.addEventListener('visibilitychange', this.visibilityChanged);
    }
  }

  private readonly visibilityChanged = (): void => {
    if (!document.hidden) void this.refresh();
  };

  private readonly pageHidden = (): void => {
    const share = this.cfg.share;
    if (share && !this.ended) {
      void this.post(share.endUrl, true).catch(() => undefined);
      this.end();
    }
  };

  dispose(): void {
    this.ended = true;
    this.controller?.abort();
    clearInterval(this.timer);
    clearTimeout(this.expiryTimer);
    if (this.cfg.share) {
      window.removeEventListener('pagehide', this.pageHidden);
      document.removeEventListener('visibilitychange', this.visibilityChanged);
    }
  }

  private end(): null {
    if (!this.ended) {
      this.dispose();
      this.onEnded();
    }
    return null;
  }

  private extendLease(requestedAt: number): void {
    const share = this.cfg.share!;
    this.deadline = Math.min(share.expiresAt * 1000, requestedAt + SHARE_LEASE_MS);
    clearTimeout(this.expiryTimer);
    this.expiryTimer = setTimeout(() => this.end(), Math.max(0, this.deadline - Date.now()));
  }

  private post(url: string, keepalive = false): Promise<Response> {
    const share = this.cfg.share;
    const csrf = share ? share.csrfToken : this.cfg.ticketRefresh!.csrfToken;
    return fetch(url, {
      method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
      redirect: 'manual', keepalive, signal: keepalive ? undefined : this.controller?.signal,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify(share ? { token: share.token, session: share.session } : { my_id: this.cfg.myId }),
    });
  }

  refresh(): Promise<string | null> {
    if (this.ended) return Promise.resolve(null);
    // Let the calling panel finish initializing before an expired grant closes it.
    if (Date.now() >= this.deadline) return Promise.resolve().then(() => this.end());
    if (!this.pending) this.pending = this.request().finally(() => { this.pending = undefined; });
    return this.pending;
  }

  private async request(): Promise<string | null> {
    const start = Date.now();
    const controller = new AbortController();
    this.controller = controller;
    const timeout = setTimeout(() => controller.abort(), 10_000);
    try {
      const share = this.cfg.share;
      const r = await this.post(share ? share.pingUrl : this.cfg.ticketRefresh!.url);
      if (r.type === 'opaqueredirect' || [401, 403, 404, 410, 419, 422].includes(r.status)) return this.end();
      if (!r.ok) return null;
      const body = await r.json() as { signal_token?: unknown };
      if (this.ended || Date.now() >= this.deadline) return this.end();
      if (typeof body.signal_token !== 'string') return null;
      if (share) this.extendLease(start);
      // An empty string is valid on standalone installations with no console link.
      return body.signal_token;
    } catch {
      return null;
    } finally {
      clearTimeout(timeout);
      this.controller = undefined;
    }
  }
}

/** Legacy pages with no refresh endpoint retain their original connection path. */
export function withTicket(
  tickets: PageTickets | undefined, config: SessionConfig, current: () => boolean,
  connect: () => void, unavailable: () => void,
): void {
  if (!tickets) {
    if (current()) connect();
    return;
  }
  delete config.signalToken;
  void tickets.refresh().then((token) => {
    if (tickets.ended || !current()) return;
    if (token === null) return unavailable();
    config.signalToken = token;
    connect();
  });
}
