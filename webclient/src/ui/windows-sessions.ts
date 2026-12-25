import type { SessionEvent } from '../core/contracts';
import { tl } from '../i18n';

export type WindowsOffer = Extract<SessionEvent, { t: 'windowsSessions' }>;

// Use only the advertised SID for selection. Names and the optional English
// suffix come from the peer and must never be treated as markup or IDs.
export function showWindowsSessions(
  root: HTMLElement,
  offer: WindowsOffer,
  switchFailed: boolean,
  select: (sid: number) => void,
  cancel: () => void,
): () => void {
  const dialog = document.createElement('dialog');
  dialog.className = 'rd-card rd-win-sessions';
  dialog.setAttribute('aria-labelledby', 'rd-win-title');
  dialog.setAttribute('aria-describedby', 'rd-win-prompt');
  const title = document.createElement('h2');
  title.id = 'rd-win-title';
  title.textContent = tl('windows_sessions_title');
  const prompt = document.createElement('p');
  prompt.id = 'rd-win-prompt';
  prompt.textContent = tl(switchFailed ? 'windows_session_switch_failed' : 'windows_sessions_prompt');
  const form = document.createElement('form');
  const choices = document.createElement('div');
  choices.className = 'rd-win-choices';
  let selected: number | undefined;
  const connect = document.createElement('button');
  connect.type = 'submit';
  connect.textContent = tl('windows_session_connect');
  const back = document.createElement('button');
  back.type = 'button';
  back.textContent = tl('windows_session_cancel');
  back.onclick = cancel;
  let active: HTMLInputElement | undefined;
  for (const { name, sid } of offer.sessions) {
    const label = document.createElement('label');
    const input = document.createElement('input');
    input.type = 'radio';
    input.name = 'windows-session';
    input.value = String(sid);
    input.onchange = () => {
      if (input.checked) {
        selected = sid;
        connect.disabled = false;
      }
    };
    const current = sid === offer.currentSid;
    if (current) {
      input.checked = true;
      selected = sid;
      active = input;
    }
    const caption = document.createElement('bdi');
    caption.textContent = name.replace(/ \(running\)$/, '') || 'SID ' + sid;
    label.append(input, caption);
    if (current) {
      const badge = document.createElement('small');
      badge.textContent = tl('windows_session_running');
      label.append(badge);
    }
    choices.append(label);
  }
  connect.disabled = selected === undefined;
  const actions = document.createElement('div');
  actions.className = 'rd-win-actions';
  actions.append(back, connect);
  form.append(choices, actions);
  dialog.append(title, prompt, form);
  form.onsubmit = (event) => {
    event.preventDefault();
    if (selected !== undefined && !connect.disabled) {
      connect.disabled = true;
      select(selected);
    }
  };
  dialog.oncancel = (event) => {
    event.preventDefault();
    cancel();
  };
  root.append(dialog);
  dialog.showModal();
  (active ?? choices.querySelector('input'))?.focus();
  return () => {
    dialog.close();
    dialog.remove();
  };
}

// Do not rely on periodic FPS samples: a static screen may draw only once.
// Leave the toolbar accessible if capture is slow or a display needs switching.
export function watchFirstFrame(root: HTMLElement, refresh: () => void, disconnect: () => void): () => void {
  let notice: HTMLElement | undefined;
  const waiting = setTimeout(() => {
    notice = document.createElement('div');
    notice.className = 'rd-frame-wait';
    notice.setAttribute('role', 'status');
    notice.textContent = tl('waiting_first_frame');
    root.append(notice);
    refresh();
  }, 5_000);
  const timeout = setTimeout(() => {
    if (!notice) return;
    notice.textContent = tl('first_frame_timeout');
    const retry = document.createElement('button');
    retry.type = 'button';
    retry.textContent = tl('refresh_video');
    retry.onclick = refresh;
    const leave = document.createElement('button');
    leave.type = 'button';
    leave.textContent = tl('disconnect');
    leave.onclick = disconnect;
    notice.append(retry, leave);
  }, 15_000);
  return () => {
    clearTimeout(waiting);
    clearTimeout(timeout);
    notice?.remove();
  };
}
