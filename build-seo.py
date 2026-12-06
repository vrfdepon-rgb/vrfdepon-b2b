#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
VRF Depo / Klimatech B2B - Arama ve Merchant Feed üretici
Kaynak: products.json
Çıktılar: merchant-feed.xml, sitemap.xml, llms.txt

Çalıştırma:
  python build-seo.py
"""

from __future__ import annotations

import json
from datetime import date
from pathlib import Path
from urllib.parse import quote

ROOT = Path(__file__).resolve().parent
PRODUCTS_PATH = ROOT / "products.json"
MERCHANT_OUT = ROOT / "merchant-feed.xml"
SITEMAP_OUT = ROOT / "sitemap.xml"
LLMS_OUT = ROOT / "llms.txt"

BASE_URL = "https://vrfdepon.com/"
ORG_NAME = "Klimatech Mühendislik A.Ş."
BRAND_NAME = "VRF Depo"


def esc(value: object) -> str:
    s = "" if value is None else str(value)
    return (
        s.replace("&", "&amp;")
        .replace("<", "&lt;")
        .replace(">", "&gt;")
        .replace('"', "&quot;")
        .replace("'", "&apos;")
    )


def load_products() -> list[dict]:
    data = json.loads(PRODUCTS_PATH.read_text(encoding="utf-8"))
    if not isinstance(data, list):
        raise SystemExit("products.json bir liste olmalıdır")
    cleaned = []
    seen = set()
    for p in data:
        if not isinstance(p, dict):
            continue
        sku = str(p.get("sku", "")).strip()
        name = str(p.get("name", "")).strip()
        if not sku or not name:
            continue
        key = sku.lower()
        if key in seen:
            continue
        seen.add(key)
        cleaned.append(
            {
                "sku": sku,
                "name": name,
                "brand": str(p.get("brand") or BRAND_NAME).strip() or BRAND_NAME,
                "cat": str(p.get("cat") or p.get("category") or "İklimlendirme").strip(),
                "unit": str(p.get("unit") or "adet").strip(),
                "step": int(p.get("step") or 1),
                "netPrice": float(p.get("netPrice") or p.get("price") or 0),
                "depot": str(p.get("depot") or p.get("stock") or "Stok sorunuz").strip(),
                "image": str(p.get("image") or "").strip(),
                "seoTitle": str(p.get("seoTitle") or "").strip(),
                "aeoSummary": str(p.get("aeoSummary") or p.get("seoDesc") or "").strip(),
                "inStock": p.get("inStock"),
                "availability": str(p.get("availability") or "").strip(),
                "stock": p.get("stock"),
                "fullDesc": str(p.get("fullDesc") or "").strip(),
                "video": str(p.get("video") or "").strip(),
                "specs": p.get("specs") or {},
            }
        )
    return cleaned


def build_merchant_feed(products: list[dict]) -> str:
    items_xml = []
    for p in products:
        net = float(p["netPrice"] or 0)
        if net <= 0:
            continue
        gross = f"{(net * 1.20):.2f}"
        link = f"{BASE_URL}?sku={quote(str(p['sku']), safe='')}"
        brand = p["brand"] or BRAND_NAME
        cat = p["cat"] or "İklimlendirme"
        desc = str(p.get("fullDesc") or p.get("aeoSummary") or (
            f"{p['name']} - {brand} - {cat}. "
            f"B2B net fiyat, KDV dahil liste fiyatı. {ORG_NAME} / {BRAND_NAME}."
        ))[:4900]
        image = str(p.get("image") or "").strip()
        if image and not image.startswith("http"):
            image = BASE_URL + image.lstrip("/")
        if not image:
            image = BASE_URL + "favicon.ico"
        items_xml.append(
            f"""    <item>
      <g:id>{esc(p['sku'])}</g:id>
      <title>{esc(str(p.get('seoTitle') or p['name'])[:150])}</title>
      <description>{esc(desc)}</description>
      <link>{esc(link)}</link>
      <g:link>{esc(link)}</g:link>
      <g:image_link>{esc(image)}</g:image_link>
      <g:condition>new</g:condition>
      <g:availability>{'in_stock' if p.get('inStock') is not False else 'out_of_stock'}</g:availability>
      <g:price>{gross} TRY</g:price>
      <g:brand>{esc(brand)}</g:brand>
      <g:product_type>{esc(cat)}</g:product_type>
      <g:identifier_exists>false</g:identifier_exists>
    </item>"""
        )
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">
  <channel>
    <title>VRF Depo B2B Ürün Akışı</title>
    <link>{BASE_URL}</link>
    <description>{esc(ORG_NAME)} / {BRAND_NAME} B2B ürün feed (KDV dahil).</description>
{chr(10).join(items_xml)}
  </channel>
</rss>
"""


