import { expect, it, vi } from 'vitest';
import { FT_BLOCK_SIZE } from '../core/file-transfer';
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

function browsing() {
  const { panel } = setup();
  const entry = { name: 'same.txt', kind: 'file', size: 1 };
  Object.assign(panel, {
    worker: {}, remotePathValue: '/first', sep: '/', remoteGeneration: 1, remoteLoading: false,
    remoteEntries: [entry], remoteSel: new Set([0]), localSel: new Set([0]), nextId: 8,
    promptDialog: vi.fn(), confirmDialog: vi.fn(), renderRemote: vi.fn(),
    el: { remotePath: {}, btnSend: {}, btnRecv: {}, btnNew: {}, btnRename: {}, btnDelete: {}, btnPickSend: {} },
  });
  const listed = (path: string) => panel.onFtDir({ id: 0, path, entries: [entry] });
  return { panel, listed };
}

it('navigates Windows drive rows as absolute roots and disables writes on the drive list', () => {
  const { panel, listed } = browsing();
  panel.el.remoteSub = {};
  panel.onEvent({ t: 'peerInfo', platform: 'Windows', hostname: 'host' });
  expect(panel.sep).toBe('\\');
  const addEventListener = vi.fn<(name: string, callback: (event: unknown) => void) => void>();
  panel.wireList({ addEventListener }, 'remote');
  const open = addEventListener.mock.calls.find(([name]) => name === 'dblclick')![1];
  const row = { target: { closest: () => ({ getAttribute: () => '0' }) } };
  for (const drive of ['D:', 'D:\\']) {
    panel.onFtDir({ id: 0, path: '/', entries: [{ kind: 'drive', name: drive }] });
    expect(panel.remoteContext()).toBeUndefined();
    expect(panel.el.btnSend.disabled).toBe(true);
    expect(panel.el.btnPickSend.disabled).toBe(true);
    expect(panel.el.btnNew.disabled).toBe(true);
    panel.newRemoteFolder();
    expect(panel.promptDialog).not.toHaveBeenCalled();
    open(row);
    expect(panel.post).toHaveBeenLastCalledWith(expect.objectContaining({ c: 'ftReadDir', path: 'D:\\' }));
    listed('D:\\');
    expect(panel.remoteContext()).toMatchObject({ path: 'D:\\', sep: '\\' });
    panel.remoteUp();
    expect(panel.post).toHaveBeenLastCalledWith(expect.objectContaining({ c: 'ftReadDir', path: '/' }));
  }
  panel.onFtDir({ id: 0, path: '/', entries: [] });
  expect(panel.remoteContext()).toBeUndefined();
  panel.onEvent({ t: 'peerInfo', platform: 'Linux', hostname: 'host' });
  listed('/');
  expect(panel.remoteContext()).toMatchObject({ path: '/', sep: '/' });
});

it('uses a delayed home request only when no login listing or navigation arrives', () => {
  vi.useFakeTimers();
  try {
    for (const mode of ['listing', 'fallback', 'navigation', 'closed']) {
      const { panel, listed } = browsing();
      panel.remotePathValue = '';
      panel.setStatus = vi.fn();
      panel.onEvent({ t: 'state', state: 'streaming' });
      panel.onEvent({ t: 'state', state: 'streaming' });
      expect(panel.post).not.toHaveBeenCalled();
      if (mode === 'listing') listed('/home');
      if (mode === 'navigation') panel.readRemote('/chosen');
      if (mode === 'closed') {
        panel.worker.terminate = vi.fn();
        panel.jobs = [];
        panel.onEvent({ t: 'state', state: 'closed' });
      }
      vi.advanceTimersByTime(1000);
      if (mode === 'listing' || mode === 'closed') {
        expect(panel.post).not.toHaveBeenCalled();
      } else {
        expect(panel.post).toHaveBeenCalledOnce();
        expect(panel.post).toHaveBeenCalledWith(expect.objectContaining({
          c: 'ftReadDir', path: mode === 'navigation' ? '/chosen' : '',
        }));
      }
    }
  } finally {
    vi.useRealTimers();
  }
});

