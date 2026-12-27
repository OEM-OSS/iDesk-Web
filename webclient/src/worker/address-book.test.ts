import { describe, expect, it, vi } from 'vitest';
import { fetchAddressBookProof } from './address-book';

const signIn = { url: '/webclient/address-book-password', csrfToken: 'csrf-token-value' };
const PROOF = 'AB'.repeat(32);

function respond(status: number, body: unknown): typeof fetch {
  return vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch;
}

describe('fetchAddressBookProof', () => {
  it('POSTs the device id and salt with the CSRF token, never in the URL', async () => {
    const fetchImpl = respond(200, { proof: PROOF });
    await expect(fetchAddressBookProof(signIn, '123456789', 'salt!', 'challenge', fetchImpl)).resolves.toBe(PROOF.toLowerCase());

    const [url, init] = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls[0]!;
    expect(url).toBe('/webclient/address-book-password');
    expect(init.method).toBe('POST');
    expect(init.credentials).toBe('same-origin');
    expect(init.cache).toBe('no-store');
    expect(init.headers['X-CSRF-TOKEN']).toBe('csrf-token-value');
    expect(JSON.parse(init.body)).toEqual({ id: '123456789', salt: 'salt!', challenge: 'challenge' });
  });

  it('only calls a path on the console itself', async () => {
    for (const url of ['https://evil.example/x', '//evil.example/x', 'javascript:alert(1)', 'webclient/x', '/a b']) {
      const fetchImpl = respond(200, { proof: PROOF });
      await expect(fetchAddressBookProof({ ...signIn, url }, '1', 's', 'c', fetchImpl)).resolves.toBeNull();
      expect(fetchImpl).not.toHaveBeenCalled();
    }
    const prefixed = respond(200, { proof: PROOF });
    await expect(fetchAddressBookProof({ ...signIn, url: '/console/webclient/address-book-password' }, '1', 's', 'c', prefixed)).resolves.toBe(PROOF.toLowerCase());
  });

  it('pins the selected book and rejects legacy reusable hashes', async () => {
    const fetchImpl = respond(200, { hash: PROOF });
    const api = { ...signIn, book: 'fleet' };
    await expect(fetchAddressBookProof(api, '1', 's', 'c', fetchImpl)).resolves.toBeNull();
    const [, init] = (fetchImpl as unknown as ReturnType<typeof vi.fn>).mock.calls[0]!;
    expect(JSON.parse(init.body)).toEqual({ id: '1', book: 'fleet', salt: 's', challenge: 'c' });
    expect(init.redirect).toBe('error');
  });

  it('resolves null when the console has no entry', async () => {
    await expect(fetchAddressBookProof(signIn, '1', 's', 'c', respond(404, { error: 'x' }))).resolves.toBeNull();
  });

  it('resolves null for anything that is not a 32-byte hex hash', async () => {
    await expect(fetchAddressBookProof(signIn, '1', 's', 'c', respond(200, { proof: 'plaintext' }))).resolves.toBeNull();
    await expect(fetchAddressBookProof(signIn, '1', 's', 'c', respond(200, { password: 'x' }))).resolves.toBeNull();
  });

  it('resolves null when the request fails', async () => {
    const fetchImpl = vi.fn(async () => {
      throw new TypeError('network');
    }) as unknown as typeof fetch;
    await expect(fetchAddressBookProof(signIn, '1', 's', 'c', fetchImpl)).resolves.toBeNull();
  });
});