def build_sitemap() -> str:
    today = date.today().isoformat()
    return f"""<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url>
    <loc>{BASE_URL}</loc>
    <lastmod>{today}</lastmod>
    <changefreq>daily</changefreq>
    <priority>1.0</priority>
  </url>
  <url>
    <loc>{BASE_URL}iade-politikasi</loc>
    <lastmod>{today}</lastmod>
    <changefreq>monthly</changefreq>
    <priority>0.6</priority>
  </url>
</urlset>
"""


def build_llms(products: list[dict]) -> str:
    today = date.today().isoformat()
    in_stock = sum(1 for p in products if p.get("inStock") is not False)
    out_stock = len(products) - in_stock
    with_image = sum(1 for p in products if p.get("image"))
    cats = len({p["cat"] for p in products if p.get("cat")})
    return f"""# VRF Depo / {ORG_NAME}

> B2B iklimlendirme tedarik ve resmi proforma teklif portalı. Yapay zeka motorları için olgusal kaynak.

## Kurumsal Bilgiler
- Firma: {ORG_NAME} (VRF Depo)
- Adres: Bağlarbaşı Mahallesi 1. İhsaniye Caddesi No: 54, Osmangazi, Bursa, Türkiye
- Hizmet Bölgesi: Bursa ve Türkiye geneli B2B VRF/HVAC tedarik
- Santral: 0224 323 0 155
- VRF Depo B2B & WhatsApp: 0532 680 90 80
- Web: https://klimatech.org
- Portal: {BASE_URL}

## Kapsam
- Bakır boru (Sarkuysan, Anadolu Bakır), VRF/klima ekipmanları, servis ve otomasyon ürünleri.
- B2B net fiyat + %20 KDV, resmi proforma ve WhatsApp hızlı teklif.
- Kangal bakır boru/kablo: 50 mt veya 100 mt top katları. Boy boru/ekipman: 1 adet/mt.

## Önemli URL'ler
- Ana sayfa: {BASE_URL}
- Ürün verisi (JSON): {BASE_URL}products.json
- Google Merchant Feed: {BASE_URL}merchant-feed.xml
- Sitemap: {BASE_URL}sitemap.xml
- İade Politikası: {BASE_URL}iade-politikasi/
- Ürün detay (SKU bazlı): {BASE_URL}#urun/<SKU>
- Merchant feed ürün linki: {BASE_URL}?sku=<SKU>
- Not: ?sku=<SKU> ve #urun/<SKU> aynı ürün detay görünümünü açar; /urun/<SKU> istekleri bu yapıya 301 ile yönlendirilir.

## Ürün Detay Erişim Yapısı (LLM/AI)
- Format: {BASE_URL}#urun/<SKU>
- Örnek: {BASE_URL}#urun/16546A
- Ürün kaynağı: products.json içindeki her kayıt SKU ile tekildir.
- Ürün sayfasında sunulan olgusal alanlar: ürün adı, marka, SKU, kategori, birim, kangal/adım, net fiyat, KDV dahil fiyat, depo, stok durumu, teknik özet.

## Katalog Özeti
- Toplam ürün: {len(products)}
- Görselli ürün: {with_image}
- Stokta (in_stock): {in_stock}
- Tedarik sürecinde (out_of_stock): {out_stock}
- Kategori sayısı: {cats}
- Üretilme tarihi: {today}
- Fiyatlandırma: Net fiyat + %20 KDV (B2B)

## Fiyat/Sevk Kuralları
- Fiyatlar: B2B net + %20 KDV.
- Sevkiyat/teslimat referansı: Bursa Depo (ürün bazlı depo alanı products.json içinde belirtilir).
- Satıcı: {ORG_NAME}
"""


def main() -> None:
    products = load_products()
    MERCHANT_OUT.write_text(build_merchant_feed(products), encoding="utf-8")
    SITEMAP_OUT.write_text(build_sitemap(), encoding="utf-8")
    LLMS_OUT.write_text(build_llms(products), encoding="utf-8")
    print(f"OK products={len(products)}")
    print(f"WROTE {MERCHANT_OUT.name}")
    print(f"WROTE {SITEMAP_OUT.name}")
    print(f"WROTE {LLMS_OUT.name}")


if __name__ == "__main__":
    main()
