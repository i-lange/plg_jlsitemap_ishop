import archiver from 'archiver';
import fs from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const manifest = 'ishop.xml';
const outputDir = path.join(root, 'dist');
const outputFile = path.join(outputDir, 'plg_jlsitemap_ishop-1.0.0.zip');
const entries = [
  manifest,
  'script.php',
  'services',
  'src',
  'language',
];

fs.rmSync(outputDir, { recursive: true, force: true });
fs.mkdirSync(outputDir, { recursive: true });

const output = fs.createWriteStream(outputFile);
const archive = archiver('zip', { zlib: { level: 9 } });

output.on('close', () => {
  console.log(`Created ${path.relative(root, outputFile)} (${archive.pointer()} bytes)`);
});

archive.on('error', (error) => {
  throw error;
});

archive.pipe(output);

for (const entry of entries) {
  const source = path.join(root, entry);

  if (!fs.existsSync(source)) {
    throw new Error(`Missing package entry: ${entry}`);
  }

  const stat = fs.statSync(source);

  if (stat.isDirectory()) {
    archive.directory(source, entry);
  } else {
    archive.file(source, { name: entry });
  }
}

await archive.finalize();
