import type { SessionConfig, SessionTicket, UiCommand } from '../core/contracts';
import { trustedMap } from '../core/relay-routing';
import { RelayProbes } from './relay-probes';
import { tl } from '../i18n';
import type { RdGlobalConfig } from './common';

// The console issues a 60 s share ticket. Leave time for one missed ping.
const SHARE_LEASE_MS = 60_000;
type Admission = SessionTicket | 'unavailable' | null;

// A token and its relay route belong to the same response. Explicit nulls
// mean the managed pool has no web node. Older consoles omit the fields.
function admission(cfg: RdGlobalConfig, body: Record<string, unknown>): Admission {
  const { signal_token: signalToken, ws_relay_url: wsRelayUrl, relay_server: relayServer,
    relay_node_uid: relayNodeUid, relay_pool_version: relayPoolVersion } = body;
  if (typeof signalToken !== 'string') return null;
  const version = body.relay_candidate_version;
  if (relayPoolVersion != null && version != null && relayPoolVersion !== version) return 'unavailable';
  if (version != null && version !== 0) {
    if (typeof version !== 'number' || version <= 0) return 'unavailable';
    const rows = trustedMap(body.relay_candidates, version);
    if (!rows.length) return 'unavailable';
    const first = rows.find(row => row.uid === relayNodeUid) ?? rows[0];
    return {
      signalToken, wsRelayUrl: first.ws_url, relayServer: first.relay_server, relayNodeUid: first.uid,
      relayPoolVersion: version, relayCandidateVersion: version, relayCandidates: rows,
    };
  }
  if (relayServer == null && relayNodeUid == null && relayPoolVersion == null) {
    if (!('ws_relay_url' in body)) {
      // A response from an older backend is usable only on a legacy page.
      if (cfg.relayServer != null || cfg.relayNodeUid != null || cfg.relayPoolVersion != null) return 'unavailable';
      return { signalToken, wsRelayUrl: cfg.wsRelayUrl, relayServer: null, relayNodeUid: null, relayPoolVersion: null };
    }
    if (typeof wsRelayUrl !== 'string' || !wsRelayUrl) return 'unavailable';
    return { signalToken, wsRelayUrl, relayServer: null, relayNodeUid: null, relayPoolVersion: null };
  }
  if (typeof wsRelayUrl !== 'string' || !/^wss:\/\//i.test(wsRelayUrl)
    || typeof relayServer !== 'string' || !relayServer || typeof relayNodeUid !== 'string' || !relayNodeUid
    || typeof relayPoolVersion !== 'number' || !Number.isInteger(relayPoolVersion) || relayPoolVersion <= 0) {
    return 'unavailable';
  }
  return { signalToken, wsRelayUrl, relayServer, relayNodeUid, relayPoolVersion };
}

/** One page owns all of its connections, including side panels and retries. */
export class PageTickets {
  private readonly probes = new RelayProbes();
  private latest?: Pick<SessionTicket, 'relayCandidates' | 'relayCandidateVersion'>;
  private pending?: Promise<Admission>;
  private timer?: ReturnType<typeof setInterval>;
  private expiryTimer?: ReturnType<typeof setTimeout>;
  private deadline = Infinity;
  private controller?: AbortController;
  ended = false;

  constructor(private readonly cfg: RdGlobalConfig, private readonly onEnded: () => void) {
    // Never copy a render-time ticket into a reconnect or a separate panel.
    delete cfg.signalToken;
    if (cfg.relayPoolVersion == null || cfg.relayPoolVersion === cfg.relayCandidateVersion) {
      this.latest = {
        relayCandidates: trustedMap(cfg.relayCandidates, cfg.relayCandidateVersion),
        relayCandidateVersion: cfg.relayCandidateVersion,
      };
      this.resumeProbes();
    }
    document.addEventListener('visibilitychange', this.visibilityChanged);
    const share = cfg.share;
    if (share) {
      this.extendLease(Date.now());
      const seconds = Math.min(20, Math.max(5, share.pingSeconds));
      this.timer = setInterval(() => void this.refresh(), seconds * 1000);
      window.addEventListener('pagehide', this.pageHidden);
    }
  }

  private readonly visibilityChanged = (): void => {
    if (document.hidden) this.probes.stop();
    else if (!this.ended) {
      this.resumeProbes();
      if (this.cfg.share) void this.refresh();
    }
  };

