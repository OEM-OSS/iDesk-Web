import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { buildSessionConfig, type RdGlobalConfig } from './common';
import { PageTickets, RelayAttempt, withTicket } from './page-tickets';
import { tl } from '../i18n';
import { isRtcEvent, webRtcFor } from './webrtc-host';

function page(): RdGlobalConfig {
  return {
    serverKeyB64: '', wsIdUrl: '', wsRelayUrl: '', myId: 'web-7', myName: 'Test',
    signalToken: 'render-time', ticketRefresh: { url: '/webclient/ticket', csrfToken: 'csrf' },
  };
}

function share(expiresAt = 300): RdGlobalConfig {
  return {
    ...page(), ticketRefresh: undefined, myId: 'share-8',
    share: {
      token: 'link', session: 'viewer', label: 'Guest', deviceName: 'Desktop',
      expiresAt, pingSeconds: 30, pingUrl: '/s/ping', endUrl: '/s/end', csrfToken: 'csrf',
    },
  };
}

function response(token: string): Response {
  return Response.json({ signal_token: token });
}

function route(version: number): Response {
  return Response.json({
    signal_token: `ticket-${version}`, ws_relay_url: `wss://edge${version}.example.org/relay`,
    relay_server: `tcp${version}.example.org`, relay_node_uid: `node-${version}`, relay_pool_version: version,
  });
}

