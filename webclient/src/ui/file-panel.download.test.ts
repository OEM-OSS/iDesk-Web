import { expect, it, vi } from 'vitest';
import { FilePanel } from './file-panel';

function setup(label = 'one.txt', directory = false) {
  const job = {
    id: 1, kind: 'download', label, directory, status: 'starting', doneBytes: 0,
    nextFile: 0, curFileNum: -1, destDir: {}, writeChain: Promise.resolve(),
  } as any;
  const stream = { write: vi.fn(), close: vi.fn(), abort: vi.fn() };
  const panel = Object.assign(Object.create(FilePanel.prototype), {
    jobs: [job], opts: { toast: vi.fn() }, ops: new Map(), conflicts: [], state: 'streaming',
    sep: '\\', log: vi.fn(), post: vi.fn(), renderJobs: vi.fn(), saveBlobToDownloads: vi.fn(),
    createLocalWritable: vi.fn().mockResolvedValue(stream),
  });
  const list = (name = '', size = 1) => panel.onFtDir({ id: 1, entries: [{ name, size }] });
  const block = (length: number, fileNum = 0) => panel.onFtBlock({ id: 1, fileNum, data: new Uint8Array(length) });
  const finish = async () => {
    panel.onFtDone(1, 0);
    await job.writeChain;
    await job.writeChain; // abort may have been queued by a failed operation
  };
  return { job, stream, panel, list, block, finish };
}

it.each(['one.txt', 'two.txt'])('saves the native empty-name entry as %s including zero bytes', async (label) => {
  const { panel, list, job, block, finish } = setup(label);
  job.destDir = null;
  list('', 0);
  block(0);
  await finish();
  expect(panel.saveBlobToDownloads).toHaveBeenCalledWith(label, []);
  expect(job.status).toBe('done');
});

it('accepts a log growing across multiple blocks until native EOF', async () => {
  const { job, list, block, stream, finish } = setup('active.log');
  list('', 1);
  block(1);
  block(2);
  block(1);
  block(0);
  await finish();
  expect(job).toMatchObject({ status: 'done', doneBytes: 4, totalSize: 4 });
  expect(stream.write).toHaveBeenCalledTimes(3);
  expect(stream.close).toHaveBeenCalledOnce();
  expect(stream.abort).not.toHaveBeenCalled();
});

it.each(['close', 'short', 'missing EOF'])('never reports success on %s failure', async (fault) => {
  const { panel, job, list, block, stream, finish } = setup();
  list();
  if (fault === 'close') stream.close.mockRejectedValue(new Error('disk full'));
  if (fault !== 'short') block(1);
  if (fault !== 'missing EOF') block(0);
  await finish();
  expect(job.status).toBe('error');
  expect(panel.opts.toast).not.toHaveBeenCalled();
  expect(stream.abort).toHaveBeenCalledOnce();
});

it('cancels a pending open and ignores queued blocks, a late manifest and completion', async () => {
  const { panel, job, list, block, stream, finish } = setup();
  let opened!: () => void;
  panel.createLocalWritable.mockImplementation(() => new Promise((resolve) => { opened = () => resolve(stream); }));
  list();
  block(1);
  block(0);
  await Promise.resolve();
  panel.cancelJob(job);
  opened();
  list();
  await finish();
  expect(stream.write).not.toHaveBeenCalled();
  expect(stream.close).not.toHaveBeenCalled();
  expect(stream.abort).toHaveBeenCalledOnce();
  expect(job.status).toBe('cancelled');
});

it('counts a skipped file separately from committed data', async () => {
  const { panel, job, block, finish } = setup('dir', true);
  panel.onFtDir({ id: 1, entries: [{ name: 'skip', size: 4 }, { name: 'save', size: 2 }] });
  panel.localTargetExists = vi.fn().mockResolvedValue(true);
  panel.resolveConflict = vi.fn().mockResolvedValue('skip');
  await panel.onFtDigest({ id: 1, fileNum: 0 });
  block(2, 1);
  block(0, 1);
  await finish();
  expect(job).toMatchObject({ status: 'done', doneBytes: 2, skippedCount: 1, skippedBytes: 4 });
});

it('ignores a late conflict decision after cancellation', async () => {
  const { panel, job, list, finish } = setup();
  list();
  panel.localTargetExists = vi.fn().mockResolvedValue(true);
  panel.resolveConflict = vi.fn(async () => {
    panel.cancelJob(job);
    return 'overwrite';
  });
  await panel.onFtDigest({ id: 1, fileNum: 0 });
  await finish();
  expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftConfirm' }));
  expect(job.status).toBe('cancelled');
});
