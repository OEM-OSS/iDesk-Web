import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { buildSessionConfig, type RdGlobalConfig } from './common';
import { PageTickets, withTicket } from './page-tickets';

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

describe('web client admission', () => {
  const request = vi.fn<typeof fetch>();
  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(0);
    vi.stubGlobal('window', new EventTarget());
    vi.stubGlobal('document', new EventTarget());
    vi.stubGlobal('fetch', request.mockReset());
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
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