it('pins the full delete path and rejects confirmation during a delayed same-name navigation', () => {
  const { panel, listed } = browsing();
  panel.deleteRemote();
  const [text, confirm] = panel.confirmDialog.mock.calls[0];
  expect(text).toContain('/first/same.txt');
  panel.readRemote('/second');
  for (const control of ['btnNew', 'btnRename', 'btnDelete', 'btnSend', 'btnRecv']) {
    expect(panel.el[control].disabled).toBe(true);
  }
  confirm();
  listed('/second');
  confirm();
  expect(panel.post).toHaveBeenCalledTimes(1);
  expect(panel.post).toHaveBeenCalledWith(expect.objectContaining({ c: 'ftReadDir', path: '/second' }));
  panel.remoteSel.add(0);
  panel.deleteRemote();
  panel.confirmDialog.mock.calls[1][1]();
  expect(panel.post).toHaveBeenLastCalledWith(expect.objectContaining({ c: 'ftRemoveFile', path: '/second/same.txt' }));
});

it('invalidates an edit after leaving and returning to the same folder or replacing the worker', () => {
  const { panel, listed } = browsing();
  panel.renameRemote();
  panel.readRemote('/second');
  panel.readRemote('/first');
  listed('/second');
  expect(panel.el.btnRename.disabled).toBe(true);
  listed('/first');
  panel.promptDialog.mock.calls[0][3]('renamed.txt');
  panel.newRemoteFolder();
  panel.worker = {};
  panel.promptDialog.mock.calls[1][3]('subdir');
  expect(panel.post).toHaveBeenCalledTimes(2);
  expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftRename' }));
  expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftCreateDir' }));
});

it('never starts an upload in a folder entered while scanning the local selection', async () => {
  const { panel, listed } = browsing();
  let finish!: (file: object) => void;
  panel.localEntries = [{ kind: 'file', name: 'same.txt', handle: {
    getFile: () => new Promise((resolve) => { finish = resolve; }),
  } }];
  const transfer = panel.startUpload();
  listed('/second');
  finish({ size: 4 });
  await transfer;
  expect(panel.post).not.toHaveBeenCalled();
});

it('preserves both selected roots and reserves equivalent local paths until writes have stopped', async () => {
  const { panel, job, list } = setup('First', true);
  const next = (id: number, label: string) => {
    const other = { ...job, id, label, remoteFiles: undefined, targets: undefined, status: 'starting' };
    panel.jobs.unshift(other);
    panel.onFtDir({ id, entries: [{ name: 'sub\\same.txt', size: 4 }] });
    return other;
  };
  list('sub\\same.txt', 4);
  const second = next(2, 'Second');
  expect(job.remoteFiles[0].name).toBe('First/sub/same.txt');
  expect(second.remoteFiles[0].name).toBe('Second/sub/same.txt');
  expect(next(3, 'FIRST').status).toBe('error');
  expect(panel.post).toHaveBeenCalledWith({ c: 'ftCancel', id: 3 });
  panel.cancelJob(job);
  await job.writeChain;
  expect(next(4, 'First').status).toBe('running');
});

it('detects overlapping destinations when the user opens a child directory as a separate handle', async () => {
  const { panel, job, list } = setup('Parent', true);
  job.destDir.resolve = vi.fn().mockResolvedValue(['Parent']);
  list('nested/same.txt');
  const child = { ...job, id: 2, destDir: {}, label: 'nested', remoteFiles: undefined, targets: undefined };
  panel.jobs.push(child);
  panel.onFtDir({ id: 2, entries: [{ name: 'same.txt', size: 1 }] });
  panel.onFtBlock({ id: 2, fileNum: 0, data: new Uint8Array(1) });
  await child.writeChain;
  expect(child.status).toBe('error');
  expect(panel.createLocalWritable).not.toHaveBeenCalled();
});

it('preserves the current overwrite question while other actions request a dialog', () => {
  const { panel } = setup();
  panel.conflictOpen = true;
  panel.el = { dialog: { innerHTML: 'conflict' } };
  const answer = vi.fn();
  panel.promptDialog('new', '', '', answer);
  panel.confirmDialog('delete', answer);
  expect(panel.el.dialog.innerHTML).toBe('conflict');
  expect(answer).not.toHaveBeenCalled();
});

