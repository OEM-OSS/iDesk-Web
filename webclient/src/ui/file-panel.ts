// iDesk web client — in-session file-transfer panel.
//
// Slides over the live desktop viewport (no separate window, no second login):
// the panel opens its own FILE_TRANSFER relay connection to the same peer,
// authenticating silently with the h1 credential the desktop session already
// proved. Dual-pane manager in the iDesk style: local computer left,
// remote computer right, Send/Receive between them, transfer queue + event
// log at the bottom, close (×) returns to the desktop.
//
// Local side is the browser, so "local" means:
//   - Chromium: a real directory opened with showDirectoryPicker() — browse,
//     upload from and download into it (writes are atomic: data commits on
//     close, so a cancelled download never clobbers an existing file).
//   - Fallback: stage files with a picker/drag-drop for upload; downloads go
//     to the browser's Downloads folder.
//
// Wire protocol (second relay connection, ConnType.FILE_TRANSFER):
//   browse    read_dir -> dir(id=0)
//   download  send{id} -> dir(id) file list -> per file: digest -> our
//             send_confirm(offset) -> blocks (empty block = EOF) -> done(id)
//   upload    receive{id, files} -> per file: our digest -> peer confirm
//             (send_confirm, or digest{is_upload} asking us to decide) ->
//             blocks -> done(id, fileCount) -> peer echoes done
//   ops       create/remove_file/remove_dir/rename -> done/error ack
import './file-panel.css';
import type { FtDirectory, FtEntry, SessionConfig, SessionEvent, SessionState, UiCommand } from '../core/contracts';
import {
  FT_BLOCK_SIZE,
  formatBytes,
  isDirKind,
  joinRemote,
  parentRemote,
  sepForPlatform,
} from '../core/file-transfer';
import { escapeHtml, iconHtml } from './common';
import { htl, pageLang, tl, tn } from '../i18n';
import { isRtcEvent, webRtcFor, type WorkerRtc } from './webrtc-host';
import { withTicket, type PageTickets } from './page-tickets';

type PickerWindow = Window & {
  showDirectoryPicker?(opts?: { mode?: 'read' | 'readwrite' }): Promise<FileSystemDirectoryHandle>;
};

// queryPermission/requestPermission are WICG additions not yet in lib.dom.
type PermissionedHandle = FileSystemDirectoryHandle & {
  queryPermission?(desc: { mode: 'read' | 'readwrite' }): Promise<PermissionState>;
  requestPermission?(desc: { mode: 'read' | 'readwrite' }): Promise<PermissionState>;
};

const MEM_DOWNLOAD_WARN = 512 * 1024 * 1024; // fallback downloads buffer in RAM
const MAX_CONFLICT_BACKLOG = 128 * FT_BLOCK_SIZE;

type ConflictDecision = { action: 'overwrite' | 'skip' | 'cancel'; applyAll: boolean };
type ConflictPolicy = 'ask' | 'overwrite' | 'skip';
type ConflictInfo = { fileSize: number; lastModifiedSec: number };
type LocalTarget = { handle: FileSystemFileHandle; size: number; lastModified: number };

type LocalEntry = {
  kind: 'dir' | 'file';
  name: string;
  size: number;
  modifiedMs: number;
  handle?: FileSystemDirectoryHandle | FileSystemFileHandle;
  file?: File; // fallback staged file
};

type UploadFile = { rel: string; file: File };

type RemoteContext = {
  worker: Worker;
  path: string;
  sep: '\\' | '/';
  generation: number;
};

function validLeaf(name: string): boolean {
  return !!name && name !== '.' && name !== '..' && !/[\\/\0]/.test(name);
}

type Job = {
  id: number;
  kind: 'download' | 'upload';
  label: string;
  status: 'starting' | 'running' | 'done' | 'partial' | 'error' | 'cancelled';
  error?: string;
  totalSize: number;
  doneBytes: number;
  skippedBytes: number;
  skippedCount: number;
  unreadable?: string[];
  resumedBytes?: number;
  fileCount: number;
  currentFile: string;
  policy: ConflictPolicy | null; // sticky per-job override from "apply to all"
  resolvingConflict?: boolean;
  startMs: number;
  lastBytes: number; // for speed sampling
  lastSampleMs: number;
  speedBps: number;
  // download state
  remoteFiles?: FtEntry[];
  directory?: boolean;
  sourceSep?: RemoteContext['sep'];
  targets?: Set<string>;
  nextFile?: number;
  fileBytes?: number;
  destDir?: FileSystemDirectoryHandle | null; // null = memory/anchor fallback
  curFileNum?: number;
  localTarget?: LocalTarget; // the entry approved for overwrite or created for this file
  queuedBytes?: number;
  writable?: FileSystemWritableFileStream;
  memBuf?: Uint8Array[];
  writeChain?: Promise<void>;
  // upload state
  files?: UploadFile[];
  activeFileNum?: number;
  confirmWaiter?: (r: { skip: boolean; offsetBytes: number } | 'cancelled') => void;
  sentWaiter?: (buffered: number) => void;
  uploadDoneSent?: boolean;
};

type PendingConflict = {
  jobId: number;
  name: string;
  detail: string;
  resolve: (d: ConflictDecision) => void;
};

export type FilePanelOpts = {
  viewport: HTMLElement;
  workerUrl: string;
  tickets?: PageTickets;
  allowed?: () => boolean;
  toast: (msg: string) => void;
  // Built fresh on every (re)connect — must carry connType:'fileTransfer' and
  // the session's h1 credential; null when the desktop session isn't ready.
  getConfig: () => SessionConfig | null;
};

type Els = {
  panel: HTMLElement;
  status: HTMLElement;
  btnHidden: HTMLButtonElement;
  localSub: HTMLElement;
  localPath: HTMLInputElement;
  localBody: HTMLElement;
  localFoot: HTMLElement;
  localEmpty: HTMLElement;
  remoteSub: HTMLElement;
  remotePath: HTMLInputElement;
  remoteBody: HTMLElement;
  remoteFoot: HTMLElement;
  remoteEmpty: HTMLElement;
  btnSend: HTMLButtonElement;
  btnRecv: HTMLButtonElement;
  btnNew: HTMLButtonElement;
  btnRename: HTMLButtonElement;
  btnDelete: HTMLButtonElement;
  btnPickSend: HTMLButtonElement;
  tabJobs: HTMLButtonElement;
  tabLog: HTMLButtonElement;
  jobsWrap: HTMLElement;
  logWrap: HTMLElement;
  dialog: HTMLElement;
};

function q<T extends Element>(scope: ParentNode, sel: string): T {
  const el = scope.querySelector<T>(sel);
  if (!el) throw new Error(`rdclient: missing element ${sel}`);
  return el;
}

function nowMs(): number {
  return Date.now();
}

export class FilePanel {
  private readonly opts: FilePanelOpts;
  private el!: Els;
  private worker: Worker | undefined;
  private rtc: WorkerRtc | undefined;
  private state: SessionState = 'closed';
  private peerLabel = '';
  private peerPlatform = '';
  private peerSkipsUnreadable = false;
  private sep: '\\' | '/' = '/';
  private showHidden = false;
  private nextId = 1;
  private jobs: Job[] = [];
  private conflicts: PendingConflict[] = [];
  private conflictOpen = false;
  private finishDialog?: (ok: boolean) => void;
  private openConflict?: { jobId: number; cancel: () => void };
  private ops = new Map<number, { desc: string; refresh: boolean }>();
  private ticker: ReturnType<typeof setInterval> | undefined;
  private beforeUnload = (): void => this.post({ c: 'disconnect' });

  // remote pane
  private remotePathValue = '';
  private remoteAtDriveList = false;
  private initialDirectoryTimer?: ReturnType<typeof setTimeout>;
  private remoteGeneration = 0;
  private remoteLoading = false;
  private queuedDirectory?: string;
  private remoteEntries: FtEntry[] = [];
  private remoteSel = new Set<number>();
  private remoteAnchor = -1;

  // local pane
  private fsMode = false;
  private rootHandle: FileSystemDirectoryHandle | undefined;
  private dirStack: FileSystemDirectoryHandle[] = []; // [root, ..., cwd]
  private localEntries: LocalEntry[] = [];
  private staged: File[] = []; // fallback mode
  private localSel = new Set<number>();
  private localAnchor = -1;
  private localListGen = 0;

  constructor(opts: FilePanelOpts) {
    this.opts = opts;
    this.fsMode = typeof (window as PickerWindow).showDirectoryPicker === 'function';
    this.render();
    this.ticker = setInterval(() => this.tickJobs(), 500);
    window.addEventListener('beforeunload', this.beforeUnload);
    this.log(tl('file_transfer_panel_ready'));
    if (!this.fsMode) {
      this.log(tl('this_browser_lacks_file_system'));
    }
  }

  get isOpen(): boolean {
    return !this.el.panel.classList.contains('rd-ft-closed');
  }

  toggle(): void {
    if (this.isOpen) this.close();
    else this.open();
  }

  open(): void {
    this.el.panel.classList.remove('rd-ft-closed');
    this.connectIfNeeded();
  }

  close(): void {
    // Hide only — the file connection stays warm (the session core echoes the
    // peer's TestDelay keepalive) so reopening is instant and running
    // transfers continue in the background.
    this.el.panel.classList.add('rd-ft-closed');
  }

  destroy(): void {
    this.state = 'closed';
    this.post({ c: 'disconnect' });
    this.teardown();
    if (this.ticker) clearInterval(this.ticker);
    window.removeEventListener('beforeunload', this.beforeUnload);
    this.el.panel.remove();
  }

  // --- connection ------------------------------------------------------------

