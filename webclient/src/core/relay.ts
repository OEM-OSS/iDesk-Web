import { ConnType, RendezvousMessage, RequestRelay } from '../gen/rendezvous';

/** The signal identifies a TCP endpoint. Never use it to build a socket URL. */
export function normalizeRelayServer(value: string): string | null {
  const address = value.trim().toLowerCase();
  const match = /^(\[[0-9a-f:.]+\]|[a-z0-9_.-]+)(?::([0-9]{1,5}))?$/.exec(address);
  // A bare IPv6 literal has no port. Explicit ports require brackets.
  let host = match?.[1];
  if (!host && /^[0-9a-f.]*:[0-9a-f:.]+$/.test(address)) host = `[${address}]`;
  if (!host) return null;
  if (host.startsWith('[')) {
    try {
      host = new URL(`http://${host}/`).hostname;
    } catch {
      return null;
    }
  } else {
    host = host.replace(/\.$/, '');
    if (!host || host.includes('..')) return null;
  }
  const port = Number(match?.[2] ?? 21117);
  return port > 0 && port <= 65535 ? `${host}:${port}` : null;
}

export function buildRequestRelay(o: {
  licenceKey: string;
  peerId: string;
  uuid: string;
  relayTicket?: string;
  connType?: ConnType;
}): Uint8Array {
  return RendezvousMessage.encode({
    union: {
      $case: 'request_relay',
      request_relay: RequestRelay.fromPartial({
        licence_key: o.licenceKey,
        id: o.peerId,
        uuid: o.uuid,
        relay_ticket: o.relayTicket ?? '',
        conn_type: o.connType ?? ConnType.DEFAULT_CONN,
      }),
    },
  }).finish();
}
