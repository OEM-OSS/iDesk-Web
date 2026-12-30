import { afterEach, expect, it, vi } from 'vitest';
import type { SessionConfig } from '../core/contracts';
import { buildCameraConfig, CameraPanel } from './camera-panel';

afterEach(() => vi.useRealTimers());

it('creates an isolated view-camera session without changing the source config', () => {
  const source: SessionConfig = {
    peerId: '123', serverKeyB64: 'key', wsIdUrl: 'wss://id', wsRelayUrl: 'wss://relay',
    password: '', savedHashHex: 'hash', myId: 'browser', myName: 'Browser', connType: 'default',
  };
  const camera = buildCameraConfig(source);
  expect(camera.connType).toBe('viewCamera');
  expect(camera.savedHashHex).toBe('hash');
  expect(source.connType).toBe('default');
});

it('retires the previous camera muxer on switch and resets the fallback surface', () => {
  const panel = new CameraPanel({
    root: {} as HTMLElement, workerUrl: 'worker.js', getConfig: () => null, toast: vi.fn(),
  }) as any;
  const close = vi.fn();
  panel.mse = { close };
  panel.video = { hidden: false, removeAttribute: vi.fn() };
  panel.canvas = { hidden: true };
  panel.onEvent({ t: 'switchDisplay', index: 1 });
  expect(panel.currentSource).toBe(1);
  expect(panel.mse).toBeUndefined();
  expect(close).toHaveBeenCalledOnce();
  expect(panel.video.hidden).toBe(true);
  expect(panel.video.removeAttribute).toHaveBeenCalledWith('src');
  expect(panel.canvas.hidden).toBe(false);
  panel.mse = { close };
  panel.onEvent({ t: 'peerInfo', current: 1, displays: [] });
  expect(close).toHaveBeenCalledOnce();
  panel.onEvent({ t: 'peerInfo', current: 2, displays: [] });
  expect(close).toHaveBeenCalledTimes(2);
  expect(panel.currentSource).toBe(2);
  panel.destroy();
  expect(panel.currentSource).toBe(0);
});

it('disconnects and terminates its independent worker after a camera session error', () => {
  vi.useFakeTimers();
  const panel = new CameraPanel({
    root: {} as HTMLElement,
    workerUrl: 'worker.js',
    getConfig: () => null,
    toast: () => {},
  }) as any;
  const worker = { postMessage: vi.fn(), terminate: vi.fn() };
  panel.worker = worker;
  panel.status = { textContent: '' };

  panel.onEvent({ t: 'state', state: 'error', detail: 'Camera failed' });

  expect(worker.postMessage).toHaveBeenCalledWith({ c: 'disconnect' });
  expect(panel.worker).toBeUndefined();
  vi.advanceTimersByTime(249);
  expect(worker.terminate).not.toHaveBeenCalled();
  vi.advanceTimersByTime(1);
  expect(worker.terminate).toHaveBeenCalledOnce();
});