  private connectIfNeeded(): void {
    if (this.opts.allowed?.() === false) return;
    if (this.worker && this.state !== 'error' && this.state !== 'closed') return;
    const config = this.opts.getConfig();
    if (!config) {
      this.setStatus('error', tl('desktop_session_is_not_connected'));
      return;
    }
    this.peerLabel = config.peerId;
    this.teardown();
    const worker = new Worker(this.opts.workerUrl, { type: 'module' });
    this.worker = worker;
    this.rtc = webRtcFor(worker, (uid) => void retryRelay(worker, uid));
    worker.onmessage = (e: MessageEvent) => {
      if (this.worker !== worker) return;
      if (!isRtcEvent(this.rtc, e.data)) this.onEvent(e.data as SessionEvent);
    };
    worker.onerror = (e: ErrorEvent) => {
      this.state = 'error';
      this.setStatus('error', e.message || tl('session_worker_failed'));
      this.teardown();
    };
    const retryRelay = withTicket(this.opts.tickets, config, () => this.worker === worker,
      () => this.post({ c: 'connectFile', config }),
      (detail) => this.onEvent({ t: 'state', state: 'error', detail: detail ?? tl('connection_failed') }));
    this.state = 'connecting';
    this.setStatus('busy', tl('opening_file_channel'));
  }

  private teardown(): void {
    this.cancelInitialDirectory();
    this.peerPlatform = '';
    this.peerSkipsUnreadable = false;
    this.sep = '/';
    this.remoteAtDriveList = false;
    const w = this.worker;
    this.worker = undefined;
    this.remoteGeneration++;
    this.remoteLoading = false;
    this.queuedDirectory = undefined;
    this.remotePathValue = '';
    this.remoteEntries = [];
    this.remoteSel.clear();
    this.ops.clear();
    this.el.remotePath.value = '';
    this.updateButtons();
    if (w) {
      w.onmessage = null;
      w.onerror = null;
      setTimeout(() => w.terminate(), 250);
    }
    this.rtc?.close();
    this.rtc = undefined;
    // Drain queued decisions before closing the visible dialog. Its callback
    // pumps the queue, which may still contain a job already removed from UI.
    for (const item of this.conflicts.splice(0)) item.resolve({ action: 'cancel', applyAll: false });
    this.openConflict?.cancel();
    this.finishDialog?.(false);
    this.openConflict = undefined;
    this.finishDialog = undefined;
    this.conflictOpen = false;
    for (const job of this.jobs) {
      if (job.status === 'running' || job.status === 'starting') {
        job.status = 'error';
        job.error = tl('connection_closed');
        this.abortTransfer(job);
      }
    }
    this.renderJobs();
  }

  private post(cmd: UiCommand, transfer?: Transferable[]): void {
    if (!this.worker) return;
    if (cmd.c !== 'disconnect' && this.opts.allowed?.() === false) return;
    if (transfer) this.worker.postMessage(cmd, transfer);
    else this.worker.postMessage(cmd);
  }

  // --- DOM -------------------------------------------------------------------

