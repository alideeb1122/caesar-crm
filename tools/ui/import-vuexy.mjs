import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import {fileURLToPath} from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const [vendorRoot, brandRoot] = process.argv.slice(2);
if (!vendorRoot || !brandRoot) throw new Error('Usage: node tools/ui/import-vuexy.mjs <Vuexy full-version> <approved preview site/brand>');
const output = path.join(root, 'public/ui/vuexy');
const imports = [
  ['assets/vendor/css/core.css', 'core.css'],
  ['assets/vendor/css/pages/page-auth.css', 'page-auth.css'],
  ['js/helpers.js', 'js/helpers.js'],
  ['js/menu.js', 'js/menu.js'],
  ['assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js', 'perfect-scrollbar.js'],
  ['assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.css', 'perfect-scrollbar.css'],
  ['assets/img/illustrations/auth-login-illustration-light.png', 'auth-login.png'],
  ['assets/img/illustrations/bg-shape-image-light.png', 'auth-background.png'],
  ['assets/img/illustrations/boy-with-laptop-light.png', 'dashboard-welcome.png'],
];
const hashes = {};
function copyAsset(source, destination) {
  const bytes = fs.readFileSync(source);
  fs.mkdirSync(path.dirname(path.join(output, destination)), {recursive:true});
  fs.writeFileSync(path.join(output, destination), bytes);
  hashes[destination] = {sha256:crypto.createHash('sha256').update(bytes).digest('hex'), bytes:bytes.length};
}
for (const [source, destination] of imports) copyAsset(path.join(vendorRoot, source), destination);
for (const name of ['logo.webp', 'IBMPlexSansArabic-Regular.ttf', 'IBMPlexSansArabic-Medium.ttf', 'IBMPlexSansArabic-SemiBold.ttf', 'IBMPlexSansArabic-Bold.ttf', 'OFL.txt']) {
  copyAsset(path.join(brandRoot, name), `brand/${name}`);
}
const iconSource = fs.readFileSync(path.join(vendorRoot, 'assets/vendor/fonts/iconify-icons.css'), 'utf8');
const names = ['eye', 'eye-off', 'arrow-left', 'arrow-right', 'user', 'lock', 'mail', 'circle-check', 'alert-circle', 'logout', 'language', 'smart-home', 'e-passport', 'plane', 'bus', 'clock', 'sitemap', 'users', 'chart-bar', 'list-check', 'speakerphone', 'folder', 'messages', 'history', 'devices', 'settings', 'menu-2', 'chevron-down', 'chevron-left', 'plug-connected', 'bell', 'plus', 'device-floppy', 'x', 'search', 'calendar', 'calendar-stats', 'table', 'refresh', 'ban', 'trash', 'adjustments-horizontal', 'chart-donut', 'trending-up', 'alert-triangle'];
const iconRules = [iconSource.match(/\.ti\s*\{[^}]+\}/)[0]];
for (const name of names) {
  const rule = iconSource.match(new RegExp(`\\.tabler-${name}\\s*\\{[^}]+\\}`));
  if (!rule) throw new Error(`Missing purchased icon: ${name}`);
  iconRules.push(rule[0]);
}
const icons = iconRules.join('\n\n')+'\n';
fs.writeFileSync(path.join(output, 'icons.css'), icons);
hashes['icons.css'] = {sha256:crypto.createHash('sha256').update(icons).digest('hex'), bytes:Buffer.byteLength(icons)};
fs.writeFileSync(path.join(root, 'docs/00-context/VUEXY_ASSET_PROVENANCE.json'), JSON.stringify({
  template:'Vuexy Bootstrap HTML 10.12.1', scope:'Internal licensed Caesar Road application; purchased originals untouched',
  sources:imports.map(([source,destination])=>({source,destination})), icons:names, files:hashes,
},null,2)+'\n');
console.log(`Imported ${Object.keys(hashes).length} local assets; original menu/helpers and scrollbar dependency, no demo runtime or remote requests.`);