it.each(['prompt', 'confirm'])('queues a transfer conflict while the %s owns the shared dialog', (kind) => {
  const { panel } = setup();
  const input = { focus: vi.fn(), select: vi.fn(), value: ' folder ', addEventListener: vi.fn() };
  const dialog = {
    hidden: true, innerHTML: '',
    querySelector: () => input,
    querySelectorAll: () => [],
  };
  panel.el = { dialog };
  const done = vi.fn();
  if (kind === 'prompt') panel.promptDialog('new', '', '', done);
  else panel.confirmDialog('remove', done);
  const first = dialog.innerHTML;
  const finish = panel.finishDialog;
  const resolve = vi.fn();
  panel.conflicts.push({ jobId: 2, name: 'conflicting.txt', detail: 'exists', resolve });
  panel.pumpConflicts();
  panel.confirmDialog('extra', vi.fn());
  expect(dialog.innerHTML).toBe(first);
  expect(panel.conflicts).toHaveLength(1);
  finish(true);
  expect(done).toHaveBeenCalledOnce();
  if (kind === 'prompt') expect(done).toHaveBeenCalledWith('folder');
  expect(dialog.innerHTML).toContain('conflicting.txt');
  finish(true);
  expect(done).toHaveBeenCalledOnce();
  expect(dialog.hidden).toBe(false);
  panel.openConflict.cancel();
  expect(resolve).toHaveBeenCalledWith({ action: 'cancel', applyAll: false });
  expect(dialog.hidden).toBe(true);
});

it('preserves the last known path separator when a display-only update omits the platform', () => {
  const { panel } = browsing();
  panel.el.remoteSub = {};
  panel.onEvent({ t: 'peerInfo', platform: 'Windows', hostname: 'pc' });
  panel.onEvent({ t: 'peerInfo', platform: '', hostname: '' });
  expect(panel.peerPlatform).toBe('Windows');
  expect(panel.sep).toBe('\\');
});

it.each(['conflict', 'confirm'])('teardown resolves the open %s and all orphaned conflicts', kind => {
  const { panel } = browsing();
  panel.worker = undefined;
  panel.jobs = [];
  panel.el.dialog = {
    hidden: true, innerHTML: '', querySelector: () => ({ addEventListener: vi.fn() }), querySelectorAll: () => [],
  };
  const active = vi.fn();
  const queued = vi.fn();
  if (kind === 'confirm') panel.confirmDialog('delete', active);
  else {
    panel.conflicts.push({ jobId: 100, name: 'first', detail: '', resolve: active });
    panel.pumpConflicts();
  }
  panel.conflicts.push({ jobId: 101, name: 'next', detail: '', resolve: queued });
  panel.teardown();
  panel.teardown();
  if (kind === 'confirm') expect(active).not.toHaveBeenCalled();
  else expect(active).toHaveBeenCalledWith({ action: 'cancel', applyAll: false });
  expect(queued).toHaveBeenCalledOnce();
  expect(queued).toHaveBeenCalledWith({ action: 'cancel', applyAll: false });
  expect(panel.conflicts).toHaveLength(0);
  expect(panel.openConflict).toBeUndefined();
  expect(panel.finishDialog).toBeUndefined();
  expect(panel.conflictOpen).toBe(false);
  expect(panel.el.dialog.hidden).toBe(true);
});

it.each([0, 1, 3])('fails an upload when a two-byte slice returns %i bytes without sending an EOF', async length => {
  const { panel } = browsing();
  const file = { size: 2, lastModified: 1000, slice: () => ({ arrayBuffer: async () => new ArrayBuffer(length) }) };
  const upload = panel.uploadFiles([{ rel: 'changed', file }]);
  const job = panel.jobs[0];
  job.confirmWaiter({ skip: false, offsetBytes: 0 });
  await upload;
  expect(job).toMatchObject({ status: 'error', doneBytes: 0, uploadDoneSent: false });
  expect(job.activeFileNum).toBeUndefined();
  expect(panel.post.mock.calls.map(([cmd]: [{ c: string }]) => cmd.c)).toEqual(['ftReceive', 'ftDigest', 'ftError']);
});

