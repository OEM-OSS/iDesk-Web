import { transform } from 'esbuild';
import { readFile, readdir, writeFile } from 'node:fs/promises';
import { extname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

// The image stage owns this copy. Preserve global names, script order and
// relative URLs, including paths resolved by vendor stylesheets.
const root = fileURLToPath(new URL('../public/assets/', import.meta.url));
for (const file of await readdir(root, { recursive: true })) {
  const loader = extname(file).slice(1);
  if (loader !== 'js' && loader !== 'css') continue;
  const path = join(root, file);
  const { code } = await transform(await readFile(path, 'utf8'), {
    loader, sourcefile: file, charset: 'utf8', legalComments: 'none',
    minifyWhitespace: true, minifyIdentifiers: false, minifySyntax: false,
    sourcemap: false,
  });
  await writeFile(path, code);
}
