"""Google Merchant Center RSS 2.0 XML exporter and structural validator."""

from __future__ import annotations

import re
import xml.etree.ElementTree as ET
from pathlib import Path

from moduvan_sync.models import EnrichedProduct

GMC_NS = "http://base.google.com/ns/1.0"
PRICE_RE = re.compile(r"^\d+\.\d{2} PLN$")
REQUIRED_G_TAGS = (
    "id",
    "title",
    "description",
    "link",
    "image_link",
    "availability",
    "price",
    "brand",
    "condition",
    "mpn",
    "shipping_weight",
)

KNOWN_SKU_IMAGES = {
    "MV-SYNC-TABLE-01": "prod-stolik-skladany.webp",
    "MV-SYNC-RAIL-02": "prod-szyna-airline.webp",
    "MV-SYNC-WATER-03": "prod-kanister-20l.webp",
    "MV-SYNC-LED-04": "prod-listwa-led.webp",
}

_PL_TRANSLIT = str.maketrans(
    {
        "ą": "a",
        "ć": "c",
        "ę": "e",
        "ł": "l",
        "ń": "n",
        "ó": "o",
        "ś": "s",
        "ź": "z",
        "ż": "z",
        "Ą": "a",
        "Ć": "c",
        "Ę": "e",
        "Ł": "l",
        "Ń": "n",
        "Ó": "o",
        "Ś": "s",
        "Ź": "z",
        "Ż": "z",
    }
)


def _slugify_pl(text: str) -> str:
    ascii_text = text.translate(_PL_TRANSLIT).lower()
    return re.sub(r"[^a-z0-9]+", "-", ascii_text).strip("-")


def export_gmc_xml(
    products: list[EnrichedProduct],
    base_url: str,
    output_path: Path | None = None,
    live_meta_by_sku: dict[str, dict[str, str]] | None = None,
) -> str:
    """Serialize enriched products into Google Merchant Center RSS 2.0 XML."""
    clean_base = base_url.rstrip("/")
    live_map = live_meta_by_sku or {}
    ET.register_namespace("g", GMC_NS)

    rss = ET.Element("rss", {"version": "2.0"})
    channel = ET.SubElement(rss, "channel")
    ET.SubElement(channel, "title").text = "ModuVan — Katalog Produktów"
    ET.SubElement(channel, "link").text = f"{clean_base}/sklep/"
    ET.SubElement(channel, "description").text = (
        "Feed produktowy wyeksportowany z moduvan-catalog-sync "
        "(zwalidowany strukturalnie pod specyfikację Google Merchant Center)."
    )

    for prod in products:
        src = prod.source
        item = ET.SubElement(channel, "item")
        slug = _slugify_pl(src.name) or _slugify_pl(src.sku)
        live_meta = live_map.get(src.sku.upper(), {})

        product_link = live_meta.get("permalink") or f"{clean_base}/product/{slug}/"
        fallback_img_file = KNOWN_SKU_IMAGES.get(src.sku.upper(), "realizacja-l1-sklejka.webp")
        image_link = (
            live_meta.get("image_link")
            or src.image_url.strip()
            or f"{clean_base}/wp-content/plugins/moduvan-core/assets/images/{fallback_img_file}"
        )

        _add_g(item, "id", src.sku)
        _add_g(item, "title", src.name)
        _add_g(item, "description", prod.seo.description)
        _add_g(item, "link", product_link)
        _add_g(item, "image_link", image_link)
        _add_g(item, "availability", "in_stock" if src.stock_qty > 0 else "out_of_stock")
        _add_g(item, "price", f"{src.price_pln:.2f} PLN")
        _add_g(item, "brand", "ModuVan")
        _add_g(item, "condition", "new")
        _add_g(item, "mpn", src.sku)
        _add_g(item, "shipping_weight", f"{src.weight_kg} kg")

    ET.indent(rss, space="  ")
    body = ET.tostring(rss, encoding="unicode")
    xml_text = (
        '<?xml version="1.0" encoding="utf-8"?>\n'
        "<!-- ModuVan GMC XML feed: zwalidowany strukturalnie pod specyfikację Google Merchant Center -->\n"
        f"{body}\n"
    )

    if output_path is not None:
        output_path.parent.mkdir(parents=True, exist_ok=True)
        output_path.write_text(xml_text, encoding="utf-8")

    return xml_text


def validate_gmc_xml(xml_text: str) -> list[str]:
    """Validate RSS 2.0 / Google Merchant Center XML structure and required fields."""
    errors: list[str] = []
    try:
        root = ET.fromstring(xml_text)
    except ET.ParseError as exc:
        return [f"Invalid XML syntax: {exc}"]

    if root.tag != "rss" or root.attrib.get("version") != "2.0":
        errors.append("Root element must be <rss version='2.0'>.")

    channel = root.find("channel")
    if channel is None:
        return errors + ["Missing <channel> element."]

    items = channel.findall("item")
    if not items:
        errors.append("Feed must contain at least one <item>.")

    seen_ids: set[str] = set()
    for idx, item in enumerate(items, start=1):
        values: dict[str, str] = {}
        for tag in REQUIRED_G_TAGS:
            el = item.find(f"{{{GMC_NS}}}{tag}")
            text = el.text.strip() if el is not None and el.text else ""
            if not text:
                errors.append(f"Item #{idx}: missing or empty <g:{tag}>.")
            values[tag] = text

        gid = values.get("id", "")
        if gid:
            if gid in seen_ids:
                errors.append(f"Item #{idx}: duplicate <g:id> '{gid}'.")
            seen_ids.add(gid)

        price = values.get("price", "")
        if price and not PRICE_RE.match(price):
            errors.append(f"Item #{idx}: <g:price> '{price}' must match '0.00 PLN'.")

        avail = values.get("availability", "")
        if avail and avail not in {"in_stock", "out_of_stock", "preorder", "backorder"}:
            errors.append(f"Item #{idx}: invalid <g:availability> '{avail}'.")

    return errors


def _add_g(parent: ET.Element, tag: str, value: str) -> None:
    el = ET.SubElement(parent, f"{{{GMC_NS}}}{tag}")
    el.text = value