it.each(['confirm', 'block', 'no active file', 'active after done'])('rejects a premature upload completion during %s', async phase => {
  const { panel } = browsing();
  const file = { size: 2, lastModified: 1000, slice: () => ({ arrayBuffer: async () => new ArrayBuffer(2) }) };
  const upload = panel.uploadFiles([{ rel: 'one', file }]);
  const job = panel.jobs[0];
  if (phase === 'block') {
    job.confirmWaiter({ skip: false, offsetBytes: 0 });
    await Promise.resolve();
    await Promise.resolve();
    expect(job.sentWaiter).toBeTypeOf('function');
  } else if (phase === 'no active file') job.activeFileNum = undefined;
  else if (phase === 'active after done') job.uploadDoneSent = true;
  panel.onEvent({ t: 'ftDone', id: job.id, fileNum: 1 });
  await upload;
  panel.onFtDone(job.id, 1);
  expect(job.status).toBe('error');
  expect(job.activeFileNum).toBeUndefined();
  expect(job.confirmWaiter).toBeUndefined();
  expect(job.sentWaiter).toBeUndefined();
  expect(panel.opts.toast).not.toHaveBeenCalled();
  expect(panel.post).toHaveBeenLastCalledWith({ c: 'ftCancel', id: job.id });
});

it('does not feed a previous file confirmation, digest or block acknowledgement to the next upload', async () => {
  const { panel } = browsing();
  const one = { size: 1, lastModified: 1000, slice: () => ({ arrayBuffer: async () => new ArrayBuffer(1) }) };
  panel.resolveConflict = vi.fn();
  const upload = panel.uploadFiles([
    { rel: 'empty', file: { size: 0, lastModified: 1000 } },
    { rel: 'one', file: one },
  ]);
  const job = panel.jobs[0];
  const confirm = { t: 'ftSendConfirm', id: job.id, fileNum: 0, skip: false, offsetBytes: 0 };
  panel.onEvent(confirm);
  await Promise.resolve();
  expect(job.activeFileNum).toBe(1);
  job.confirmWaiter = vi.fn(job.confirmWaiter);
  panel.onEvent(confirm);
  panel.onEvent({ t: 'ftDigest', id: job.id, fileNum: 0 });
  expect(panel.resolveConflict).not.toHaveBeenCalled();
  expect(job.confirmWaiter).not.toHaveBeenCalled();
  panel.onEvent({ ...confirm, fileNum: 1 });
  await Promise.resolve();
  await Promise.resolve();
  expect(job.sentWaiter).toBeTypeOf('function');
  job.sentWaiter = vi.fn(job.sentWaiter);
  panel.onEvent({ t: 'ftSent', id: job.id, fileNum: 0, buffered: 0 });
  expect(job.sentWaiter).not.toHaveBeenCalled();
  panel.onEvent({ t: 'ftSent', id: job.id, fileNum: 1, buffered: 0 });
  await upload;
  expect(panel.post).toHaveBeenLastCalledWith({ c: 'ftDone', id: job.id, fileNum: 2 });
  expect(job.doneBytes).toBe(1);
  expect(job.uploadDoneSent).toBe(true);
  panel.readRemote = vi.fn();
  panel.onFtDone(job.id, 2);
  expect(job.status).toBe('done');
});

it('resolves the current overwrite prompt exactly once even if an extra confirmation arrives', async () => {
  const { panel } = browsing();
  let answer!: (decision: string) => void;
  panel.resolveConflict = vi.fn(() => new Promise<string>((resolve) => { answer = resolve; }));
  const upload = panel.uploadFiles([{ rel: 'empty', file: { size: 0, lastModified: 1000 } }]);
  const { id } = panel.jobs[0];
  panel.onEvent({ t: 'ftDigest', id, fileNum: 0 });
  panel.onEvent({ t: 'ftDigest', id, fileNum: 0 });
  panel.onEvent({ t: 'ftSendConfirm', id, fileNum: 0, skip: false, offsetBytes: 0 });
  await Promise.resolve();
  expect(panel.resolveConflict).toHaveBeenCalledOnce();
  expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftBlock' }));
  answer('overwrite');
  await upload;
  expect(panel.post).toHaveBeenCalledWith({ c: 'ftConfirm', id, fileNum: 0, skip: false, offsetBlk: 0 });
  expect(panel.post).toHaveBeenLastCalledWith({ c: 'ftDone', id, fileNum: 1 });
});

it.each([1, 2])('unblocks a skipped upload but only completes single-file jobs (count %i)', async (count) => {
  const { panel } = browsing();
  const upload = panel.uploadFiles(Array.from({ length: count }, (_, i) => ({
    rel: String(i), file: { size: 0, lastModified: 1000 },
  })));
  const job = panel.jobs[0];
  expect(job.confirmWaiter).toBeTypeOf('function');
  panel.onFtError(job.id, 0, 'skipped');
  await upload;
  expect(job.status).toBe(count === 1 ? 'done' : 'error');
  expect(job.confirmWaiter).toBeUndefined();
  expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftDone' }));
});