describe('web client admission', () => {
  const request = vi.fn<typeof fetch>();
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(0);
    vi.stubGlobal('window', new EventTarget());
    vi.stubGlobal('WebSocket', undefined);
    vi.stubGlobal('document', new EventTarget());
    vi.stubGlobal('fetch', request.mockReset());
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
  });

  it('rechecks the book and device on ticket refresh and stops on revocation', async () => {
    const cfg = page();
    cfg.ticketRefresh!.book = 'fleet';
    cfg.peerId = '123 456 789';
    const ended = vi.fn();
    const tickets = new PageTickets(cfg, ended);
    request.mockResolvedValueOnce(new Response(null, { status: 403 }));
    expect(await tickets.admit()).toBeNull();
    expect(JSON.parse(request.mock.calls[0]![1]!.body as string)).toEqual({ my_id: 'web-7', book: 'fleet', id: '123456789' });
    expect(ended).toHaveBeenCalledOnce();
    expect(await tickets.refresh()).toBeNull();
    expect(request).toHaveBeenCalledOnce();
  });

  it.each(['regular', 'guest'])('excludes failed nodes on the %s page and bounds retries independently of ping', async (kind) => {
    const cfg = kind === 'guest' ? share() : page();
    const tickets = new PageTickets(cfg, vi.fn());
    const worker = { postMessage: vi.fn() } as unknown as Worker;
    const fail = vi.fn();
    const attempt = new RelayAttempt();
    const retry = attempt.onMismatch(tickets, () => true, fail);
    const rows = [1, 2, 3].map(i => ({
      uid: 'cee7621d-a32a-48c5-9614-ca21af0679b' + i, relay_server: 'edge' + i,
      ws_url: 'wss://bridge.example/' + i,
    }));
    request.mockImplementation(async () => Response.json({
      signal_token: 'fresh', relay_candidate_version: 8, relay_candidates: rows, ws_relay_url: null,
    }));
    await retry(worker, rows[0].uid);
    await retry(worker, rows[1].uid);
    await retry(worker, rows[2].uid);
    expect(fail).toHaveBeenCalledOnce();
    expect(request).toHaveBeenCalledTimes(2);
    expect(worker.postMessage).toHaveBeenLastCalledWith(expect.objectContaining({
      ticket: expect.objectContaining({ excludedRelays: [rows[0].uid, rows[1].uid] }),
    }));
    attempt.connected();
    await retry(worker, rows[0].uid);
    expect(worker.postMessage).toHaveBeenLastCalledWith(expect.objectContaining({
      ticket: expect.objectContaining({ excludedRelays: [rows[0].uid] }),
    }));
    expect(request).toHaveBeenCalledTimes(3);
    tickets.dispose();
  });

  it('rejects mixed snapshots and probes the latest admission when a normal tab becomes visible', async () => {
    const opened: string[] = [];
    vi.stubGlobal('WebSocket', class {
      constructor(url: string) { opened.push(url); }
      close() {}
    });
    Object.defineProperty(document, 'hidden', { configurable: true, value: true });
    const tickets = new PageTickets(page(), vi.fn());
    const body = {
      signal_token: 'fresh', relay_candidate_version: 8,
      relay_candidates: [{ uid: 'cee7621d-a32a-48c5-9614-ca21af0679b1', relay_server: 'edge1', ws_url: 'wss://edge.test/one' }],
    };
    request.mockResolvedValueOnce(Response.json({ ...body, relay_pool_version: 7 }))
      .mockResolvedValueOnce(Response.json({ ...body, relay_pool_version: 8 }));
    expect(await tickets.admit()).toBe('unavailable');
    expect(await tickets.admit()).toMatchObject({ relayCandidateVersion: 8, relaySamples: [] });
    expect(opened).toEqual([]);
    Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    document.dispatchEvent(new Event('visibilitychange'));
    expect(opened).toEqual(['wss://edge.test/one']);
    expect(request).toHaveBeenCalledTimes(2);
    tickets.dispose();
  });

  it.each(['regular', 'guest'])('refreshes the %s route once per connection, even across worker replacement', async (kind) => {
    const cfg = kind === 'guest' ? share() : page();
    const tickets = new PageTickets(cfg, vi.fn());
    const attempt = new RelayAttempt();
    const config = buildSessionConfig(cfg, '123456789', 'secret');
    const connect = vi.fn();
    const fail = vi.fn();
    const worker = { postMessage: vi.fn() } as unknown as Worker;
    request.mockResolvedValueOnce(route(1)).mockResolvedValueOnce(route(2)).mockResolvedValueOnce(route(3));
    const mismatch = withTicket(tickets, config, () => true, connect, fail, attempt);
    await tickets.refresh();
    expect(connect).toHaveBeenCalledOnce();
    expect(config).toMatchObject({
      signalToken: 'ticket-1', wsRelayUrl: 'wss://edge1.example.org/relay',
      relayServer: 'tcp1.example.org', relayNodeUid: 'node-1', relayPoolVersion: 1,
    });
    await mismatch(worker);
    expect(worker.postMessage).toHaveBeenCalledWith({
      c: 'renewRelay', ticket: {
        signalToken: 'ticket-2', wsRelayUrl: 'wss://edge2.example.org/relay',
        relayServer: 'tcp2.example.org', relayNodeUid: 'node-2', relayPoolVersion: 2,
      },
    });
    // A new worker and a normal ticket refresh cannot grant another retry.
    const replacement = { postMessage: vi.fn() } as unknown as Worker;
    const mismatchAgain = withTicket(tickets, config, () => true, connect, fail, attempt);
    await tickets.refresh();
    await mismatchAgain(replacement);
    expect(fail).toHaveBeenCalledWith(tl('relay_mismatch'));
    expect(replacement.postMessage).not.toHaveBeenCalled();
    expect(request).toHaveBeenCalledTimes(3);
    // A separate, explicitly initiated connection has its own budget.
    request.mockResolvedValueOnce(route(4));
    await new RelayAttempt().onMismatch(tickets, () => true, fail)(replacement);
    expect(replacement.postMessage).toHaveBeenCalledOnce();
    tickets.dispose();
  });

  it('handles a mismatch with WebRTC off and rejects a second mismatch without another ticket request', async () => {
    const tickets = new PageTickets(page(), vi.fn());
    const fail = vi.fn();
    const worker = { postMessage: vi.fn() } as unknown as Worker;
    const retry = new RelayAttempt().onMismatch(tickets, () => true, fail);
    const rtc = webRtcFor(worker, () => void retry(worker));
    request.mockResolvedValueOnce(route(2));
    expect(isRtcEvent(rtc, { t: 'relayMismatch' })).toBe(true);
    await tickets.refresh();
    expect(isRtcEvent(rtc, { t: 'relayMismatch' })).toBe(true);
    expect(request).toHaveBeenCalledOnce();
    expect(worker.postMessage).toHaveBeenCalledOnce();
    expect(fail).toHaveBeenCalledWith(tl('relay_mismatch'));
  });

  it('never dials a stale URL when the pool is unavailable or only partially described', async () => {
    const cfg = { ...page(), wsRelayUrl: 'wss://old.example.org/relay' };
    const tickets = new PageTickets(cfg, vi.fn());
    const connect = vi.fn();
    const fail = vi.fn();
    const config = buildSessionConfig(cfg, '123456789', '');
    for (const relay_server of [null, 'tcp.example.org']) {
      request.mockResolvedValueOnce(Response.json({
        signal_token: 'new', ws_relay_url: null, relay_server, relay_node_uid: null, relay_pool_version: null,
      }));
      withTicket(tickets, config, () => true, connect, fail);
      await tickets.refresh();
    }
    expect(fail).toHaveBeenCalledTimes(2);
    expect(fail).toHaveBeenCalledWith(tl('relay_unavailable'));
    expect(connect).not.toHaveBeenCalled();
  });

  it('honors the external WS bridge when the console has no managed pool', async () => {
    const cfg = page();
    const tickets = new PageTickets(cfg, vi.fn());
    const config = buildSessionConfig(cfg, '123456789', '');
    request.mockResolvedValueOnce(Response.json({
      signal_token: '', ws_relay_url: 'ws://console.example.org:8080/ws/relay',
      relay_server: null, relay_node_uid: null, relay_pool_version: null,
    }));
    const connect = vi.fn();
    withTicket(tickets, config, () => true, connect, vi.fn());
    await tickets.refresh();
    expect(connect).toHaveBeenCalledOnce();
    expect(config).toMatchObject({ wsRelayUrl: 'ws://console.example.org:8080/ws/relay', relayServer: null });
  });

  it('ends a revoked guest on a mismatch without sending another connect command', async () => {
    const cfg = share();
    const ended = vi.fn();
    const tickets = new PageTickets(cfg, ended);
    const worker = { postMessage: vi.fn() } as unknown as Worker;
    const fail = vi.fn();
    request.mockResolvedValueOnce(route(1)).mockResolvedValueOnce(new Response(null, { status: 410 }));
    const retry = withTicket(tickets, buildSessionConfig(cfg, '123456789', ''), () => true, vi.fn(), fail);
    await tickets.refresh();
    await retry(worker);
    expect(ended).toHaveBeenCalledOnce();
    expect(fail).not.toHaveBeenCalled();
    expect(worker.postMessage).not.toHaveBeenCalled();
  });

  it('checks the original account on each new connection, even after an idle tab', async () => {
    const cfg = page();
    const tickets = new PageTickets(cfg, vi.fn());
    const config = buildSessionConfig(cfg, '123456789', '');
    const sent: (string | undefined)[] = [];
    for (const value of ['fresh', 'renewed', '']) {
      request.mockResolvedValueOnce(response(value));
      withTicket(tickets, config, () => true, () => sent.push(config.signalToken), vi.fn());
      expect(config.signalToken).toBeUndefined();
      await tickets.refresh();
      await vi.advanceTimersByTimeAsync(301_000);
    }
    expect(sent).toEqual(['fresh', 'renewed', '']);
    expect(request).toHaveBeenCalledTimes(3);
    expect(request).toHaveBeenCalledWith('/webclient/ticket', expect.objectContaining({
      method: 'POST', mode: 'same-origin', credentials: 'same-origin',
      headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'csrf' }),
      body: JSON.stringify({ my_id: 'web-7' }),
    }));
  });

  it.each([401, 403, 419])('retires an old tab after a %i and never retries with its old ticket', async (status) => {
    const cfg = page();
    const ended = vi.fn();
    const connect = vi.fn();
    const tickets = new PageTickets(cfg, ended);
    const config = { ...buildSessionConfig(cfg, '123456789', ''), signalToken: 'old' };
    request.mockResolvedValueOnce(new Response(null, { status }));
    withTicket(tickets, config, () => true, connect, vi.fn());
    await tickets.refresh();
    expect(await tickets.refresh()).toBeNull();
    expect(cfg.signalToken).toBeUndefined();
    expect(config.signalToken).toBeUndefined();
    expect(request).toHaveBeenCalledOnce();
    expect(ended).toHaveBeenCalledOnce();
    expect(connect).not.toHaveBeenCalled();
  });

  it('never connects a closed panel or falls back to a stale ticket when refresh fails', async () => {
    const cfg = page();
    const tickets = new PageTickets(cfg, vi.fn());
    const config = buildSessionConfig(cfg, '123456789', '', undefined, 'fileTransfer');
    const connect = vi.fn();
    const failed = vi.fn();
    request.mockResolvedValueOnce(response('fresh')).mockRejectedValueOnce(new Error('offline'));
    let active = true;
    withTicket(tickets, config, () => active, connect, failed);
    active = false;
    await tickets.refresh();
    withTicket(tickets, config, () => true, connect, failed);
    await tickets.refresh();
    expect(failed).toHaveBeenCalledOnce();
    expect(connect).not.toHaveBeenCalled();
    expect(tickets.ended).toBe(false);
  });

  it('keeps the viewer slot live and ends on revocation, with no further pings', async () => {
    const ended = vi.fn();
    const tickets = new PageTickets(share(), ended);
    request.mockResolvedValueOnce(response('first'))
      .mockResolvedValueOnce(response('second'))
      .mockResolvedValueOnce(new Response(null, { status: 410 }));
    expect(await tickets.refresh()).toBe('first');
    expect(request).toHaveBeenCalledWith('/s/ping', expect.objectContaining({
      body: JSON.stringify({ token: 'link', session: 'viewer' }),
    }));
    await vi.advanceTimersByTimeAsync(20_000);
    expect(ended).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(20_000);
    expect(ended).toHaveBeenCalledOnce();
    await vi.advanceTimersByTimeAsync(90_000);
    expect(request).toHaveBeenCalledTimes(3);
  });

  it('enforces actual share expiry even between pings', async () => {
    const ended = vi.fn();
    const tickets = new PageTickets(share(7), ended);
    request.mockResolvedValueOnce(response('initial'));
    await tickets.refresh();
    await vi.advanceTimersByTimeAsync(7000);
    expect(ended).toHaveBeenCalledOnce();
    expect(await tickets.refresh()).toBeNull();
  });

  it('allows a missed ping but ends the share if checks stay unavailable', async () => {
    const ended = vi.fn();
    const tickets = new PageTickets(share(), ended);
    request.mockRejectedValue(new Error('offline'));
    await vi.advanceTimersByTimeAsync(40_000);
    expect(tickets.ended).toBe(false);
    await vi.advanceTimersByTimeAsync(20_000);
    expect(ended).toHaveBeenCalledOnce();
  });
});
