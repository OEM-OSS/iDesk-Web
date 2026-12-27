import type { AddressBookSignIn } from '../core/contracts';

/** How long the console gets to answer before we sign in without it. */
const ADDRESS_BOOK_TIMEOUT_MS = 8000;

/** A path on the console's own origin: no scheme, no host, no `//`. */
const SAME_ORIGIN_PATH = /^\/(?!\/)[A-Za-z0-9._~\-/]*$/;

/** Ask only this console for the current challenge response. Never reuse the result. */
export async function fetchAddressBookProof(
  signIn: AddressBookSignIn,
  peerId: string,
  salt: string,
  challenge: string,
  fetchImpl: typeof fetch = fetch,
): Promise<string | null> {
  // The console hands the page this path; never send the session cookie,
  // CSRF token or salt anywhere else, whatever ends up in the config.
  if (!SAME_ORIGIN_PATH.test(signIn.url)) return null;

  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), ADDRESS_BOOK_TIMEOUT_MS);
  try {
    const res = await fetchImpl(signIn.url, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': signIn.csrfToken,
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify({ id: peerId, salt, challenge, ...(signIn.book ? { book: signIn.book } : {}) }),
      signal: ctrl.signal,
    });
    if (!res.ok) return null;
    const body = (await res.json()) as { proof?: unknown };
    return typeof body.proof === 'string' && /^[0-9a-f]{64}$/i.test(body.proof) ? body.proof.toLowerCase() : null;
  } catch {
    return null;
  } finally {
    clearTimeout(timer);
  }
}