  private render(): void {
    const pane = (side: 'local' | 'remote', title: string, headBtns: string, pathBtns: string): string => `
      <section class="rd-ft-pane" id="rd-ft-${side}">
        <header class="rd-ft-pane-head">
          <span class="rd-ft-pane-ic">${iconHtml(side === 'local' ? 'monitor' : 'folderTransfer')}</span>
          <div class="rd-ft-pane-title">
            <strong>${escapeHtml(title)}</strong>
            <small id="rd-ft-${side}-sub"></small>
          </div>
          <div class="rd-ft-pane-actions">${headBtns}</div>
        </header>
        <div class="rd-ft-pathrow">
          ${pathBtns}
          <input id="rd-ft-${side}-path" class="rd-ft-path" type="text" spellcheck="false" autocomplete="off"
                 placeholder="${side === 'remote' ? htl('remote_path') : ''}" ${side === 'local' ? 'readonly' : ''}>
          <button type="button" class="rd-btn" id="rd-ft-${side}-refresh" title="${htl('refresh')}">${iconHtml('refresh')}</button>
        </div>
        <div class="rd-ft-listwrap">
          <table class="rd-ft-table">
            <thead><tr><th>${htl('name')}</th><th class="rd-ft-col-size">${htl('size')}</th><th class="rd-ft-col-mod">${htl('modified')}</th></tr></thead>
            <tbody id="rd-ft-${side}-body"></tbody>
          </table>
          <div class="rd-ft-empty" id="rd-ft-${side}-empty" hidden></div>
        </div>
        <footer class="rd-ft-foot" id="rd-ft-${side}-foot"></footer>
      </section>`;

    const sBtn = (id: string, icon: string, title: string): string =>
      `<button type="button" class="rd-btn" id="${id}" title="${escapeHtml(title)}">${icon}</button>`;

    const panel = document.createElement('div');
    panel.id = 'rd-ft-overlay';
    panel.className = 'rd-ft-closed';
    panel.innerHTML = `
      <header class="rd-ft-head">
        <span class="rd-ft-title">${iconHtml('folderTransfer')}<span>${htl('file_transfer_2')}</span></span>
        <span class="rd-ft-status" id="rd-ft-status"></span>
        <span class="rd-ft-head-spacer"></span>
        ${sBtn('rd-ft-hidden', iconHtml('eyeOff'), tl('show_hidden_files'))}
        ${sBtn('rd-ft-close', iconHtml('close'), tl('close_file_transfer'))}
      </header>
      <div class="rd-ft-panes">
        ${pane(
          'local',
          tl('this_computer'),
          sBtn('rd-ft-local-send', iconHtml('fileUpload'), tl('send_files_pick_files_from')) +
            (this.fsMode
              ? sBtn('rd-ft-local-open', iconHtml('folderOpen'), tl('open_local_folder'))
              : sBtn('rd-ft-local-add', iconHtml('folderOpen'), tl('add_files_stage'))),
          sBtn('rd-ft-local-up', iconHtml('arrowUp'), tl('up_one_level')),
        )}
        <div class="rd-ft-mid">
          <button type="button" class="rd-ft-go" id="rd-ft-send" title="${htl('send_selected_remote_computer')}" disabled>
            <span>${htl('send')}</span>${iconHtml('sendRight')}
          </button>
          <button type="button" class="rd-ft-go rd-ft-go-recv" id="rd-ft-recv" title="${htl('receive_selected_from_remote_computer')}" disabled>
            ${iconHtml('sendLeft')}<span>${htl('receive')}</span>
          </button>
        </div>
        ${pane(
          'remote',
          tl('remote_computer'),
          [
            sBtn('rd-ft-remote-new', iconHtml('newFolder'), tl('new_folder')),
            sBtn('rd-ft-remote-rename', iconHtml('rename'), tl('rename_selected')),
            sBtn('rd-ft-remote-del', iconHtml('trash'), tl('delete_selected')),
          ].join(''),
          sBtn('rd-ft-remote-up', iconHtml('arrowUp'), tl('up_one_level')) +
            sBtn('rd-ft-remote-home', iconHtml('home'), tl('home_directory')),
        )}
      </div>
      <div class="rd-ft-bottom">
        <div class="rd-ft-tabs">
          <button type="button" class="rd-ft-tab rd-active" id="rd-ft-tab-jobs">${htl('transfers')}</button>
          <button type="button" class="rd-ft-tab" id="rd-ft-tab-log">${htl('event_log')}</button>
        </div>
        <div class="rd-ft-jobs" id="rd-ft-jobs"><div class="rd-ft-none">${htl('no_transfers_yet')}</div></div>
        <div class="rd-ft-log" id="rd-ft-log" hidden></div>
      </div>
      <div id="rd-ft-dialog" hidden></div>`;
    this.opts.viewport.appendChild(panel);

    const m = panel;
    this.el = {
      panel,
      status: q(m, '#rd-ft-status'),
      btnHidden: q(m, '#rd-ft-hidden'),
      localSub: q(m, '#rd-ft-local-sub'),
      localPath: q(m, '#rd-ft-local-path'),
      localBody: q(m, '#rd-ft-local-body'),
      localFoot: q(m, '#rd-ft-local-foot'),
      localEmpty: q(m, '#rd-ft-local-empty'),
      remoteSub: q(m, '#rd-ft-remote-sub'),
      remotePath: q(m, '#rd-ft-remote-path'),
      remoteBody: q(m, '#rd-ft-remote-body'),
      remoteFoot: q(m, '#rd-ft-remote-foot'),
      remoteEmpty: q(m, '#rd-ft-remote-empty'),
      btnSend: q(m, '#rd-ft-send'),
      btnRecv: q(m, '#rd-ft-recv'),
      btnNew: q(m, '#rd-ft-remote-new'),
      btnRename: q(m, '#rd-ft-remote-rename'),
      btnDelete: q(m, '#rd-ft-remote-del'),
      btnPickSend: q(m, '#rd-ft-local-send'),
      tabJobs: q(m, '#rd-ft-tab-jobs'),
      tabLog: q(m, '#rd-ft-tab-log'),
      jobsWrap: q(m, '#rd-ft-jobs'),
      logWrap: q(m, '#rd-ft-log'),
      dialog: q(m, '#rd-ft-dialog'),
    };

    this.el.localSub.textContent = this.fsMode ? tl('browser_no_folder_opened') : tl('browser_staged_files');

    q<HTMLButtonElement>(m, '#rd-ft-close').addEventListener('click', () => this.close());
    this.el.btnHidden.addEventListener('click', () => {
      this.showHidden = !this.showHidden;
      this.el.btnHidden.innerHTML = iconHtml(this.showHidden ? 'eye' : 'eyeOff');
      this.el.btnHidden.title = this.showHidden ? tl('hide_hidden_files') : tl('show_hidden_files');
      this.readRemote(this.remotePathValue);
      void this.refreshLocal();
    });

    this.el.btnPickSend.addEventListener('click', () => this.pickAndSendFiles());
    if (this.fsMode) {
      q<HTMLButtonElement>(m, '#rd-ft-local-open').addEventListener('click', () => void this.openLocalFolder());
    } else {
      q<HTMLButtonElement>(m, '#rd-ft-local-add').addEventListener('click', () => this.pickStagedFiles());
    }
    q<HTMLButtonElement>(m, '#rd-ft-local-up').addEventListener('click', () => void this.localUp());
    q<HTMLButtonElement>(m, '#rd-ft-local-refresh').addEventListener('click', () => void this.refreshLocal());
    q<HTMLButtonElement>(m, '#rd-ft-remote-up').addEventListener('click', () => this.remoteUp());
    q<HTMLButtonElement>(m, '#rd-ft-remote-home').addEventListener('click', () => this.readRemote(''));
    q<HTMLButtonElement>(m, '#rd-ft-remote-refresh').addEventListener('click', () => this.readRemote(this.remotePathValue));
    this.el.btnNew.addEventListener('click', () => this.newRemoteFolder());
    this.el.btnRename.addEventListener('click', () => this.renameRemote());
    this.el.btnDelete.addEventListener('click', () => this.deleteRemote());
    this.el.remotePath.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') this.readRemote(this.el.remotePath.value.trim());
    });

    this.el.btnSend.addEventListener('click', () => void this.startUpload());
    this.el.btnRecv.addEventListener('click', () => this.startDownloads());

    this.wireList(this.el.localBody, 'local');
    this.wireList(this.el.remoteBody, 'remote');

    const setTab = (tab: 'jobs' | 'log'): void => {
      this.el.tabJobs.classList.toggle('rd-active', tab === 'jobs');
      this.el.tabLog.classList.toggle('rd-active', tab === 'log');
      this.el.jobsWrap.hidden = tab !== 'jobs';
      this.el.logWrap.hidden = tab !== 'log';
    };
    this.el.tabJobs.addEventListener('click', () => setTab('jobs'));
    this.el.tabLog.addEventListener('click', () => setTab('log'));

    // drag & drop upload (files only) onto the remote pane; onto the local pane
    // in fallback mode it stages them.
    const remotePane = q<HTMLElement>(m, '#rd-ft-remote');
    const localPane = q<HTMLElement>(m, '#rd-ft-local');
    for (const [paneEl, handler] of [
      [remotePane, (files: File[]) => void this.uploadFiles(files.map((f) => ({ rel: f.name, file: f })))],
      [localPane, (files: File[]) => this.stageFiles(files)],
    ] as Array<[HTMLElement, (files: File[]) => void]>) {
      paneEl.addEventListener('dragover', (e) => {
        e.preventDefault();
        paneEl.classList.add('rd-ft-drop');
      });
      paneEl.addEventListener('dragleave', () => paneEl.classList.remove('rd-ft-drop'));
      paneEl.addEventListener('drop', (e) => {
        e.preventDefault();
        paneEl.classList.remove('rd-ft-drop');
        const files = Array.from(e.dataTransfer?.files ?? []);
        if (files.length) handler(files);
      });
    }

    this.updateLocalEmpty();
    this.renderLocal();
    this.renderRemote();
    this.updateButtons();
  }

  private setStatus(kind: 'busy' | 'ok' | 'error', text: string): void {
    const s = this.el.status;
    s.className = `rd-ft-status rd-ft-status-${kind}`;
    s.innerHTML =
      (kind === 'busy' ? '<span class="rd-spinner" aria-hidden="true"></span>' : '') +
      `<span>${escapeHtml(text)}</span>` +
      (kind === 'error' ? '<button type="button" class="rd-ft-retry" id="rd-ft-retry">' + htl('retry') + '</button>' : '');
    s.querySelector('#rd-ft-retry')?.addEventListener('click', () => this.connectIfNeeded());
  }

  private wireList(tbody: HTMLElement, side: 'local' | 'remote'): void {
    tbody.addEventListener('click', (e) => {
      const tr = (e.target as HTMLElement).closest('tr[data-idx]');
      if (!tr) return;
      const idx = Number(tr.getAttribute('data-idx'));
      const sel = side === 'local' ? this.localSel : this.remoteSel;
      const anchor = side === 'local' ? this.localAnchor : this.remoteAnchor;
      if (e.shiftKey && anchor >= 0) {
        sel.clear();
        const [a, b] = [Math.min(anchor, idx), Math.max(anchor, idx)];
        for (let i = a; i <= b; i++) sel.add(i);
      } else if (e.metaKey || e.ctrlKey) {
        if (sel.has(idx)) sel.delete(idx);
        else sel.add(idx);
        if (side === 'local') this.localAnchor = idx;
        else this.remoteAnchor = idx;
      } else {
        sel.clear();
        sel.add(idx);
        if (side === 'local') this.localAnchor = idx;
        else this.remoteAnchor = idx;
      }
      // Repaint the selection in place: replacing the rows would make Chrome
      // drop the dblclick that opens a folder (#157).
      for (const row of tbody.querySelectorAll<HTMLElement>('tr[data-idx]')) {
        row.classList.toggle('rd-sel', sel.has(Number(row.dataset.idx)));
      }
      if (side === 'local') this.renderLocalFoot();
      else this.renderRemoteFoot();
      this.updateButtons();
    });
    tbody.addEventListener('dblclick', (e) => {
      const tr = (e.target as HTMLElement).closest('tr[data-idx]');
      if (!tr) return;
      const idx = Number(tr.getAttribute('data-idx'));
      if (side === 'remote') {
        if (this.remoteLoading) return;
        const entry = this.remoteEntries[idx];
        if (!entry) return;
        if (entry.kind === 'drive') {
          if (/^[a-zA-Z]:[\\/]?$/.test(entry.name)) this.readRemote(entry.name.slice(0, 2) + '\\');
        } else if (isDirKind(entry.kind)) this.readRemote(joinRemote(this.remotePathValue, entry.name, this.sep));
        else void this.startDownloadOf([entry]);
      } else {
        const entry = this.localEntries[idx];
        if (!entry) return;
        if (entry.kind === 'dir' && this.fsMode) void this.localEnter(entry);
      }
    });
  }

  // --- session events --------------------------------------------------------

  private onEvent(ev: SessionEvent): void {
    switch (ev.t) {
      case 'state':
        this.state = ev.state;
        switch (ev.state) {
          case 'streaming':
            this.setStatus('ok', `${tl('connected')} · ${this.peerLabel}`);
            this.log(tl('file_channel_established', { peer: this.peerLabel }));
            // Native peers normally send the home listing after login. Only
            // request it ourselves if a peer omits that unsolicited response.
            if (!this.remotePathValue && !this.remoteLoading && this.initialDirectoryTimer === undefined) {
              this.initialDirectoryTimer = setTimeout(() => {
                this.initialDirectoryTimer = undefined;
                if (!this.remotePathValue && !this.remoteLoading) this.readRemote('');
              }, 400);
            }
            break;
          case 'error':
            this.teardown();
            this.setStatus('error', ev.detail || tl('connection_failed'));
            this.log(tl('file_channel_error', { detail: ev.detail || tl('unknown_error') }));
            break;
          case 'closed':
            this.teardown();
            this.setStatus('error', tl('file_channel_closed'));
            this.log(tl('file_channel_closed_2'));
            break;
          case 'needAccept':
            this.setStatus('busy', tl('waiting_for_remote_user_accept_3'));
            break;
          default:
            this.setStatus('busy', tl('opening_file_channel'));
        }
        this.updateButtons();
        this.renderRemote();
        break;
      case 'peerInfo':
        try {
          this.peerSkipsUnreadable = JSON.parse(ev.platformAdditions || '{}')?.skip_unreadable === true;
        } catch {
          this.peerSkipsUnreadable = false;
        }
        if (ev.platform) {
          this.peerPlatform = ev.platform;
          this.sep = sepForPlatform(this.peerPlatform);
        }
        if (this.remotePathValue === '/') {
          this.remoteAtDriveList = this.sep === '\\' || this.remoteEntries.some((e) => e.kind === 'drive');
          if (this.remoteAtDriveList) this.sep = '\\';
          this.updateButtons();
        }
        this.el.remoteSub.textContent = ev.username ? `${ev.username}@${ev.hostname}` : ev.hostname;
        break;
      case 'loginError':
        // Shouldn't happen (same credential as the live desktop session), but
        // surface it honestly if the peer rejects the file channel.
        this.teardown();
        this.state = 'error';
        this.setStatus('error', ev.message || tl('file_channel_login_failed_2'));
        this.log(tl('file_channel_login_failed', { message: ev.message }));
        this.updateButtons();
        break;
      case 'msgbox': {
        const text = ev.text || ev.title;
        if (text) this.opts.toast(ev.title && ev.text ? `${ev.title}: ${ev.text}` : text);
        break;
      }
      case 'ftDir':
        this.onFtDir(ev.dir);
        break;
      case 'ftDigest':
        void this.onFtDigest(ev);
        break;
      case 'ftSendConfirm': {
        const job = this.jobById(ev.id);
        if (job?.kind === 'upload' && ev.fileNum === job.activeFileNum && !job.resolvingConflict) {
          job.confirmWaiter?.({ skip: ev.skip, offsetBytes: ev.offsetBytes });
        }
        break;
      }
      case 'ftSent': {
        const job = this.jobById(ev.id);
        if (job?.kind === 'upload' && ev.fileNum === job.activeFileNum) job.sentWaiter?.(ev.buffered);
        break;
      }
      case 'ftBlock':
        this.onFtBlock(ev);
        break;
      case 'ftDone':
        this.onFtDone(ev.id, ev.fileNum);
        break;
      case 'ftError': {
        if (ev.source !== 'local-decompression') {
          if (ev.skipped === true) this.onUnreadable(ev.id, ev.fileNum);
          else this.onFtError(ev.id, ev.fileNum, ev.error);
          break;
        }
        const job = this.jobById(ev.id);
        if (job?.kind === 'download' && !this.jobStopped(job)) {
          this.failTransfer(job, ev.fileNum, ev.error);
          this.post({ c: 'ftCancel', id: job.id });
        }
        break;
      }
      default:
        break;
    }
  }

  // --- remote pane -----------------------------------------------------------

  private remoteContext(): RemoteContext | undefined {
    if (!this.worker || this.state !== 'streaming' || this.remoteLoading || !this.remotePathValue || this.remoteAtDriveList) return;
    return { worker: this.worker, path: this.remotePathValue, sep: this.sep, generation: this.remoteGeneration };
  }

  private stillCurrent(ctx: RemoteContext): boolean {
    const current = this.remoteContext();
    if (current?.worker === ctx.worker && current.generation === ctx.generation && current.path === ctx.path) return true;
    this.opts.toast(tl('remote_folder_changed'));
    return false;
  }

  private cancelInitialDirectory(): void {
    clearTimeout(this.initialDirectoryTimer);
    this.initialDirectoryTimer = undefined;
  }

  private readRemote(path: string): void {
    if (this.state !== 'streaming') return;
    this.cancelInitialDirectory();
    this.remoteGeneration++;
    // Directory listings all have id 0. Keep only the latest queued navigation.
    if (this.remoteLoading) {
      this.queuedDirectory = path;
      return;
    }
    this.remoteLoading = true;
    this.updateButtons();
    this.post({ c: 'ftReadDir', path, includeHidden: this.showHidden });
  }

  private finishDirectoryRead(): boolean {
    this.cancelInitialDirectory();
    this.remoteGeneration++;
    this.remoteLoading = false;
    const next = this.queuedDirectory;
    this.queuedDirectory = undefined;
    if (next === undefined) return true;
    this.readRemote(next);
    return false;
  }

  private remoteUp(): void {
    const parent = parentRemote(this.remotePathValue, this.sep);
    // '' from a Windows drive root means "list the drives" (path "/").
    this.readRemote(parent === '' && this.sep === '\\' ? '/' : parent);
  }

  private onFtDir(dir: FtDirectory): void {
    // Directory listings for the browse pane come back with id=0 (and the
    // unsolicited post-login home listing). id>0 = a transfer job's file list.
    if (dir.id !== 0) {
      const job = this.jobById(dir.id);
      if (job && job.kind === 'download' && !this.jobStopped(job) && !job.remoteFiles) {
        // Native single-file manifests omit the name. Directory entries
        // are relative to the selected directory, even for one child.
        const files = dir.entries.map((entry) => {
          const name = (job.sourceSep ?? this.sep) === '\\' ? entry.name.replaceAll('\\', '/') : entry.name;
          return { ...entry, name: job.directory ? job.label + '/' + name : name || job.label };
        });
        if ((!job.directory && files.length !== 1) || !validLeaf(job.label)
          || files.some((e) => (!job.directory && e.name !== job.label)
            || !e.name.split('/').every(validLeaf)
            || !Number.isSafeInteger(e.size) || e.size < 0)) {
          this.failDownload(job, new Error(tl('invalid_file_list')));
          return;
        }
        if (!this.reserveTargets(job, files)) {
          this.failDownload(job, new Error(tl('download_target_busy')));
          return;
        }
        job.remoteFiles = files;
        job.fileCount = files.length;
        job.totalSize = files.reduce((s, e) => s + e.size, 0);
        job.status = 'running';
        this.renderJobs();
      }
      return;
    }
    if (!this.finishDirectoryRead()) return;
    const windows = sepForPlatform(this.peerPlatform) === '\\';
    this.remoteAtDriveList = dir.entries.some((e) => e.kind === 'drive')
      || (dir.path === '/' && (windows || (!this.peerPlatform && this.sep === '\\')));
    this.sep = this.remoteAtDriveList || windows || dir.path.includes('\\') || /^[a-zA-Z]:/.test(dir.path) ? '\\' : '/';
    this.remotePathValue = dir.path;
    this.el.remotePath.value = dir.path;
    const entries = dir.entries.filter((e) => this.showHidden || !e.isHidden);
    entries.sort((a, b) => {
      const da = isDirKind(a.kind) ? 0 : 1;
      const db = isDirKind(b.kind) ? 0 : 1;
      if (da !== db) return da - db;
      return a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
    });
    this.remoteEntries = entries;
    this.remoteSel.clear();
    this.remoteAnchor = -1;
    this.renderRemote();
    this.updateButtons();
  }

  private renderRemote(): void {
    const rows = this.remoteEntries.map((e, i) => {
      const icon = isDirKind(e.kind) ? (e.kind === 'drive' ? 'drive' : 'folder') : 'file';
      const size = isDirKind(e.kind) ? '—' : formatBytes(e.size);
      const mod = e.modifiedSec ? new Date(e.modifiedSec * 1000).toLocaleString(pageLang()) : '—';
      return `<tr data-idx="${i}" class="${this.remoteSel.has(i) ? 'rd-sel' : ''}${e.isHidden ? ' rd-hiddenfile' : ''}">
        <td><span class="rd-ft-ic">${iconHtml(icon)}</span>${escapeHtml(e.name)}</td>
        <td class="rd-ft-col-size">${size}</td><td class="rd-ft-col-mod">${mod}</td></tr>`;
    });
    this.el.remoteBody.innerHTML = rows.join('');
    this.el.remoteEmpty.hidden = this.remoteEntries.length > 0;
    this.el.remoteEmpty.textContent = this.state === 'streaming' ? tl('empty_folder') : tl('not_connected');
    this.renderRemoteFoot();
  }

  private renderRemoteFoot(): void {
    const selSize = [...this.remoteSel].reduce((s, i) => s + (this.remoteEntries[i]?.size ?? 0), 0);
    this.el.remoteFoot.textContent = tl('n_of_m_selected', { n: this.remoteSel.size, m: this.remoteEntries.length }) +
      (selSize > 0 ? ` · ${formatBytes(selSize)}` : '');
  }

  // --- remote ops ------------------------------------------------------------

  private op(desc: string, refresh: boolean): number {
    const id = this.nextId++;
    this.ops.set(id, { desc, refresh });
    return id;
  }

  private newRemoteFolder(): void {
    const ctx = this.remoteContext();
    if (!ctx) return;
    this.promptDialog(tl('new_folder'), tl('folder_name'), '', (name) => {
      if (!name || !this.stillCurrent(ctx)) return;
      if (!validLeaf(name)) return this.opts.toast(tl('invalid_file_list'));
      const id = this.op(tl('create_folder', { name }), true);
      this.post({ c: 'ftCreateDir', id, path: joinRemote(ctx.path, name, ctx.sep) });
    });
  }

  private renameRemote(): void {
    const ctx = this.remoteContext();
    const [index] = this.remoteSel;
    const entry = this.remoteEntries[index];
    if (!ctx || this.remoteSel.size !== 1 || !entry || !validLeaf(entry.name) || entry.kind === 'drive') return;
    const path = joinRemote(ctx.path, entry.name, ctx.sep);
    this.promptDialog(tl('rename_title', { name: path }), tl('new_name'), entry.name, (name) => {
      if (!name || name === entry.name || !this.stillCurrent(ctx)) return;
      if (!validLeaf(name)) return this.opts.toast(tl('invalid_file_list'));
      const id = this.op(tl('rename_op', { old: entry.name, name }), true);
      this.post({ c: 'ftRename', id, path, newName: name });
    });
  }

  private deleteRemote(): void {
    const ctx = this.remoteContext();
    if (!ctx || !this.remoteSel.size) return;
    const entries = [...this.remoteSel].map((i) => this.remoteEntries[i]);
    if (entries.some((e) => !e || !validLeaf(e.name) || e.kind === 'drive')) return;
    const targets = entries.map((e) => ({ path: joinRemote(ctx.path, e.name, ctx.sep), directory: isDirKind(e.kind) }));
    const what = targets.map(({ path }) => '"' + path + '"').join('\n');
    this.confirmDialog(tl('delete_remote_confirm', { what }), () => {
      if (!this.stillCurrent(ctx)) return;
      for (const { path, directory } of targets) {
        const id = this.op(tl('delete_op', { name: path }), true);
        if (directory) this.post({ c: 'ftRemoveDir', id, path });
        else this.post({ c: 'ftRemoveFile', id, path, fileNum: 0 });
      }
    });
  }

  // ---- Local pane -----------------------------------------------------------

  private async openLocalFolder(): Promise<void> {
    const picker = (window as PickerWindow).showDirectoryPicker;
    if (!picker) return;
    try {
      // 'read' mode: Chrome's blocklist refuses readwrite grants on Desktop/
      // Documents etc. ("contains system files"). Reading is allowed almost
      // everywhere; write permission is requested per-folder when receiving.
      const handle = await picker.call(window, { mode: 'read' });
      this.rootHandle = handle;
      this.dirStack = [handle];
      this.localSel.clear();
      this.localAnchor = -1;
      await this.refreshLocal();
    } catch {
      return; // user cancelled the picker
    }
  }

  // True when Chrome grants (or the user approves) write access to `dir`.
  // Blocklisted folders auto-deny — callers fall back to Downloads saving.
  private async ensureWritable(dir: FileSystemDirectoryHandle): Promise<boolean> {
    const h = dir as PermissionedHandle;
    try {
      if (!h.queryPermission || !h.requestPermission) return true; // old impl: try and see
      if ((await h.queryPermission({ mode: 'readwrite' })) === 'granted') return true;
      return (await h.requestPermission({ mode: 'readwrite' })) === 'granted';
    } catch {
      return false;
    }
  }

  private localCwd(): FileSystemDirectoryHandle | undefined {
    return this.dirStack[this.dirStack.length - 1];
  }

  private async localEnter(entry: LocalEntry): Promise<void> {
    if (entry.kind !== 'dir' || !entry.handle) return;
    this.dirStack.push(entry.handle as FileSystemDirectoryHandle);
    this.localSel.clear();
    this.localAnchor = -1;
    await this.refreshLocal();
  }

  private async localUp(): Promise<void> {
    if (!this.fsMode || this.dirStack.length <= 1) return;
    this.dirStack.pop();
    this.localSel.clear();
    this.localAnchor = -1;
    await this.refreshLocal();
  }

  private async refreshLocal(): Promise<void> {
    if (!this.fsMode) {
      this.renderLocal();
      return;
    }
    const cwd = this.localCwd();
    if (!cwd) {
      this.renderLocal();
      return;
    }
    const gen = ++this.localListGen;
    const dirs: LocalEntry[] = [];
    const files: LocalEntry[] = [];
    try {
      for await (const handle of cwd.values()) {
        if (!this.showHidden && handle.name.startsWith('.')) continue;
        if (handle.kind === 'directory') {
          dirs.push({ kind: 'dir', name: handle.name, size: 0, modifiedMs: 0, handle: handle as FileSystemDirectoryHandle });
        } else {
          files.push({ kind: 'file', name: handle.name, size: 0, modifiedMs: 0, handle: handle as FileSystemFileHandle });
        }
      }
      await Promise.all(
        files.map(async (f) => {
          try {
            const file = await (f.handle as FileSystemFileHandle).getFile();
            f.size = file.size;
            f.modifiedMs = file.lastModified;
            f.file = file;
          } catch {
            /* unreadable entry — keep name only */
          }
        }),
      );
    } catch (e) {
      this.opts.toast(tl('folder_read_failed', { message: (e as Error).message }));
    }
    if (gen !== this.localListGen) return; // superseded by a newer navigation
    const cmp = (a: LocalEntry, b: LocalEntry): number =>
      a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });
    dirs.sort(cmp);
    files.sort(cmp);
    this.localEntries = [...dirs, ...files];
    this.el.localPath.value = this.dirStack.map((d) => d.name).join('/');
    this.el.localSub.textContent = tl('browser_folder', { name: this.rootHandle?.name ?? '' });
    this.renderLocal();
    this.updateButtons();
  }

  // --- local pane (fallback staging mode) -------------------------------------

  private pickStagedFiles(): void {
    const input = document.createElement('input');
    input.type = 'file';
    input.multiple = true;
    input.addEventListener('change', () => this.stageFiles(Array.from(input.files ?? [])));
    input.click();
  }

  // "Send files…": pick files from anywhere (Desktop included — the file
  // picker has none of the directory blocklist restrictions) and upload them
  // straight to the current remote folder.
  private pickAndSendFiles(): void {
    const ctx = this.remoteContext();
    if (!ctx) {
      this.opts.toast(tl('not_connected'));
      return;
    }
    const input = document.createElement('input');
    input.type = 'file';
    input.multiple = true;
    input.addEventListener('change', () => {
      const files = Array.from(input.files ?? []);
      if (files.length) void this.uploadFiles(files.map((f) => ({ rel: f.name, file: f })), ctx);
    });
    input.click();
  }

  private stageFiles(files: File[]): void {
    if (this.fsMode) return; // FS mode: local pane is a real folder, drops go via Send
    if (!files.length) return;
    this.staged.push(...files);
    this.renderLocal();
    this.updateButtons();
  }

  private renderLocal(): void {
    if (!this.fsMode) {
      this.localEntries = this.staged.map((f) => ({
        kind: 'file' as const,
        name: f.name,
        size: f.size,
        modifiedMs: f.lastModified,
        file: f,
      }));
    }
    const rows = this.localEntries.map((e, i) => {
      const icon = e.kind === 'dir' ? 'folder' : 'file';
      const size = e.kind === 'dir' ? '—' : formatBytes(e.size);
      const mod = e.modifiedMs ? new Date(e.modifiedMs).toLocaleString(pageLang()) : '—';
      return `<tr data-idx="${i}" class="${this.localSel.has(i) ? 'rd-sel' : ''}${e.name.startsWith('.') ? ' rd-hiddenfile' : ''}">
        <td><span class="rd-ft-ic">${iconHtml(icon)}</span>${escapeHtml(e.name)}</td>
        <td class="rd-ft-col-size">${size}</td><td class="rd-ft-col-mod">${mod}</td></tr>`;
    });
    this.el.localBody.innerHTML = rows.join('');
    this.updateLocalEmpty();
    this.renderLocalFoot();
  }

  private renderLocalFoot(): void {
    const selSize = [...this.localSel].reduce((s, i) => s + (this.localEntries[i]?.size ?? 0), 0);
    this.el.localFoot.textContent = tl('n_of_m_selected', { n: this.localSel.size, m: this.localEntries.length }) +
      (selSize > 0 ? ` · ${formatBytes(selSize)}` : '');
  }

  private updateLocalEmpty(): void {
    const empty = this.el.localEmpty;
    if (this.localEntries.length > 0) {
      empty.hidden = true;
      return;
    }
    empty.hidden = false;
    if (this.fsMode) {
      empty.innerHTML = this.rootHandle
        ? htl('empty_folder')
        : `<div class="rd-ft-cta">${iconHtml('folderOpen')}<p>${htl('open_local_folder_or_use')}
           <b>${htl('send_files')}</b> ${htl('above_or_drag_files_onto')}</p>
           <button type="button" class="rd-ft-cta-btn" id="rd-ft-cta-open">${htl('open_folder')}</button></div>`;
      empty.querySelector('#rd-ft-cta-open')?.addEventListener('click', () => void this.openLocalFolder());
    } else {
      empty.innerHTML = `<div class="rd-ft-cta">${iconHtml('folderOpen')}<p>${htl('drop_files_here_or_add')}<br>
        ${htl('received_files_saved_to_downloads')}</p>
        <button type="button" class="rd-ft-cta-btn" id="rd-ft-cta-add">${htl('add_files')}</button></div>`;
      empty.querySelector('#rd-ft-cta-add')?.addEventListener('click', () => this.pickStagedFiles());
    }
  }

  // --- transfers: download ---------------------------------------------------

  private startDownloads(): void {
    const entries = [...this.remoteSel].map((i) => this.remoteEntries[i]).filter((e): e is FtEntry => !!e);
    void this.startDownloadOf(entries);
  }

  private async startDownloadOf(entries: FtEntry[]): Promise<void> {
    const ctx = this.remoteContext();
    if (!ctx || !entries.length || entries.some((e) => !validLeaf(e.name) || e.kind === 'drive')) return;
    let destDir = this.fsMode ? this.localCwd() ?? null : null;
    const writable = destDir && await this.ensureWritable(destDir);
    if (!this.stillCurrent(ctx)) return;
    if (destDir && !writable) {
      destDir = null;
      this.log(tl('chrome_refused_write_access_this'));
      this.opts.toast(tl('saving_your_downloads_folder_folder'));
    } else if (this.fsMode && !destDir) {
      this.log(tl('no_local_folder_open_received'));
    }
    for (const entry of entries) {
      const id = this.nextId++;
      const job: Job = {
        id,
        kind: 'download',
        label: entry.name,
        directory: isDirKind(entry.kind),
        sourceSep: ctx.sep,
        nextFile: 0,
        skippedBytes: 0,
        skippedCount: 0,
        status: 'starting',
        totalSize: isDirKind(entry.kind) ? 0 : entry.size,
        doneBytes: 0,
        fileCount: isDirKind(entry.kind) ? 0 : 1,
        currentFile: entry.name,
        policy: null,
        startMs: nowMs(),
        lastBytes: 0,
        lastSampleMs: nowMs(),
        speedBps: 0,
        destDir,
        curFileNum: -1,
        memBuf: [],
        writeChain: Promise.resolve(),
      };
      this.jobs.unshift(job);
      this.post({
        c: 'ftSend',
        id,
        path: joinRemote(ctx.path, entry.name, ctx.sep),
        // Old peers ignore field 6 but still honor the hidden-file flag.
        includeHidden: this.showHidden || (!!job.directory && this.peerSkipsUnreadable),
        skipUnreadable: !!job.directory,
        fileNum: 0,
      });
      this.log(tl('receiving_file', { name: entry.name }));
      if (!destDir && entry.size > MEM_DOWNLOAD_WARN) {
        this.log(tl('buffered_warning', { name: entry.name, size: formatBytes(entry.size) }));
      }
    }
    this.renderJobs();
  }

  // The peer announces each file with a digest and waits for our confirm.
  private async onFtDigest(ev: Extract<SessionEvent, { t: 'ftDigest' }>): Promise<void> {
    const job = this.jobById(ev.id);
    if (!job || this.jobStopped(job)) return;
    if (job.kind === 'upload') {
      // Upload: the target exists on the remote side — our call.
      if (ev.fileNum !== job.activeFileNum || !job.confirmWaiter || job.resolvingConflict) return;
      job.resolvingConflict = true;
      const decision = await this.resolveConflict(job, this.uploadFileName(job, ev.fileNum), ev);
      job.resolvingConflict = false;
      if (this.jobStopped(job) || ev.fileNum !== job.activeFileNum) return;
      if (decision === 'cancel') {
        this.cancelJob(job);
        return;
      }
      const skip = decision === 'skip';
      job.confirmWaiter?.({ skip, offsetBytes: 0 });
      this.post({ c: 'ftConfirm', id: job.id, fileNum: ev.fileNum, skip, offsetBlk: 0 });
      return;
    }
    this.queueDownload(job, async () => {
      const file = this.expectedFile(job, ev.fileNum);
      if (job.curFileNum === ev.fileNum || job.localTarget) throw new Error(tl('invalid_file_list'));
      job.currentFile = file.name;
      const decision = await this.resolveDownloadConflict(job, ev);
      if (this.jobStopped(job)) return;
      if (decision === 'skip') this.skipDownload(job, file, ev.fileNum);
      this.post({ c: 'ftConfirm', id: job.id, fileNum: ev.fileNum, skip: decision === 'skip', offsetBlk: 0 });
      this.renderJobs();
    });
  }

  private reserveTargets(job: Job, files: FtEntry[]): boolean {
    const targets = new Set<string>();
    for (const file of files) {
      const path = job.destDir ? file.name : file.name.replaceAll('/', '_');
      const key = path.normalize('NFC').toLowerCase();
      if (targets.has(key)) return false;
      targets.add(key);
    }

    for (const other of this.jobs) {
      const reserved = other.targets;
      if (!reserved || !!job.destDir !== !!other.destDir) continue;
      const dir = job.destDir;
      const previous = other.destDir;
      if (!dir || !previous || dir === previous) {
        for (const path of targets) if (reserved.has(path)) return false;
        continue;
      }
      // Reopening a folder can give us a different handle for the same tree.
      // Queue the comparison ahead of digest replies and the first write.
      this.queueDownload(job, async () => {
        const below = await previous.resolve(dir);
        const above = below ? null : await dir.resolve(previous);
        if (!below && !above) return;
        const prefix = (below ?? above)!.join('/').normalize('NFC').toLowerCase();
        const parent = below ? reserved : targets;
        const child = below ? targets : reserved;
        for (const path of child) {
          if (parent.has(prefix ? prefix + '/' + path : path)) throw new Error(tl('download_target_busy'));
        }
      });
    }
    job.targets = targets;
    return true;
  }

  private async localTarget(job: Job, create = false): Promise<LocalTarget | undefined> {
    let dir = job.destDir;
    if (!dir) return;
    const parts = job.currentFile.split('/');
    let handle: FileSystemFileHandle;
    try {
      for (const part of parts.slice(0, -1)) {
        dir = await dir.getDirectoryHandle(part, { create });
        if (this.jobStopped(job)) throw new Error(tl('cancelled'));
      }
      handle = await dir.getFileHandle(parts[parts.length - 1]!, { create });
    } catch (e) {
      if (!create && (e as Error).name === 'NotFoundError') return;
      throw e;
    }
    const { size, lastModified } = await handle.getFile();
    return { handle, size, lastModified };
  }

  private async resolveDownloadConflict(job: Job, info: ConflictInfo): Promise<ConflictDecision['action']> {
    const target = await this.localTarget(job);
    if (this.jobStopped(job)) return 'cancel';
    if (!target) return 'overwrite';
    // A peer may already be streaming while we wait for the user's decision.
    if (!job.policy || job.policy === 'ask') {
      if (this.conflictBacklogExceeded(job)) return 'cancel';
      job.resolvingConflict = true;
    }
    const decision = await this.resolveConflict(job, job.currentFile, info);
    job.resolvingConflict = false;
    if (decision === 'cancel') this.cancelJob(job);
    if (decision === 'overwrite') job.localTarget = target;
    return decision;
  }

  private conflictBacklogExceeded(job: Job): boolean {
    if ((job.queuedBytes ?? 0) <= MAX_CONFLICT_BACKLOG) return false;
    this.failDownload(job, new Error(tl('download_conflict_limit')));
    return true;
  }

  private async checkLocalTarget(job: Job): Promise<void> {
    const expected = job.localTarget;
    const current = await this.localTarget(job);
    if (!expected || !current || current.size !== expected.size || current.lastModified !== expected.lastModified
      || (typeof expected.handle.isSameEntry === 'function' && !await expected.handle.isSameEntry(current.handle))) {
      throw new Error(tl('download_target_changed'));
    }
  }

  private onUnreadable(id: number, fileNum: number): void {
    const job = this.jobById(id);
    if (!job || this.jobStopped(job)) return;
    if (job.kind !== 'download' || !job.directory) {
      this.failTransfer(job, fileNum, tl('invalid_file_list'));
      return;
    }
    this.queueDownload(job, async () => {
      const file = this.expectedFile(job, fileNum);
      if (job.curFileNum !== -1 || job.writable) throw new Error(tl('invalid_file_list'));
      job.localTarget = undefined;
      (job.unreadable ??= []).push(file.name);
      this.skipDownload(job, file, fileNum, true);
    });
  }

  private skipDownload(job: Job, file: FtEntry, fileNum: number, unreadable = false): void {
    job.skippedBytes = (job.skippedBytes ?? 0) + file.size;
    job.skippedCount = (job.skippedCount ?? 0) + 1;
    job.nextFile = fileNum + 1;
    job.curFileNum = -1;
    this.log(unreadable ? tl('skipping_unreadable', { name: file.name }) : tl('skipped_exists', { name: file.name }));
  }

  private expectedFile(job: Job, num: number): FtEntry {
    const file = job.remoteFiles?.[num];
    if (!file || num !== job.nextFile) throw new Error(tl('invalid_file_list'));
    return file;
  }

  private queueDownload(job: Job, run: () => Promise<void>): void {
    if (this.jobStopped(job)) return;
    job.writeChain = (job.writeChain ?? Promise.resolve()).then(async () => {
      if (!this.jobStopped(job)) await run();
    }).catch((e) => this.failDownload(job, e));
  }

  private failDownload(job: Job, e: unknown): void {
    if (this.jobStopped(job)) return;
    job.status = 'error';
    job.error = tl('file_write_failed', { message: e instanceof Error ? e.message : String(e) });
    this.abortTransfer(job);
    this.post({ c: 'ftCancel', id: job.id });
    this.log(tl('receive_failed', { label: job.label, error: job.error }));
    this.renderJobs();
  }

  private abortTransfer(job: Job): void {
    job.confirmWaiter?.('cancelled');
    job.sentWaiter?.(0);
    job.confirmWaiter = undefined;
    job.sentWaiter = undefined;
    job.activeFileNum = undefined;
    this.conflicts = this.conflicts.filter((item) => {
      if (item.jobId !== job.id) return true;
      item.resolve({ action: 'cancel', applyAll: false });
      return false;
    });
    if (this.openConflict?.jobId === job.id) this.openConflict.cancel();
    // Opening a stream can finish after cancellation. Abort it in the same
    // queue, after that operation and before any new job can consume it.
    if (job.kind === 'download') {
      job.writeChain = (job.writeChain ?? Promise.resolve())
        .then(() => this.closeJobFile(job, false))
        .finally(() => {
          job.queuedBytes = 0;
          job.targets = undefined;
        });
    }
  }

  private onFtBlock(ev: Extract<SessionEvent, { t: 'ftBlock' }>): void {
    const job = this.jobById(ev.id);
    if (!job || job.kind !== 'download' || this.jobStopped(job)) return;
    // Charge at least one standard block to bound tiny queued messages too.
    const charge = job.destDir ? Math.max(FT_BLOCK_SIZE, ev.data.buffer.byteLength) : 0;
    if (charge) {
      job.queuedBytes = (job.queuedBytes ?? 0) + charge;
      if (job.resolvingConflict && this.conflictBacklogExceeded(job)) return;
    }
    this.queueDownload(job, async () => {
      const file = this.expectedFile(job, ev.fileNum);
      if (job.curFileNum !== ev.fileNum) {
        job.curFileNum = ev.fileNum;
        job.currentFile = file.name;
        job.fileBytes = 0;
        if (job.destDir) {
          job.writable = await this.createLocalWritable(job, file);
          if (this.jobStopped(job)) return;
        } else {
          job.memBuf = [];
        }
      }
      if (charge) job.queuedBytes! -= charge;
      // A conflict discovered after confirmation (or without a digest) must
      // drain through EOF locally. A second wire confirmation would be stale.
      if (job.destDir && !job.writable) {
        if (!ev.data.length) this.skipDownload(job, file, ev.fileNum);
        return;
      }
      const size = (job.fileBytes ?? 0) + ev.data.length;
      if (ev.data.length === 0) {
        if (size < file.size) throw new Error(tl('incomplete_download'));
        await this.closeJobFile(job, true);
        if (this.jobStopped(job)) return;
        job.curFileNum = -1;
        job.nextFile = ev.fileNum + 1;
        return;
      }
      if (job.writable) await job.writable.write(ev.data as Uint8Array<ArrayBuffer>);
      else job.memBuf?.push(ev.data);
      if (this.jobStopped(job)) return;
      // Native senders read to EOF. Logs can grow after the initial listing.
      if (size > file.size) {
        job.totalSize += size - file.size;
        file.size = size;
      }
      job.fileBytes = size;
      job.doneBytes += ev.data.length;
    });
  }

  private async createLocalWritable(job: Job, file: FtEntry): Promise<FileSystemWritableFileStream | undefined> {
    if (!job.localTarget) {
      const decision = await this.resolveDownloadConflict(job, { fileSize: file.size, lastModifiedSec: file.modifiedSec });
      if (decision !== 'overwrite' || this.jobStopped(job)) return;
    }
    if (!job.localTarget) {
      // create:true may also return a file that appeared since the lookup.
      const created = await this.localTarget(job, true);
      if (!created || created.size !== 0) throw new Error(tl('download_target_changed'));
      job.localTarget = created;
    }
    await this.checkLocalTarget(job);
    if (this.jobStopped(job)) return;
    const options = { keepExistingData: false, mode: 'exclusive' as const };
    return job.localTarget.handle.createWritable(options);
  }

  // Finalize the file currently streaming into `job` (if any).
  private async closeJobFile(job: Job, commit: boolean): Promise<void> {
    const w = job.writable;
    if (w) {
      if (commit) {
        await this.checkLocalTarget(job);
        if (this.jobStopped(job)) return;
        await w.close();
      } else {
        try {
          await w.abort();
        } catch (e) {
          this.log(tl('file_write_failed', { message: String(e) }));
        }
      }
      job.writable = undefined;
    }
    job.localTarget = undefined;
    if (!job.destDir && commit && job.memBuf && job.curFileNum !== undefined && job.curFileNum >= 0) {
      const file = this.expectedFile(job, job.curFileNum);
      this.saveBlobToDownloads(file.name.split('/').join('_'), job.memBuf);
    }
    job.memBuf = [];
  }

  private saveBlobToDownloads(name: string, chunks: Uint8Array[]): void {
    const blob = new Blob(chunks as BlobPart[]);
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 30_000);
  }

  private onFtDone(id: number, _fileNum: number): void {
    const opInfo = this.ops.get(id);
    if (opInfo) {
      this.ops.delete(id);
      this.log(tl('op_done', { desc: opInfo.desc }));
      if (opInfo.refresh && !this.remoteLoading) this.readRemote(this.remotePathValue);
      return;
    }
    const job = this.jobById(id);
    if (!job) return;
    if (job.kind === 'download') {
      this.queueDownload(job, async () => {
        if (!job.remoteFiles || job.nextFile !== job.fileCount || job.curFileNum !== -1
          || job.doneBytes + (job.skippedBytes ?? 0) !== job.totalSize) {
          throw new Error(tl('incomplete_download'));
        }
        job.status = job.unreadable?.length ? 'partial' : 'done';
        job.targets = undefined;
        if (job.skippedCount) {
          this.log(this.completionText(job));
          this.opts.toast(this.completionText(job));
        } else {
          this.log(tl('received_file', { label: job.label, size: formatBytes(job.doneBytes) }));
          this.opts.toast(tl('received_label', { label: job.label }));
        }
        if (this.fsMode) void this.refreshLocal();
        this.renderJobs();
      });
    } else if (!this.jobStopped(job)) {
      if (!job.uploadDoneSent || job.activeFileNum !== undefined) {
        this.onFtError(id, this.activeUploadIndex(job), tl('incomplete_upload'));
        this.post({ c: 'ftCancel', id });
        return;
      }
      this.finishUpload(job);
    }
  }

  private finishUpload(job: Job): void {
    if (job.unreadable?.length || job.skippedCount) {
      job.status = job.unreadable?.length || job.skippedCount < job.fileCount ? 'partial' : 'done';
      const summary = this.completionText(job);
      this.log(summary);
      this.opts.toast(summary);
    } else {
      job.status = 'done';
      this.log(tl('sent_file', { label: job.label, size: formatBytes(job.doneBytes) }));
      this.opts.toast(tl('sent_label', { label: job.label }));
    }
    if (job.skippedCount < job.fileCount && !this.remoteLoading) this.readRemote(this.remotePathValue);
    this.renderJobs();
  }

  private onFtError(id: number, fileNum: number, error: string): void {
    if (id === 0) {
      if (!this.finishDirectoryRead()) return;
      this.el.remotePath.value = this.remotePathValue;
      this.updateButtons();
      this.opts.toast(tl('folder_read_failed', { message: error }));
      return;
    }
    const opInfo = this.ops.get(id);
    if (opInfo) {
      this.ops.delete(id);
      this.log(tl('op_failed_dash', { desc: opInfo.desc, error }));
      this.opts.toast(tl('op_failed', { desc: opInfo.desc, error }));
      if (opInfo.refresh && !this.remoteLoading) this.readRemote(this.remotePathValue);
      return;
    }
    const job = this.jobById(id);
    if (!job || this.jobStopped(job)) return;
    // "skipped" for a single-file job is the peer acknowledging our skip.
    if (/^skipped$/i.test(error) && job.kind === 'download' && !job.unreadable?.length
      && job.fileCount === 1 && job.skippedCount === 1) {
      this.onFtDone(id, fileNum);
      return;
    }
    if (/^skipped$/i.test(error) && job.kind === 'upload' && job.fileCount === 1
      && (job.skippedCount === 1 || (!!job.confirmWaiter && !job.resolvingConflict && job.doneBytes === 0 && !job.resumedBytes))) {
      this.abortTransfer(job);
      // Some peers acknowledge the skip with an error instead of Done.
      job.skippedCount = 1;
      job.skippedBytes = job.totalSize;
      this.finishUpload(job);
      return;
    }
    this.failTransfer(job, fileNum, error);
  }

  private failTransfer(job: Job, fileNum: number, error: string): void {
    job.status = 'error';
    job.error = error;
    this.abortTransfer(job);
    this.log(fileNum >= 0
      ? tl('transfer_failed_file', { label: job.label, number: fileNum + 1, error })
      : tl('transfer_failed', { label: job.label, error }));
    this.renderJobs();
  }

  // --- transfers: upload -----------------------------------------------------

  private async startUpload(): Promise<void> {
    const ctx = this.remoteContext();
    if (!ctx) return;
    const files: UploadFile[] = [];
    const unreadable: string[] = [];
    const selected = [...this.localSel].map((i) => this.localEntries[i]).filter((e): e is LocalEntry => !!e);
    for (const entry of selected) {
      if (entry.file) {
        files.push({ rel: entry.name, file: entry.file });
      } else if (entry.kind === 'dir' && entry.handle) {
        await this.collectDir(entry.handle as FileSystemDirectoryHandle, entry.name, files, unreadable);
      } else if (entry.handle) {
        await this.collectFile(entry.handle as FileSystemFileHandle, entry.name, files, unreadable);
      } else {
        unreadable.push(entry.name);
      }
    }
    await this.uploadFiles(files, ctx, unreadable);
  }

  private async collectFile(handle: FileSystemFileHandle, rel: string, out: UploadFile[], unreadable: string[]): Promise<void> {
    try {
      out.push({ rel, file: await handle.getFile() });
    } catch {
      unreadable.push(rel);
    }
  }

  private async collectDir(dir: FileSystemDirectoryHandle, prefix: string, out: UploadFile[], unreadable: string[]): Promise<void> {
    try {
      for await (const handle of dir.values()) {
        if (!this.showHidden && handle.name.startsWith('.')) continue;
        const rel = `${prefix}/${handle.name}`;
        if (handle.kind === 'directory') {
          await this.collectDir(handle as FileSystemDirectoryHandle, rel, out, unreadable);
        } else {
          await this.collectFile(handle as FileSystemFileHandle, rel, out, unreadable);
        }
      }
    } catch {
      // Enumeration can fail after yielding some children. Keep those files.
      unreadable.push(`${prefix}/`);
    }
  }

  private async uploadFiles(files: UploadFile[], ctx = this.remoteContext(), unreadable: string[] = []): Promise<void> {
    const count = files.length + unreadable.length;
    if (!ctx || !count || !this.stillCurrent(ctx)) return;
    const id = this.nextId++;
    const totalSize = files.reduce((s, f) => s + f.file.size, 0);
    const label = count === 1 ? files[0]?.rel ?? unreadable[0]! : tn('n_files', count);
    const job: Job = {
      id,
      kind: 'upload',
      uploadDoneSent: false,
      label,
      status: 'running',
      totalSize,
      doneBytes: 0,
      skippedBytes: 0,
      skippedCount: 0,
      fileCount: files.length,
      currentFile: files[0]?.rel ?? '',
      policy: null,
      startMs: nowMs(),
      lastBytes: 0,
      lastSampleMs: nowMs(),
      speedBps: 0,
      files,
      unreadable,
    };
    this.jobs.unshift(job);
    for (const name of unreadable) this.log(tl('skipping_unreadable', { name }));
    if (!files.length) {
      job.status = 'error';
      job.error = tl('upload_none_readable', { count });
      const summary = tl('send_failed', { label, error: job.error });
      this.log(summary);
      this.opts.toast(summary);
      this.renderJobs();
      return;
    }
    this.renderJobs();
    this.log(tl('sending_to', { label, path: ctx.path }));

    this.post({
      c: 'ftReceive',
      id,
      path: ctx.path,
      files: files.map((f) => ({
        name: f.rel,
        size: f.file.size,
        modifiedSec: Math.floor(f.file.lastModified / 1000),
      })),
      totalSize,
      fileNum: 0,
    });

    try {
      for (let i = 0; i < files.length; i++) {
        if (this.jobStopped(job)) return;
        const { rel, file } = files[i]!;
        job.activeFileNum = i;
        job.currentFile = rel;
        this.renderJobs();
        // Wait for the go-ahead: either the peer's direct send_confirm (target
        // absent) or our own decision after its digest (handled in onFtDigest,
        // which resolves this same waiter).
        const confirm = await new Promise<{ skip: boolean; offsetBytes: number } | 'cancelled'>((resolve) => {
          job.confirmWaiter = (answer) => {
            // A peer error can arrive before the await resumes. Close the
            // decision window and record a confirmed skip in the same turn.
            job.confirmWaiter = undefined;
            if (answer !== 'cancelled' && answer.skip) {
              job.skippedBytes += file.size;
              job.skippedCount += 1;
            }
            resolve(answer);
          };
          this.post({
            c: 'ftDigest',
            id,
            fileNum: i,
            fileSize: file.size,
            lastModifiedSec: Math.floor(file.lastModified / 1000),
          });
        });
        if (confirm === 'cancelled' || this.jobStopped(job)) return;
        if (confirm.skip) {
          this.log(tl('skipped_exists_remote', { name: rel }));
          continue;
        }
        let offset = confirm.offsetBytes;
        // The prefix already on the peer counts toward progress, never send speed or sent bytes.
        if (offset) job.resumedBytes = (job.resumedBytes ?? 0) + Math.min(offset, file.size);
        while (offset < file.size) {
          if (this.jobStopped(job)) return;
          const end = Math.min(offset + FT_BLOCK_SIZE, file.size);
          const buf = new Uint8Array(await file.slice(offset, end).arrayBuffer());
          if (this.jobStopped(job)) return;
          if (buf.byteLength === 0 || buf.byteLength !== end - offset) throw new Error(tl('incomplete_upload'));
          // The worker acks once its send queue is short: that clocks the upload.
          await new Promise<number>((resolve) => {
            job.sentWaiter = resolve;
            this.post({ c: 'ftBlock', id, fileNum: i, data: buf, blkId: 0 }, [buf.buffer]);
          });
          job.sentWaiter = undefined;
          if (this.jobStopped(job)) return;
          job.doneBytes += end - offset;
          offset = end;
        }
        // Empty block = end-of-file marker.
        this.post({ c: 'ftBlock', id, fileNum: i, data: new Uint8Array(0), blkId: 0 });
      }
      if (this.jobStopped(job)) return;
      job.activeFileNum = undefined;
      this.post({ c: 'ftDone', id, fileNum: files.length });
      job.uploadDoneSent = true;
      // Completion is reported when the peer echoes done (onFtDone).
    } catch (e) {
      if (!this.jobStopped(job)) {
        const fileNum = this.activeUploadIndex(job);
        const error = (e as Error | null)?.message ?? 'read failed';
        this.failTransfer(job, fileNum, error);
        this.post({ c: 'ftError', id, fileNum, error });
      }
    }
  }

  private activeUploadIndex(job: Job): number {
    const index = job.activeFileNum ?? -1;
    return Number.isInteger(index) && index >= 0 && index < job.fileCount ? index : -1;
  }

  private uploadFileName(job: Job, fileNum: number): string {
    return job.files?.[fileNum]?.rel ?? job.label;
  }

  private jobStopped(job: Job): boolean {
    return job.status === 'done' || job.status === 'partial' || job.status === 'cancelled' || job.status === 'error' || this.state !== 'streaming';
  }

  // --- conflicts -------------------------------------------------------------

  private async resolveConflict(
    job: Job,
    name: string,
    ev: ConflictInfo,
  ): Promise<'overwrite' | 'skip' | 'cancel'> {
    if (job.policy === 'overwrite') return 'overwrite';
    if (job.policy === 'skip') return 'skip';
    const detail =
      `${ev.fileSize ? formatBytes(ev.fileSize) : '—'} · ${tl('modified_lower')} ` +
      (ev.lastModifiedSec ? new Date(ev.lastModifiedSec * 1000).toLocaleString(pageLang()) : '—') +
      ' ' + (job.kind === 'upload' ? tl('on_remote') : tl('incoming'));
    const decision = await new Promise<ConflictDecision>((resolve) => {
      this.conflicts.push({ jobId: job.id, name, detail, resolve });
      this.pumpConflicts();
    });
    if (decision.applyAll && decision.action !== 'cancel') job.policy = decision.action;
    return decision.action;
  }

  private pumpConflicts(): void {
    if (this.conflictOpen) return;
    const next = this.conflicts.shift();
    if (!next) return;
    this.conflictOpen = true;
    const d = this.el.dialog;
    d.hidden = false;
    d.innerHTML = `
      <div class="rd-ft-dlg">
        <h3>${htl('file_already_exists')}</h3>
        <p class="rd-ft-dlg-file">${iconHtml('file')}<span>${escapeHtml(next.name)}</span></p>
        <p class="rd-ft-dlg-detail">${escapeHtml(next.detail)}</p>
        <label class="rd-save rd-ft-dlg-all"><input type="checkbox" id="rd-ft-dlg-applyall"><span>${htl('apply_all_files_in_this')}</span></label>
        <div class="rd-ft-dlg-btns">
          <button type="button" class="rd-ft-dlg-btn rd-ft-dlg-primary" data-act="overwrite">${htl('overwrite')}</button>
          <button type="button" class="rd-ft-dlg-btn" data-act="skip">${htl('skip')}</button>
          <button type="button" class="rd-ft-dlg-btn rd-ft-dlg-danger" data-act="cancel">${htl('cancel_transfer')}</button>
        </div>
      </div>`;
    let answered = false;
    const finish = (action: ConflictDecision['action']): void => {
      if (answered) return;
      answered = true;
      const applyAll = (d.querySelector('#rd-ft-dlg-applyall') as HTMLInputElement | null)?.checked ?? false;
      d.hidden = true;
      d.innerHTML = '';
      this.conflictOpen = false;
      this.openConflict = undefined;
      next.resolve({ action, applyAll });
      this.pumpConflicts();
    };
    this.openConflict = { jobId: next.jobId, cancel: () => finish('cancel') };
    d.querySelectorAll<HTMLButtonElement>('[data-act]').forEach((b) =>
      b.addEventListener('click', () => finish(b.dataset.act as ConflictDecision['action'])),
    );
  }

  // --- small dialogs ---------------------------------------------------------

  private claimDialog(cb: (ok: boolean) => void): ((ok: boolean) => void) | undefined {
    if (this.conflictOpen) return;
    this.conflictOpen = true;
    const finish = (ok: boolean): void => {
      if (this.finishDialog !== finish) return;
      this.finishDialog = undefined;
      this.el.dialog.hidden = true;
      this.el.dialog.innerHTML = '';
      this.conflictOpen = false;
      try {
        cb(ok);
      } finally {
        this.pumpConflicts();
      }
    };
    this.finishDialog = finish;
    return finish;
  }

  private promptDialog(title: string, placeholder: string, initial: string, cb: (v: string | null) => void): void {
    const finish = this.claimDialog((ok) => cb(ok ? input.value.trim() : null));
    if (!finish) return;
    const d = this.el.dialog;
    d.hidden = false;
    d.innerHTML = `
      <div class="rd-ft-dlg">
        <h3>${escapeHtml(title)}</h3>
        <input type="text" class="rd-ft-dlg-input" id="rd-ft-dlg-input" placeholder="${escapeHtml(placeholder)}"
               value="${escapeHtml(initial)}" spellcheck="false" autocomplete="off">
        <div class="rd-ft-dlg-btns">
          <button type="button" class="rd-ft-dlg-btn rd-ft-dlg-primary" data-act="ok">${htl('ok')}</button>
          <button type="button" class="rd-ft-dlg-btn" data-act="no">${htl('cancel')}</button>
        </div>
      </div>`;
    const input = q<HTMLInputElement>(d, '#rd-ft-dlg-input');
    input.focus();
    input.select();
    d.querySelector('[data-act="ok"]')!.addEventListener('click', () => finish(true));
    d.querySelector('[data-act="no"]')!.addEventListener('click', () => finish(false));
    input.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') finish(true);
      if (e.key === 'Escape') finish(false);
    });
  }

  private confirmDialog(text: string, cb: () => void): void {
    const finish = this.claimDialog((ok) => { if (ok) cb(); });
    if (!finish) return;
    const d = this.el.dialog;
    d.hidden = false;
    d.innerHTML = `
      <div class="rd-ft-dlg">
        <h3>${htl('are_you_sure')}</h3>
        <p class="rd-ft-dlg-detail">${escapeHtml(text)}</p>
        <div class="rd-ft-dlg-btns">
          <button type="button" class="rd-ft-dlg-btn rd-ft-dlg-danger" data-act="ok">${htl('delete')}</button>
          <button type="button" class="rd-ft-dlg-btn" data-act="no">${htl('cancel')}</button>
        </div>
      </div>`;
    d.querySelector('[data-act="ok"]')!.addEventListener('click', () => finish(true));
    d.querySelector('[data-act="no"]')!.addEventListener('click', () => finish(false));
  }

  // --- job list / log --------------------------------------------------------

  private jobById(id: number): Job | undefined {
    return this.jobs.find((j) => j.id === id);
  }

  private completionText(job: Job): string {
    const size = formatBytes(job.doneBytes);
    const count = job.skippedCount;
    const skipped = formatBytes(job.skippedBytes);
    if (count && job.kind === 'upload') {
      const summary = count === job.fileCount
        ? tn('upload_skipped_all', count, { skipped })
        : tl('upload_skipped_some', { size, count, skipped });
      const unreadable = job.unreadable?.length;
      return unreadable ? tl('upload_with_unreadable', { summary, count: unreadable }) : summary;
    }
    if (job.unreadable?.length) return tl('upload_partial', { count: job.kind === 'download' ? count : job.unreadable.length });
    return count ? tl('completed_skipped', { size, count, skipped }) : tl('completed_size', { size });
  }

  private cancelJob(job: Job): void {
    if (this.jobStopped(job)) return;
    job.status = 'cancelled';
    this.post({ c: 'ftCancel', id: job.id });
    this.abortTransfer(job);
    this.log(tl('transfer_cancelled', { label: job.label }));
    this.renderJobs();
  }

  private tickJobs(): void {
    let active = false;
    const t = nowMs();
    for (const job of this.jobs) {
      if (job.status !== 'running' && job.status !== 'starting') continue;
      active = true;
      const dt = t - job.lastSampleMs;
      if (dt >= 900) {
        const inst = ((job.doneBytes - job.lastBytes) / dt) * 1000;
        job.speedBps = job.speedBps === 0 ? inst : job.speedBps * 0.5 + inst * 0.5;
        job.lastBytes = job.doneBytes;
        job.lastSampleMs = t;
      }
    }
    if (active) this.renderJobs();
  }

  private renderJobs(): void {
    const wrap = this.el.jobsWrap;
    if (!this.jobs.length) {
      wrap.innerHTML = '<div class="rd-ft-none">' + htl('no_transfers_yet') + '</div>';
      return;
    }
    wrap.innerHTML = this.jobs
      .map((j) => {
        const finished = j.status === 'done' || j.status === 'partial';
        const processed = j.doneBytes + j.skippedBytes + (j.resumedBytes ?? 0);
        const pct = j.totalSize > 0 ? Math.min(100, Math.round((processed / j.totalSize) * 100)) : finished ? 100 : 0;
        const dirIcon = j.kind === 'download' ? iconHtml('sendLeft') : iconHtml('sendRight');
        const status =
          j.status === 'running' || j.status === 'starting'
            ? tl('bytes_of', { done: formatBytes(j.doneBytes), total: j.totalSize ? formatBytes(j.totalSize) : '?' }) +
              (j.speedBps > 0 ? ` · ${formatBytes(j.speedBps)}/s` : '')
            : finished
              ? this.completionText(j)
              : j.status === 'cancelled'
                ? tl('cancelled')
                : tl('failed_error', { error: j.error ?? tl('unknown_error') });
        const cancellable = j.status === 'running' || j.status === 'starting';
        const details = !cancellable && j.unreadable?.length
          ? `<details class="rd-ft-skips"><summary>${htl('upload_skipped_paths', { count: j.unreadable.length })}</summary>
               <ul>${j.unreadable.map((name) => `<li>${escapeHtml(name)}</li>`).join('')}</ul></details>`
          : '';
        return `<div class="rd-ft-job rd-ft-job-${j.status}">
          <span class="rd-ft-job-dir">${dirIcon}</span>
          <div class="rd-ft-job-main">
            <div class="rd-ft-job-top"><span class="rd-ft-job-name">${escapeHtml(j.label)}</span>
              <span class="rd-ft-job-status">${escapeHtml(status)}</span></div>
            <div class="rd-ft-bar"><div class="rd-ft-bar-fill" style="width:${pct}%"></div></div>
            ${details}
          </div>
          ${cancellable ? `<button type="button" class="rd-btn rd-ft-job-cancel" data-job="${j.id}" title="${htl('cancel')}">${iconHtml('close')}</button>` : ''}
        </div>`;
      })
      .join('');
    wrap.querySelectorAll<HTMLButtonElement>('[data-job]').forEach((b) =>
      b.addEventListener('click', () => {
        const job = this.jobById(Number(b.dataset.job));
        if (job) this.cancelJob(job);
      }),
    );
  }

  private log(message: string): void {
    const line = document.createElement('div');
    line.className = 'rd-ft-logline';
    const ts = new Date().toLocaleTimeString(pageLang());
    line.textContent = `${ts}  ${message}`;
    this.el.logWrap.appendChild(line);
    this.el.logWrap.scrollTop = this.el.logWrap.scrollHeight;
  }

  private updateButtons(): void {
    const connected = !!this.remoteContext();
    this.el.btnNew.disabled = this.el.btnPickSend.disabled = !connected;
    this.el.btnRename.disabled = !connected || this.remoteSel.size !== 1;
    this.el.btnDelete.disabled = !connected || this.remoteSel.size === 0;
    this.el.btnSend.disabled = !connected || this.localSel.size === 0;
    this.el.btnRecv.disabled = !connected || this.remoteSel.size === 0;
  }
}
