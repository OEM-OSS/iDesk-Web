import type { RelayCandidate, RelayRoute } from './contracts';
import { normalizeRelayServer } from './relay';

const UID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
export const SAMPLE_TTL = 300_000;

/** The only source of dial targets is the page's own backend. Fail closed on ambiguity. */
export function trustedMap(value: unknown, version: unknown): RelayCandidate[] {
  if (!Number.isSafeInteger(version) || Number(version) <= 0 || !Array.isArray(value)
    || value.length > 16) return [];
  const seen = new Set<string>();
  const result: RelayCandidate[] = [];
  for (const row of value) {
    if (!row || typeof row.uid !== 'string' || !UID.test(row.uid)
      || typeof row.relay_server !== 'string' || typeof row.ws_url !== 'string'
      || row.ws_url.length > 2048 || !/^wss:\/\//i.test(row.ws_url)) return [];
    const server = normalizeRelayServer(row.relay_server);
    if (!server || seen.has(server) || seen.has(row.uid)) return [];
    try {
      const url = new URL(row.ws_url);
      if (url.protocol !== 'wss:' || url.username || url.password || url.hash
        || /[\x00-\x20\\#]/.test(row.ws_url)) return [];
      if (/^(?:127\.|0\.0\.0\.0$|localhost\.?$|\[::(?:1|ffff:7f[0-9a-f]{2}:[0-9a-f]{1,4})?\]$)/i.test(url.hostname)) return [];
      if (seen.has(url.href)) return [];
      seen.add(url.href);
    } catch {
      return [];
    }
    seen.add(row.uid);
    seen.add(server);
    result.push({ uid: row.uid, relay_server: server, ws_url: row.ws_url });
  }
  return result;
}

export function mappedRelay(route: RelayRoute, address: string, uid?: string): RelayCandidate | undefined {
  const server = normalizeRelayServer(address);
  return trustedMap(route.relayCandidates, route.relayCandidateVersion).find(row =>
    row.relay_server === server && (!uid || uid === row.uid) && !route.excludedRelays?.includes(row.uid));
}

export function routeHints(route: RelayRoute): Uint8Array | undefined {
  const rows = trustedMap(route.relayCandidates, route.relayCandidateVersion);
  if (!rows.length) return undefined;
  const candidates = rows.map(row => row.uid);
  const elapsed = Math.max(0, Date.now() - (route.relaySamplesAt ?? Date.now()));
  const samples = (route.relaySamples ?? []).filter(([uid, , , age]) =>
    candidates.includes(uid) && age + elapsed < SAMPLE_TTL)
    .map(([uid, rtt, ok, age]) => [uid, rtt, ok, age + elapsed]);
  return new TextEncoder().encode(JSON.stringify({
    schema: 1, pool_version: route.relayCandidateVersion, candidates,
    samples, excluded_relays: route.excludedRelays ?? [],
  }));
}