function singleUpload(size = 4) {
  const { panel } = browsing();
  const file = {
    size, lastModified: 1000,
    slice: (start: number, end: number) => ({ arrayBuffer: async () => new ArrayBuffer(end - start) }),
  };
  const upload = panel.uploadFiles([{ rel: 'one.txt', file }]);
  const job = panel.jobs[0];
  const target = { id: job.id, fileNum: 0 };
  const skipped = { ...target, t: 'ftError', error: 'skipped' };
  return { panel, job, upload, target, skipped };
}

it.each(['direct error', 'peer skip', 'user skip', 'user skip after Done'])(
  'accepts a single-file skip acknowledgement exactly once for %s', async phase => {
    const { panel, job, upload, target, skipped } = singleUpload();
    if (phase === 'peer skip') {
      panel.onEvent({ ...target, t: 'ftSendConfirm', skip: true, offsetBytes: 0 });
    } else if (phase.startsWith('user')) {
      panel.resolveConflict = async () => 'skip';
      panel.onEvent({ ...target, t: 'ftDigest' });
      await Promise.resolve();
      expect(panel.post).toHaveBeenCalledWith({ ...target, c: 'ftConfirm', skip: true, offsetBlk: 0 });
      if (phase === 'user skip after Done') await upload;
    }
    panel.onEvent(skipped);
    await upload;
    panel.onEvent(skipped);
    panel.onEvent({ ...target, t: 'ftDone', fileNum: 1 });
    expect(job).toMatchObject({ status: 'done', doneBytes: 0, skippedCount: 1, skippedBytes: 4 });
    expect(job.confirmWaiter).toBeUndefined();
    expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftBlock' }));
    expect(panel.opts.toast).toHaveBeenCalledOnce();
    expect(panel.opts.toast).toHaveBeenCalledWith('Skipped 1 file (4 B)');
  },
);

it.each(['open conflict', 'peer confirmation', 'overwrite confirmation', 'first block', 'resumed block', 'second block'])(
  'treats a skipped error as failure during %s', async phase => {
    const { panel, job, upload, target, skipped } = singleUpload(FT_BLOCK_SIZE + 4);
    if (phase === 'open conflict') {
      panel.el.dialog = { hidden: true, querySelector: () => null, querySelectorAll: () => [] };
      panel.onEvent({ ...target, t: 'ftDigest' });
      expect(panel.el.dialog.hidden).toBe(false);
      expect(job.resolvingConflict).toBe(true);
    } else if (phase === 'overwrite confirmation') {
      panel.resolveConflict = async () => 'overwrite';
      panel.onEvent({ ...target, t: 'ftDigest' });
      await Promise.resolve();
      expect(panel.post).toHaveBeenCalledWith({ ...target, c: 'ftConfirm', skip: false, offsetBlk: 0 });
    } else {
      const offsetBytes = phase === 'resumed block' ? 1 : 0;
      panel.onEvent({ ...target, t: 'ftSendConfirm', skip: false, offsetBytes });
      if (phase !== 'peer confirmation') {
        await Promise.resolve();
        await Promise.resolve();
        expect(job.sentWaiter).toBeTypeOf('function');
        if (offsetBytes) expect(job.resumedBytes).toBe(1);
        if (phase === 'second block') {
          panel.onEvent({ ...target, t: 'ftSent', buffered: 0 });
          await Promise.resolve();
          await Promise.resolve();
          expect(job.doneBytes).toBe(FT_BLOCK_SIZE);
          expect(job.sentWaiter).toBeTypeOf('function');
        }
      }
    }
    // For either confirmation the upload continuation has not run yet.
    panel.onEvent(skipped);
    await upload;
    panel.onEvent({ ...target, t: 'ftDone', fileNum: 1 });
    expect(job).toMatchObject({ status: 'error', error: 'skipped', skippedCount: 0, skippedBytes: 0 });
    expect(job.confirmWaiter).toBeUndefined();
    expect(job.sentWaiter).toBeUndefined();
    expect(job.activeFileNum).toBeUndefined();
    if (phase === 'open conflict') expect(panel.el.dialog.hidden).toBe(true);
    expect(panel.opts.toast).not.toHaveBeenCalled();
    expect(panel.post).not.toHaveBeenCalledWith(expect.objectContaining({ c: 'ftDone' }));
  },
);

