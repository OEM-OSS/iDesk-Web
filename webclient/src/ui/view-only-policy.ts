import type { UiCommand } from '../core/contracts';

export type RemoteInputChannel = 'pointer' | 'keyboard' | 'clipboard' | 'terminal' | 'files';

/**
 * View-only is a fail-closed boundary for every channel that can act on the
 * remote device. Read-only media and display controls do not use this policy.
 */
export function remoteInputAllowed(viewOnly: boolean, _channel: RemoteInputChannel): boolean {
  return !viewOnly;
}

const mutations = new Set<UiCommand['c']>([
  'restartRemoteDevice', 'requestElevation', 'privacyMode', 'blockInput',
  'lockAfterSessionEnd', 'displayResolution', 'virtualDisplay',
]);

export function remoteCommandAllowed(viewOnly: boolean, command: UiCommand): boolean {
  if (!viewOnly || !mutations.has(command.c)) return true;
  return (command.c === 'blockInput' || command.c === 'privacyMode' || command.c === 'lockAfterSessionEnd')
    && command.on === false;
}
