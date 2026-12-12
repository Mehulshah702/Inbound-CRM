// Pilot Business Suite — reads the text of a PDF with Mozilla's PDF.js (the reader inside Firefox).
// Handles PDFs protected against copying/printing (no password needed to open), many damaged files, and
// embedded fonts for Indian and other languages. Called by Pilot's knowledge base:
//   node pdftext.mjs <file.pdf> [result.json]  → JSON {pages:[...text per page], count:N} or {error, code},
//   written to result.json when given (reliable on Windows), otherwise printed.
import { readFile, writeFile } from 'node:fs/promises';
import { pathToFileURL, fileURLToPath } from 'node:url';
import path from 'node:path';

// PDF.js prints warnings (about drawing, which is not needed for text) to the console: keep them out of the result.
console.log = console.warn = console.info = console.debug = () => {};
const here = path.dirname(fileURLToPath(import.meta.url)); // safe with spaces and non-English letters in the path
const lib = path.join(here, 'pdfjs');
const target = process.argv[3];
const out = async (o) => {
  const text = '@@PILOT@@' + JSON.stringify(o);
  if (target) await writeFile(target, text, 'utf8'); else process.stdout.write(text);
};

try {
  const pdfjs = await import(pathToFileURL(path.join(lib, 'pdf.mjs')).href);
  pdfjs.GlobalWorkerOptions.workerSrc = pathToFileURL(path.join(lib, 'pdf.worker.mjs')).href;
  const data = new Uint8Array(await readFile(process.argv[2]));
  const doc = await pdfjs.getDocument({
    data,
    password: '',
    cMapUrl: pathToFileURL(path.join(lib, 'cmaps')).href + '/',
    cMapPacked: true,
    standardFontDataUrl: pathToFileURL(path.join(lib, 'standard_fonts')).href + '/',
    useSystemFonts: false,
    isEvalSupported: false,
    disableFontFace: true,
    verbosity: 0,
  }).promise;
  const pages = [];
  for (let i = 1; i <= doc.numPages; i++) {
    const page = await doc.getPage(i);
    const tc = await page.getTextContent();
    // Join pieces by where they sit on the page: a space only where there is a real gap. (Indian scripts are
    // often split into many pieces inside one word; joining them blindly would break words apart.)
    let text = '', lastY = null, lastEnd = null;
    for (const it of tc.items) {
      if (!('str' in it)) continue;
      const t = it.transform || [1, 0, 0, 1, 0, 0];
      const x = t[4], y = Math.round(t[5]), size = Math.hypot(t[2], t[3]) || Math.hypot(t[0], t[1]) || 10;
      if (lastY !== null && Math.abs(y - lastY) > size * 0.5) { text += '\n'; lastEnd = null; }
      else if (lastEnd !== null && x - lastEnd > size * 0.18 && !text.endsWith(' ') && !it.str.startsWith(' ')) text += ' ';
      text += it.str;
      if (it.hasEOL) { text += '\n'; lastEnd = null; } else lastEnd = x + (it.width || 0);
      lastY = y;
    }
    // Control characters come from fonts without a proper character map; they carry no meaning.
    text = text.replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\uFFFD]/g, '');
    pages.push(text);
    page.cleanup();
  }
  await out({ pages, count: doc.numPages });
  await doc.destroy();
} catch (e) {
  const name = (e && e.name) || '';
  await out({ error: String((e && e.message) || e).slice(0, 300), code: name === 'PasswordException' ? 'password' : name === 'InvalidPDFException' ? 'damaged' : 'other' });
}
