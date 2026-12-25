import { describe, it, expect, afterEach, vi } from 'vitest';
import { hasText, htl, lowerLabel, pageLang, pluralIndex, setCatalog, tl, tn } from './i18n';

afterEach(() => {
  setCatalog(undefined);
  vi.unstubAllGlobals();
});

describe('page language', () => {
  it('uses English in a worker or with an unsupported page language', () => {
    expect(pageLang()).toBe('en');
    vi.stubGlobal('document', { documentElement: { lang: 'fr' } });
    expect(pageLang()).toBe('en');
    expect(lowerLabel('Audio')).toBe('audio');
    expect([0, 1, 2, 5].map((n) => pluralIndex('en', n))).toEqual([1, 0, 1, 1]);
  });

  it.each(['zh', 'zh_CN', 'zh-CN', 'zh-Hans'])('uses the Chinese catalog for %s', (lang) => {
    vi.stubGlobal('document', { documentElement: { lang } });
    expect(pageLang()).toBe('zh');
    expect(lowerLabel('TCP 连接')).toBe('TCP 连接');
    expect([0, 1, 7].map((n) => pluralIndex(lang, n))).toEqual([0, 0, 0]);
    setCatalog({ n_files: ':count 个文件' });
    expect(tn('n_files', 2)).toBe('2 个文件');
  });
});

describe('lookup', () => {
  it('falls back to English when the page sent no messages', () => {
    expect(tl('view_only')).toBe('View only');
    expect(hasText('view_only')).toBe(true);
    expect(tl('no_such_key')).toBe('no_such_key');
    expect(hasText('no_such_key')).toBe(false);
  });

  it('prefers the loaded catalog and fills placeholders', () => {
    setCatalog({ view_only: '仅查看', greet: '你好，:name' });
    expect(tl('view_only')).toBe('仅查看');
    expect(tl('greet', { name: 'Ada' })).toBe('你好，Ada');
    expect(tl('input_enabled')).toBe('Input enabled'); // gap filled from English
  });

  it('escapes text meant for HTML', () => {
    setCatalog({ x: 'a < b & "c"' });
    expect(htl('x')).toBe('a &lt; b &amp; &quot;c&quot;');
    expect(tl('x')).toBe('a < b & "c"');
  });

  it('picks the plural form by count', () => {
    setCatalog({ n: ':count file|:count files' });
    expect(tn('n', 1)).toBe('1 file');
    expect(tn('n', 3)).toBe('3 files');
  });
});