it.each(['doneBytes', 'resumedBytes'])('rejects a skipped error if a stale waiter survives nonzero %s', async field => {
  const { panel, job, upload, skipped } = singleUpload();
  expect(job.confirmWaiter).toBeTypeOf('function');
  job[field] = 1;
  panel.onEvent(skipped);
  await upload;
  expect(job).toMatchObject({ status: 'error', error: 'skipped', skippedCount: 0, skippedBytes: 0 });
  expect(panel.opts.toast).not.toHaveBeenCalled();
});

function directoryUpload(readable: boolean) {
  const { panel } = browsing();
  const denied = { kind: 'file', name: '<private>.txt', getFile: vi.fn().mockRejectedValue(new Error('denied')) };
  const nested = { kind: 'directory', name: 'sub', values: async function* () { yield denied; } };
  const handle = {
    kind: 'directory',
    async *values() {
      yield nested;
      yield { ...denied, name: '.hidden' };
      if (readable) {
        yield { kind: 'file', name: 'ok.txt', getFile: async () => ({ size: 0, lastModified: 1000 }) };
      } else {
        throw new Error('lost access');
      }
    },
  };
  panel.localEntries = [{ name: 'docs', kind: 'dir', handle }];
  panel.jobs = [];
  panel.readRemote = vi.fn();
  panel.el.jobsWrap = { innerHTML: '', querySelectorAll: () => [] };
  delete panel.renderJobs;
  panel.post.mockImplementation(({ c }: { c: string }) => {
    if (c === 'ftDigest') queueMicrotask(() => panel.jobs[0].confirmWaiter({ skip: false, offsetBytes: 0 }));
  });
  return panel;
}

it('fails a wholly unreadable directory without sending a manifest and lists escaped paths', async () => {
  const panel = directoryUpload(false);
  await panel.startUpload();
  expect(panel.jobs[0]).toMatchObject({ status: 'error', unreadable: ['docs/sub/<private>.txt', 'docs/'] });
  expect(panel.post).not.toHaveBeenCalled();
  expect(panel.opts.toast).toHaveBeenCalledWith(expect.stringContaining('No readable files · 2 skipped'));
  expect(panel.el.jobsWrap.innerHTML).toContain('docs/sub/&lt;private&gt;.txt');
  expect(panel.el.jobsWrap.innerHTML).not.toContain('<private>');
});

it('only reports partial completion after remote acknowledgement and retains unreadable paths', async () => {
  const panel = directoryUpload(true);
  await panel.startUpload();
  const job = panel.jobs[0];
  expect(job).toMatchObject({ status: 'running', unreadable: ['docs/sub/<private>.txt'] });
  expect(panel.post).toHaveBeenCalledWith(expect.objectContaining({
    c: 'ftReceive', files: [{ name: 'docs/ok.txt', size: 0, modifiedSec: 1 }],
  }));
  expect(panel.post).toHaveBeenLastCalledWith({ c: 'ftDone', id: job.id, fileNum: 1 });
  expect(panel.opts.toast).not.toHaveBeenCalled();
  panel.onFtDone(job.id, 1);
  panel.onFtDone(job.id, 1);
  expect(job.status).toBe('partial');
  expect(panel.opts.toast).toHaveBeenCalledOnce();
  expect(panel.opts.toast).toHaveBeenCalledWith('Partially completed · 1 skipped');
  expect(panel.el.jobsWrap.innerHTML).toContain('Partially completed · 1 skipped');
  expect(panel.el.jobsWrap.innerHTML).toContain('docs/sub/&lt;private&gt;.txt');
  expect(panel.el.jobsWrap.innerHTML).not.toContain('.hidden');
});

