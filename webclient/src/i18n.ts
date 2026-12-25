/**
 * Translation lookup for the web client.
 *
 * The strings live in Laravel's lang files (lang/<locale>/webclient.php); the
 * console page injects the active language, with English filling any gap, as
 * `window.__RD__.messages`. The session worker has no `window`, so the UI
 * hands it the same table with the connect command (setCatalog).
 *
 * Placeholders use Laravel's ":name" syntax, so the same catalog is checked by
 * `php artisan lang:check`.
 */

import english from './i18n-en.json';

export type Catalog = Record<string, string>;
export type Params = Record<string, string | number>;

let workerCatalog: Catalog | undefined;

/** Use this table instead of window.__RD__.messages (session worker). */
export function setCatalog(catalog: Catalog | undefined): void {
  workerCatalog = catalog;
}

function catalog(): Catalog {
  if (workerCatalog) return workerCatalog;
  const rd = (globalThis as { __RD__?: { messages?: Catalog } }).__RD__;
  return rd?.messages ?? {};
}

function fill(text: string, params?: Params): string {
  if (!params) return text;
  return text.replace(/:([A-Za-z_]+)/g, (whole, name: string) => (name in params ? String(params[name]) : whole));
}

// English, generated from lang/en/webclient.php (php artisan lang:webclient).
// Fills any gap: a page without messages, a key a translation lacks, tests.
const EN: Catalog = english;

function text(key: string): string {
  return catalog()[key] ?? EN[key] ?? key;
}

/** Whether the key has text in the page's language or in English. */
export function hasText(key: string): boolean {
  return key in catalog() || key in EN;
}

/** The translation for a key, falling back to English, then to the key. */
export function tl(key: string, params?: Params): string {
  return fill(text(key), params);
}

/** Keep date and time formatting in sync with the page, even on a third-language browser. */
export function pageLang(): 'en' | 'zh' {
  const tag = typeof document !== 'undefined' ? document.documentElement?.lang : undefined;
  return isChinese(tag ?? '') ? 'zh' : 'en';
}

function isChinese(tag: string): boolean {
  return /^zh(?:[-_]|$)/i.test(tag);
}

/** Keep Latin acronyms such as TCP intact in Chinese sentences. */
export function lowerLabel(label: string): string {
  return pageLang() === 'zh' ? label : label.toLowerCase();
}

/** Match the Chinese single form and the English singular/plural catalogs. */
export function pluralIndex(lang: string, n: number): number {
  return isChinese(lang) || Math.abs(n) === 1 ? 0 : 1;
}

/**
 * tl() escaped for HTML. Use it wherever the text lands in innerHTML or an
 * attribute: a catalog is data, and one "<" or "&" in a translation must not
 * break the markup.
 */
export function htl(key: string, params?: Params): string {
  return tl(key, params).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

/** Like tl(), for a "|"-separated plural message; the form follows pluralIndex(). */
export function tn(key: string, count: number, params?: Params): string {
  const forms = text(key).split('|');
  const form = forms[pluralIndex(pageLang(), count)] ?? forms[0];
  return fill(form, { count, ...params });
}
