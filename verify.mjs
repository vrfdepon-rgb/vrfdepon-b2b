#!/usr/bin/env node
/**
 * Yerel doğrulama aracı (tarayıcı/klavye otomasyonu kullanmaz).
 * Çalıştırma: node verify.mjs
 */
import fs from 'fs';
import path from 'path';
import os from 'os';
import { spawnSync } from 'child_process';

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1')));
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');
const errors = [];
const fail = (msg) => errors.push(msg);

function decodeXml(s) {
  return String(s || '')
    .replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"').replace(/&apos;/g, "'");
}

function xmlWellFormed(xml, label) {
  let s = xml.replace(/<\?xml[\s\S]*?\?>/g, '')
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/<!DOCTYPE[\s\S]*?>/g, '');
  const stack = [];
  const re = /<\/?([A-Za-z_][\w:.\-]*)([^>]*?)(\/?)>/g;
  let m;
  while ((m = re.exec(s))) {
    const full = m[0];
    const name = m[1];
    const selfClose = m[3] === '/';
    if (full.startsWith('</')) {
      const last = stack.pop();
      if (last !== name) { fail(`${label}: kapanan etiket ${name}, beklenen ${last}`); return false; }
    } else if (!selfClose) {
      stack.push(name);
    }
  }
  if (stack.length) { fail(`${label}: kapanmayan etiketler: ${stack.join(', ')}`); return false; }
  return true;
}

function getTag(item, tag) {
  const t = tag.replace(':', '\\:');
  const m = item.match(new RegExp(`<${t}>([\\s\\S]*?)<\\/${t}>`));
  return m ? decodeXml(m[1].trim()) : '';
}

// --- products.json ---
let products = [];
try {
  products = JSON.parse(read('products.json'));
  if (!Array.isArray(products)) fail('products.json bir liste değil');
} catch (e) { fail('products.json JSON hatası: ' + e.message); }
const skuSeen = new Set();
let dupSku = 0, missingName = 0, missingBrand = 0, missingCat = 0, badStep = 0;
let badPrice = 0, missingImageRef = 0, zeroByteImage = 0, missingImageFile = 0;
for (const p of products) {
  const sku = String(p.sku || '').trim();
  const key = sku.toLowerCase();
  if (!sku || skuSeen.has(key)) { if (sku) dupSku++; }
  if (sku) skuSeen.add(key);
  if (!String(p.name || '').trim()) missingName++;
  if (!String(p.brand || '').trim()) missingBrand++;
  if (!String(p.cat || '').trim()) missingCat++;
  if (![1, 50, 100].includes(Number(p.step))) badStep++;
  if (!(Number(p.netPrice) >= 0)) badPrice++;
  const img = String(p.image || '').trim();
  if (!img) missingImageRef++;
  else if (!/^https?:/i.test(img)) {
    const fp = path.join(ROOT, img.replace(/^\/+/, ''));
    if (!fs.existsSync(fp)) missingImageFile++;
    else if (fs.statSync(fp).size === 0) zeroByteImage++;
  }
}

