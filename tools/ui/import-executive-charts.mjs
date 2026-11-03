import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import {fileURLToPath} from 'node:url';

// Copies only the purchased Vuexy ApexCharts bundle and its stylesheet, byte for byte; refuses any other release.
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const [vendorRoot] = process.argv.slice(2);
if (!vendorRoot) throw new Error('Usage: node tools/ui/import-executive-charts.mjs <Vuexy full-version>');
const imports = [
  ['assets/vendor/libs/apex-charts/apexcharts.js', 'public/ui/vuexy/charts/apexcharts.js', 'c96060f6519ad432d23417e3134de9234d02117da858b11c8fb547e4206d0272'],
  ['assets/vendor/libs/apex-charts/apex-charts.css', 'public/ui/vuexy/charts/apex-charts.css', '84800d5eddc63f4cb89147368749fd33f8bac17c6cf9ccd2e83a63a02e8d1ecd'],
];
const assets = [];
for (const [source, target, expected] of imports) {
  const bytes = fs.readFileSync(path.join(vendorRoot, source));
  const sha256 = crypto.createHash('sha256').update(bytes).digest('hex');
  if (sha256 !== expected) throw new Error(`Unexpected purchased asset ${source}: ${sha256}`);
  fs.mkdirSync(path.dirname(path.join(root, target)), {recursive:true});
  fs.writeFileSync(path.join(root, target), bytes);
  assets.push({source, target, sha256, bytes:bytes.length});
}
fs.writeFileSync(path.join(root, 'docs/00-context/VUEXY_CHART_ASSET_PROVENANCE.json'), JSON.stringify({
  vendor_release:'Vuexy admin v10.12.1 HTML Bootstrap5 full-version', library:'ApexCharts v4.7.0 (MIT), as bundled by Vuexy',
  policy:'Purchased local assets copied unchanged; no demo data or scripts, no CDN or npm dependency. Loaded only by the ready executive summary.',
  assets,
},null,2)+'\n');
console.log(`Imported ${assets.length} unchanged chart assets.`);
