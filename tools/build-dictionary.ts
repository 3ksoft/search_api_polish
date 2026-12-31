/**
 * Builds the form to lemma dictionary used by the Polish lemmatizer.
 *
 *   bun tools/build-dictionary.ts polimorf-YYYYMMDD.tab.gz
 *
 * Source: PoliMorf from https://download.sgjp.pl/morfeusz/current/ (2-clause
 * BSD). The license header of the source file is copied to LICENSE.txt, its name
 * and checksum to SOURCE.txt. Run once, locally; sites only need the result.
 *
 * Keys and lemmas are folded (lower case, no diacritics), because tokens look
 * like that after the "Ignore case" and "Transliteration" processors. Ambiguous
 * forms keep all their lemmas.
 *
 * File format (little-endian numbers):
 *   "SLPL1\n"
 *   u32 index length, index = zlib("firstKey\toffset\tlength\n"…)
 *   blocks = zlib("form\trule,rule\n"…), offsets relative to the end of index
 * Rule: number of bytes to cut from the end of the form, then the suffix to
 * append ("psa" → "pies": `2ies`).
 */

import { deflateSync } from "node:zlib";
import { basename } from "node:path";

const ENTRIES_PER_BLOCK = 512;
const MIN_LENGTH = 3; // Same as the minimum word size of the tokenizer.

const resources = new URL("../resources/dictionary/", import.meta.url).pathname;
const [, , source, target = `${resources}pl.slownik`] = Bun.argv;
if (!source) {
  console.error("Usage: bun tools/build-dictionary.ts polimorf-YYYYMMDD.tab.gz [output]");
  process.exit(1);
}

function fold(s: string): string {
  return s.toLowerCase().replaceAll("ł", "l").normalize("NFD").replace(/\p{M}/gu, "");
}

async function sha256(path: string): Promise<string> {
  const hash = new Bun.CryptoHasher("sha256");
  for await (const chunk of Bun.file(path).stream()) hash.update(chunk);
  return hash.digest("hex");
}

async function* lines(stream: ReadableStream<string>): AsyncGenerator<string> {
  let rest = "";
  for await (const chunk of stream) {
    const parts = (rest + chunk).split("\n");
    rest = parts.pop()!;
    yield* parts;
  }
  if (rest) yield rest;
}

let dictionaryId = "";
let license = "";

/** Rows of the source: form, lemma, tag. The header goes to `license`. */
async function* rows(): AsyncGenerator<[string, string, string]> {
  const text = Bun.file(source!)
    .stream()
    .pipeThrough(new DecompressionStream("gzip"))
    .pipeThrough(new TextDecoderStream());
  let header: string[] | null = [];
  for await (const line of lines(text)) {
    if (header) {
      if (line.startsWith("#!DICT-ID ")) dictionaryId = line.slice(10);
      else if (line.startsWith("#</COPYRIGHT>")) {
        license = header.join("\n") + "\n";
        header = null;
      } else if (!line.startsWith("#")) header.push(line);
      continue;
    }
    const [form, lemma, tag] = line.split("\t");
    if (form && lemma && tag) yield [form, lemma, tag];
  }
  if (header) throw new Error("No copyright header found in the source.");
}

// PoliMorf assigns gerunds to the verb: "szczepienia" → "szczepić". That is too
// broad for search, so the lemma of a gerund is its own nominative singular:
// "szczepienia" → "szczepienie".
const GERUND = /^ger:(sg|pl):([a-z.]+):n:([a-z.]+):(aff|neg)$/;
const nominatives = new Map<string, Set<string>>();
for await (const [form, lemma, tag] of rows()) {
  const m = GERUND.exec(tag);
  if (m && m[1] === "sg" && m[2]!.split(".").includes("nom")) {
    const key = `${lemma}|${m[3]}|${m[4]}`;
    (nominatives.get(key) ?? nominatives.set(key, new Set()).get(key)!).add(fold(form));
  }
}
console.log(`gerunds: ${nominatives.size}`);

// 1. Folded "form\tlemma" pairs to a temporary file, sorted by coreutils.
const temporary = `${target}.pary`;
{
  const output = Bun.file(temporary).writer();
  let pairs = 0;
  for await (const [rawForm, rawLemma, tag] of rows()) {
    const form = fold(rawForm);
    if (form.length < MIN_LENGTH || /[\s\d]/.test(form)) continue;
    const m = GERUND.exec(tag);
    const lemmas = m
      ? (nominatives.get(`${rawLemma}|${m[3]}|${m[4]}`) ?? [fold(rawLemma)])
      : [fold(rawLemma)];
    for (const lemma of lemmas) {
      if (/[\s\d]/.test(lemma)) continue;
      output.write(`${form}\t${lemma}\n`);
      pairs++;
    }
  }
  await output.end();
  console.log(`pairs: ${pairs}`);
}

await Bun.$`LC_ALL=C sort -u -o ${temporary} ${temporary}`;

// 2. Group by form, compute rules, compress blocks.
const encoder = new TextEncoder();
const decoder = new TextDecoder();
function rule(form: string, lemma: string): string {
  const f = encoder.encode(form);
  const l = encoder.encode(lemma);
  let p = 0;
  while (p < f.length && p < l.length && f[p] === l[p]) p++;
  return `${f.length - p}${decoder.decode(l.slice(p))}`;
}

const blocks: Uint8Array[] = [];
const index: string[] = [];
let offset = 0;
let entries: string[] = [];
let first = "";
let count = 0;

function closeBlock() {
  if (!entries.length) return;
  const data = deflateSync(entries.join("\n") + "\n", { level: 9 });
  index.push(`${first}\t${offset}\t${data.length}`);
  blocks.push(data);
  offset += data.length;
  entries = [];
}

function add(form: string, lemmas: string[]) {
  // A form that is its own only lemma adds nothing over an unknown word.
  if (lemmas.length === 1 && lemmas[0] === form) return;
  if (!entries.length) first = form;
  entries.push(`${form}\t${lemmas.map((l) => rule(form, l)).join(",")}`);
  count++;
  if (entries.length === ENTRIES_PER_BLOCK) closeBlock();
}

{
  let current = "";
  let lemmas: string[] = [];
  for await (const line of lines(Bun.file(temporary).stream().pipeThrough(new TextDecoderStream()))) {
    const [form, lemma] = line.split("\t") as [string, string];
    if (form !== current) {
      if (current) add(current, lemmas);
      current = form;
      lemmas = [];
    }
    lemmas.push(lemma);
  }
  if (current) add(current, lemmas);
  closeBlock();
}

const compressedIndex = deflateSync(index.join("\n") + "\n", { level: 9 });
const length = new Uint8Array(4);
new DataView(length.buffer).setUint32(0, compressedIndex.length, true);
await Bun.write(target, new Blob([encoder.encode("SLPL1\n"), length, compressedIndex, ...blocks]));
await Bun.file(temporary).delete();

await Bun.write(`${resources}LICENSE.txt`, license);
await Bun.write(
  `${resources}SOURCE.txt`,
  `Dictionary: ${dictionaryId}
File: ${basename(source)}
Downloaded from: https://download.sgjp.pl/morfeusz/current/
SHA-256 of the source: ${await sha256(source)}
SHA-256 of pl.slownik: ${await sha256(target)}
Built with: tools/build-dictionary.ts, Bun ${Bun.version}
`,
);

console.log(`forms: ${count}, blocks: ${blocks.length}, size: ${Bun.file(target).size} B`);