it.each([
  { scenario: 'all sent', skippedCount: 0, skippedBytes: 0, doneBytes: 6, unreadable: false, resumed: 0,
    status: 'done', summary: 'Completed · 6 B' },
  { scenario: 'one skipped', skippedCount: 1, skippedBytes: 4, doneBytes: 2, unreadable: false, resumed: 0,
    status: 'partial', summary: 'Sent 2 B · skipped 1 (4 B)' },
  { scenario: 'all skipped', skippedCount: 2, skippedBytes: 6, doneBytes: 0, unreadable: false, resumed: 0,
    status: 'done', summary: 'Skipped all 2 files (6 B)' },
  { scenario: 'skipped and unreadable', skippedCount: 1, skippedBytes: 4, doneBytes: 2, unreadable: true, resumed: 0,
    status: 'partial', summary: 'Sent 2 B · skipped 1 (4 B) · unreadable 1' },
  { scenario: 'first resumed, second skipped', skippedCount: 1, skippedBytes: 2, doneBytes: 3, unreadable: false, resumed: 1,
    status: 'partial', summary: 'Sent 3 B · skipped 1 (2 B)' },
])('reports directory upload only after acknowledgement: $scenario', async ({
  skippedCount, skippedBytes, doneBytes, unreadable, resumed, status, summary,
}) => {
  const { panel } = browsing();
  const handle = {
    async *values() {
      for (const size of [4, 2]) {
        const file = {
          size, lastModified: 1000,
          slice: (start: number, end: number) => ({ arrayBuffer: async () => new ArrayBuffer(end - start) }),
        };
        yield { kind: 'file', name: `${size}.txt`, getFile: async () => file };
      }
      if (unreadable) yield { kind: 'file', name: 'locked.txt', getFile: async () => { throw new Error('denied'); } };
    },
  };
  panel.localEntries = [{ name: 'docs', kind: 'dir', handle }];
  panel.jobs = [];
  panel.readRemote = vi.fn();
  panel.el.jobsWrap = { innerHTML: '', querySelectorAll: () => [] };
  delete panel.renderJobs;
  const blocks: number[] = [];
  panel.post.mockImplementation(({ c, id, fileNum, data }: { c: string; id: number; fileNum: number; data?: Uint8Array }) => {
    if (c === 'ftDigest') {
      const skip = resumed ? fileNum === 1 : fileNum < skippedCount;
      const confirm = { t: 'ftSendConfirm', id, fileNum, skip, offsetBytes: skip ? 0 : resumed };
      queueMicrotask(() => {
        panel.onEvent(confirm);
        panel.onEvent(confirm);
      });
    } else if (c === 'ftBlock' && data?.length) {
      blocks.push(data.length);
      queueMicrotask(() => panel.onEvent({ t: 'ftSent', id, fileNum, buffered: 0 }));
    }
  });

  await panel.startUpload();
  const job = panel.jobs[0];
  expect(blocks).toEqual(resumed ? [3] : [4, 2].slice(skippedCount));
  expect(job).toMatchObject({ status: 'running', totalSize: 6, doneBytes, skippedBytes, skippedCount, uploadDoneSent: true });
  expect(job.resumedBytes ?? 0).toBe(resumed);
  expect(panel.post).toHaveBeenLastCalledWith({ c: 'ftDone', id: job.id, fileNum: 2 });
  expect(panel.opts.toast).not.toHaveBeenCalled();
  expect(panel.readRemote).not.toHaveBeenCalled();
  const log = skippedCount ? summary : 'Sent "2 files" (6 B).';
  expect(panel.log).not.toHaveBeenCalledWith(log);
  const logsBeforeAck = panel.log.mock.calls.length;

  const ack = { t: 'ftDone', id: job.id, fileNum: 2 };
  panel.onEvent(ack);
  panel.onEvent(ack);
  expect(job).toMatchObject({ status, doneBytes, skippedBytes, skippedCount });
  expect(panel.log).toHaveBeenCalledTimes(logsBeforeAck + 1);
  expect(panel.log).toHaveBeenLastCalledWith(log);
  expect(panel.opts.toast).toHaveBeenCalledOnce();
  expect(panel.opts.toast).toHaveBeenCalledWith(skippedCount ? summary : 'Sent 2 files');
  expect(panel.readRemote).toHaveBeenCalledTimes(skippedCount === 2 ? 0 : 1);
  expect(panel.el.jobsWrap.innerHTML).toContain(summary);
  expect(panel.el.jobsWrap.innerHTML).toContain('style="width:100%"');
  if (unreadable) expect(panel.el.jobsWrap.innerHTML).toContain('docs/locked.txt');
});
