import { beforeEach, expect, it, vi } from 'vitest';
import { MseVideoPlayer } from './mse-video';

const mock = vi.hoisted(() => ({ create: vi.fn(), feed: vi.fn(), destroy: vi.fn() }));
vi.mock('jmuxer', () => ({
  default: class {
    constructor() { mock.create(); }
    feed = mock.feed;
    destroy = mock.destroy;
  },
}));

beforeEach(() => { vi.resetAllMocks(); });

it('does not construct or feed a muxer after close during lazy loading', async () => {
  const error = vi.fn();
  const player = new MseVideoPlayer({} as HTMLVideoElement, error);
  player.push(new Uint8Array([1]), true);
  player.close();
  await vi.dynamicImportSettled();
  player.push(new Uint8Array([2]), true);
  expect(mock.create).not.toHaveBeenCalled();
  expect(error).not.toHaveBeenCalled();
});

it('recovers after a failed start and reports asynchronous feed errors', async () => {
  mock.create.mockImplementationOnce(() => { throw new Error('start failed'); });
  const error = vi.fn();
  const player = new MseVideoPlayer({} as HTMLVideoElement, error);
  player.push(new Uint8Array([1]), true);
  await vi.waitFor(() => expect(error).toHaveBeenCalledWith(expect.stringContaining('start failed')));
  mock.feed.mockImplementationOnce(() => { throw new Error('feed failed'); });
  player.push(new Uint8Array([2]), true);
  await vi.waitFor(() => expect(error).toHaveBeenCalledWith(expect.stringContaining('feed failed')));
  expect(mock.create).toHaveBeenCalledTimes(2);
  player.close();
  expect(mock.destroy).toHaveBeenCalledOnce();
});
