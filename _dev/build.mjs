// node _dev/build.mjs
// Zips package/ for the FOSSBilling extension directory. No dependencies: the
// archive is written here, stored entries deflated with node's own zlib.
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { deflateRawSync, crc32 } from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const root = fileURLToPath(new URL('../', import.meta.url));
const dir = join(root, 'package');
const manifest = JSON.parse(readFileSync(join(dir, 'manifest.json'), 'utf8'));
const php = readFileSync(join(dir, 'Securepayapi.php'), 'utf8');
const inCode = /public const VERSION = '([^']+)'/.exec(php)?.[1];
if (inCode !== manifest.version) throw new Error(`manifest says ${manifest.version}, the adapter says ${inCode}`);

const names = readdirSync(dir).sort();
const local = [];
const central = [];
let offset = 0;
// A fixed date, so that the same files give the same archive.
const time = 0;
const date = ((2026 - 1980) << 9) | (1 << 5) | 1;
for (const name of names) {
  const data = readFileSync(join(dir, name));
  const packed = deflateRawSync(data, { level: 9 });
  const nameBytes = Buffer.from(name, 'utf8');
  const head = Buffer.alloc(30);
  head.writeUInt32LE(0x04034b50, 0);
  head.writeUInt16LE(20, 4);
  head.writeUInt16LE(0x0800, 6);
  head.writeUInt16LE(8, 8);
  head.writeUInt16LE(time, 10);
  head.writeUInt16LE(date, 12);
  head.writeUInt32LE(crc32(data), 14);
  head.writeUInt32LE(packed.length, 18);
  head.writeUInt32LE(data.length, 22);
  head.writeUInt16LE(nameBytes.length, 26);
  local.push(head, nameBytes, packed);
  const entry = Buffer.alloc(46);
  entry.writeUInt32LE(0x02014b50, 0);
  entry.writeUInt16LE(20, 4);
  entry.writeUInt16LE(20, 6);
  entry.writeUInt16LE(0x0800, 8);
  entry.writeUInt16LE(8, 10);
  entry.writeUInt16LE(time, 12);
  entry.writeUInt16LE(date, 14);
  entry.writeUInt32LE(crc32(data), 16);
  entry.writeUInt32LE(packed.length, 20);
  entry.writeUInt32LE(data.length, 24);
  entry.writeUInt16LE(nameBytes.length, 28);
  entry.writeUInt32LE(offset, 42);
  central.push(entry, nameBytes);
  offset += 30 + nameBytes.length + packed.length;
}
const centralSize = central.reduce((n, b) => n + b.length, 0);
const end = Buffer.alloc(22);
end.writeUInt32LE(0x06054b50, 0);
end.writeUInt16LE(names.length, 8);
end.writeUInt16LE(names.length, 10);
end.writeUInt32LE(centralSize, 12);
end.writeUInt32LE(offset, 16);
const out = join(root, `securepayapi-fossbilling-${manifest.version}.zip`);
writeFileSync(out, Buffer.concat([...local, ...central, end]));
console.log(`${out}\n${names.length} files: ${names.join(', ')}`);
