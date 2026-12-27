import { afterEach, expect, it, vi } from 'vitest';
import { RelayProbes } from './relay-probes';

afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

it('opens at most four sockets, sends nothing, closes and cancels the old generation', async () => {
  vi.useFakeTimers();
  vi.stubGlobal('document', { hidden: false });
  const sockets: ProbeSocket[] = [];
  class ProbeSocket {
    onopen?: () => void;
    send = vi.fn();
    close = vi.fn();
    constructor() { sockets.push(this); }
  }
  vi.stubGlobal('WebSocket', ProbeSocket);
  const rows = Array.from({ length: 16 }, (_, n) => ({
    uid: String(n), relay_server: 'relay' + n, ws_url: 'wss://edge' + n + '.test',
  }));
  const probes = new RelayProbes();
  expect(probes.update(rows, 1)).toEqual([]);
  expect(sockets).toHaveLength(4);
  sockets[0].onopen?.();
  await Promise.resolve();
  expect(sockets).toHaveLength(5);
  expect(sockets[0].close).toHaveBeenCalledOnce();
  expect(probes.update(rows, 1)[0][2]).toBe(true);
  await vi.advanceTimersByTimeAsync(1500);
  expect(probes.update(rows, 1).filter(s => !s[2])).toHaveLength(4);
  expect(probes.update([], 2)).toEqual([]);
  await vi.advanceTimersByTimeAsync(5000);
  expect(sockets.every(s => !s.send.mock.calls.length && s.close.mock.calls.length === 1)).toBe(true);
  expect(probes.update([], 2)).toEqual([]);
});