  private resumeProbes(): void {
    if (this.latest?.relayCandidates) {
      this.probes.update(this.latest.relayCandidates, this.latest.relayCandidateVersion ?? 0);
    }
  }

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
    this.probes.stop();
    document.removeEventListener('visibilitychange', this.visibilityChanged);
    if (this.cfg.share) window.removeEventListener('pagehide', this.pageHidden);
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
    const book = this.cfg.ticketRefresh?.book;
    const scope = book ? { book, id: (this.cfg.peerId ?? '').replace(/\s+/g, '') } : {};
    return fetch(url, {
      method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
      redirect: 'manual', keepalive, signal: keepalive ? undefined : this.controller?.signal,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify(share ? { token: share.token, session: share.session } : { my_id: this.cfg.myId, ...scope }),
    });
  }

  async refresh(): Promise<string | null> {
    const ticket = await this.admit();
    return ticket && ticket !== 'unavailable' ? ticket.signalToken : null;
  }

  async admit(fresh = false): Promise<Admission> {
    // A background share ping already in flight can predate a node switch.
    if (fresh && this.pending) await this.pending;
    if (this.ended) return null;
    // Let the calling panel finish initializing before an expired grant closes it.
    if (Date.now() >= this.deadline) return Promise.resolve().then(() => this.end());
    if (!this.pending) this.pending = this.request().finally(() => { this.pending = undefined; });
    return this.pending;
  }

  private async request(): Promise<Admission> {
    const start = Date.now();
    const controller = new AbortController();
    this.controller = controller;
    const timeout = setTimeout(() => controller.abort(), 10_000);
    try {
      const share = this.cfg.share;
      const r = await this.post(share ? share.pingUrl : this.cfg.ticketRefresh!.url);
      if (r.type === 'opaqueredirect' || [401, 403, 404, 410, 419, 422].includes(r.status)) return this.end();
      if (!r.ok) return null;
      const body = await r.json() as Record<string, unknown>;
      if (this.ended || Date.now() >= this.deadline) return this.end();
      if (typeof body.signal_token !== 'string') return null;
      if (share) this.extendLease(start);
      // An empty string is valid on standalone installations with no console link.
      const ticket = admission(this.cfg, body);
      if (ticket && ticket !== 'unavailable' && ticket.relayCandidates) {
        this.latest = { relayCandidates: ticket.relayCandidates, relayCandidateVersion: ticket.relayCandidateVersion };
        ticket.relaySamples = this.probes.update(ticket.relayCandidates, ticket.relayCandidateVersion!);
        ticket.relaySamplesAt = Date.now();
      } else {
        this.latest = undefined;
        this.probes.stop();
      }
      return ticket;
    } catch {
      return null;
    } finally {
      clearTimeout(timeout);
      this.controller = undefined;
    }
  }
}

type Failure = (detail?: string) => void;

/** Owned by the user's connection attempt, independent of workers and pings. */
export class RelayAttempt {
  private retried = false;
  private readonly failed = new Set<string>();

  connected(): void {
    this.failed.clear();
    this.retried = false;
  }

  onMismatch(tickets: PageTickets | undefined, current: () => boolean, fail: Failure) {
    return async (worker: Worker, failedUid?: string): Promise<void> => {
      if (!current() || tickets?.ended) return;
      if (!tickets) return fail(tl('relay_mismatch'));
      if (failedUid) {
        if (this.failed.has(failedUid) || this.failed.size >= 2) return fail(tl('relay_unavailable'));
        this.failed.add(failedUid);
      } else {
        if (this.retried) return fail(tl('relay_mismatch'));
        this.retried = true;
      }
      let ticket = await tickets.admit(true);
      if (!current() || tickets.ended) return;
      if (!ticket || ticket === 'unavailable') return fail(tl('relay_unavailable'));
      if (this.failed.size) {
        if (!ticket.relayCandidates?.some(row => !this.failed.has(row.uid))) return fail(tl('relay_unavailable'));
        ticket = { ...ticket, excludedRelays: [...this.failed] };
      }
      worker.postMessage({ c: 'renewRelay', ticket } satisfies UiCommand);
    };
  }
}

/** Legacy pages with no refresh endpoint retain their original connection path. */
export function withTicket(
  tickets: PageTickets | undefined, config: SessionConfig, current: () => boolean,
  connect: () => void, unavailable: Failure, attempt = new RelayAttempt(),
): (worker: Worker, failedUid?: string) => Promise<void> {
  if (!tickets) {
    if (current()) connect();
  } else {
    delete config.signalToken;
    void tickets.admit().then((ticket) => {
      if (tickets.ended || !current()) return;
      if (ticket === null) return unavailable();
      if (ticket === 'unavailable') return unavailable(tl('relay_unavailable'));
      delete config.excludedRelays;
      delete config.relayCandidates;
      delete config.relayCandidateVersion;
      delete config.relaySamples;
      delete config.relaySamplesAt;
      Object.assign(config, ticket);
      connect();
    });
  }
  // The handler does not close over config or the user's plaintext password.
  return attempt.onMismatch(tickets, current, unavailable);
}