// --- merchant-feed.xml ---
let feedItems = [];
try {
  const xml = read('merchant-feed.xml');
  xmlWellFormed(xml, 'merchant-feed.xml');
  feedItems = [...xml.matchAll(/<item>([\s\S]*?)<\/item>/g)].map((m) => m[1]);
} catch (e) { fail('merchant-feed.xml okunamadı: ' + e.message); }
const bySku = new Map(products.map((p) => [String(p.sku || '').toLowerCase(), p]));
let feedFieldErrors = 0, linkErrors = 0, imageErrors = 0, priceErrors = 0, syncErrors = 0, outOfStock = 0;
for (const item of feedItems) {
  const F = {
    id: getTag(item, 'g:id'), title: getTag(item, 'title'), desc: getTag(item, 'description'),
    link: getTag(item, 'link'), glink: getTag(item, 'g:link'), img: getTag(item, 'g:image_link'),
    avail: getTag(item, 'g:availability'), price: getTag(item, 'g:price'),
    brand: getTag(item, 'g:brand'), cond: getTag(item, 'g:condition'),
  };
  for (const [k, v] of Object.entries(F)) if (!v) { feedFieldErrors++; fail(`feed alanı boş: ${k} (${F.id})`); }
  if (F.avail === 'out_of_stock') outOfStock++;
  if (!/^https:\/\/vrfdepon.com\/\?sku=/.test(F.link) || F.link.includes('https://vrfdepon.com/https://') || F.link.includes('/urun/')) linkErrors++;
  if (F.glink !== F.link) linkErrors++;
  if (!/^https:\/\//.test(F.img) || F.img.includes('https://vrfdepon.com/https://') || F.img.includes('/urun/')) imageErrors++;
  if (!/^\d+\.\d{2} TRY$/.test(F.price) || !(parseFloat(F.price) > 0)) priceErrors++;
  const p = bySku.get(F.id.toLowerCase());
  if (!p) { syncErrors++; continue; }
  if (F.link !== 'https://vrfdepon.com/?sku=' + encodeURIComponent(String(p.sku))) syncErrors++;
  const expImg = p.image
    ? (/^https?:/i.test(p.image) ? p.image : 'https://vrfdepon.com/' + String(p.image).replace(/^\/+/, ''))
    : 'https://vrfdepon.com/favicon.ico';
  if (F.img !== expImg) syncErrors++;
  if (Math.abs(parseFloat(F.price) - Number(p.netPrice) * 1.2) > 0.01) syncErrors++;
  if ((p.inStock ? 'in_stock' : 'out_of_stock') !== F.avail) syncErrors++;
  if (F.brand !== p.brand || F.cond !== 'new') syncErrors++;
}

// --- sitemap.xml / llms.txt / .htaccess ---
let sitemapOk = false;
try {
  const sm = read('sitemap.xml');
  sitemapOk = xmlWellFormed(sm, 'sitemap.xml') && sm.includes('https://vrfdepon.com/') && sm.includes('iade-politikasi') && !sm.includes('/admin/');
} catch (e) { fail('sitemap.xml okunamadı: ' + e.message); }
const llms = read('llms.txt');
const llmsOk = llms.includes('Klimatech Mühendislik A.Ş.') && llms.includes('Bursa Depo') &&
  llms.includes('#urun/<SKU>') && llms.includes('?sku=<SKU>') && llms.includes('merchant-feed.xml') &&
  llms.includes(`Toplam ürün: ${products.length}`);
const ht = read('.htaccess');
const htOk = ht.includes('RewriteEngine On') && ht.includes('^urun/') && ht.includes('R=301') &&
  ht.includes('https?:/{2}') && ht.includes('#urun/$1');

// --- index.html JS syntax ---
const html = read('index.html');
const script = html.match(/<script>([\s\S]*?)<\/script>\s*<\/body>/);
let jsCheck = false;
if (!script) fail('index.html script bloğu bulunamadı');
else {
  const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'vrfdepon-verify-'));
  const tmp = path.join(tmpDir, 'index-script.js');
  try {
    fs.writeFileSync(tmp, script[1], 'utf8');
    const r = spawnSync(process.execPath, ['--check', tmp], { encoding: 'utf8' });
    jsCheck = r.status === 0;
    if (!jsCheck) fail('node --check hatası: ' + (r.stderr || r.stdout || '').slice(0, 400));
  } finally {
    try { fs.unlinkSync(tmp); fs.rmdirSync(tmpDir); } catch (_) {}
  }
}

const summary = {
  products: products.length,
  uniqueSkus: skuSeen.size,
  dupSku, missingName, missingBrand, missingCat, badStep, badPrice,
  missingImageRef, missingImageFile, zeroByteImage,
  feedItems: feedItems.length,
  feedFieldErrors, linkErrors, imageErrors, priceErrors, syncErrors, outOfStock,
  sitemapOk, llmsOk, htOk, jsCheck,
  errors: errors.length,
  errorSamples: errors.slice(0, 12),
};
console.log(JSON.stringify(summary, null, 2));
process.exit(errors.length ? 1 : 0);
