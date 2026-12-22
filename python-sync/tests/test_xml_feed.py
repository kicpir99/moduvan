from decimal import Decimal
from pathlib import Path

from moduvan_sync.models import EnrichedProduct, ProductRow, SeoEnrichment
from moduvan_sync.xml_exporter import export_gmc_xml, validate_gmc_xml


def _make_enriched(sku: str, stock: int) -> EnrichedProduct:
    row = ProductRow(
        sku=sku,
        name=f"Moduł {sku}",
        price_pln=Decimal("450.00"),
        stock_qty=stock,
        category="Akcesoria",
        weight_kg=Decimal("4.2"),
        dimensions_mm="500x300x20",
        material="Sklejka brzozowa",
        short_description="Krótki opis.",
        description="Pełny opis produktu ModuVan.",
        shipping_class="paczka",
    )
    seo = SeoEnrichment(
        short_description="Krótki opis.",
        description="Pełny opis produktu ModuVan.",
        meta_title=f"Moduł {sku}",
        meta_description="Meta opis produktu ModuVan.",
    )
    return EnrichedProduct(source=row, seo=seo)


def test_export_and_validate_gmc_xml(tmp_path: Path) -> None:
    out = tmp_path / "feed.xml"
    products = [_make_enriched("MV-XML-01", 10), _make_enriched("MV-XML-02", 0)]

    xml_text = export_gmc_xml(products, base_url="http://localhost:8080", output_path=out)

    assert out.exists()
    errors = validate_gmc_xml(xml_text)
    assert errors == []
    assert "450.00 PLN" in xml_text
    assert "<g:availability>in_stock</g:availability>" in xml_text
    assert "<g:availability>out_of_stock</g:availability>" in xml_text


def test_validate_gmc_xml_catches_invalid_price_and_missing_fields() -> None:
    broken_xml = """<?xml version="1.0" encoding="utf-8"?>
    <rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">
      <channel>
        <title>ModuVan</title>
        <link>http://localhost:8080</link>
        <description>Feed</description>
        <item>
          <g:id>MV-BROKEN</g:id>
          <g:title>Broken</g:title>
          <g:price>450</g:price>
        </item>
      </channel>
    </rss>"""

    errors = validate_gmc_xml(broken_xml)
    assert len(errors) >= 2


def test_polish_slug_transliteration_and_live_meta_override() -> None:
    row = ProductRow(
        sku="MV-SYNC-TABLE-01",
        name="Stolik składany na szynę ModuVan",
        price_pln=Decimal("790.00"),
        stock_qty=4,
        category="Akcesoria",
        weight_kg=Decimal("6.5"),
        dimensions_mm="700x450x18",
        material="Sklejka brzozowa",
        short_description="Składany stolik.",
        description="Opis stolika.",
        shipping_class="paczka",
    )
    prod = EnrichedProduct(
        source=row,
        seo=SeoEnrichment(
            short_description="Składany stolik.",
            description="Opis stolika.",
            meta_title="Stolik składany",
            meta_description="Meta opis stolika.",
        ),
    )

    xml_fallback = export_gmc_xml([prod], base_url="http://localhost:8080")
    assert validate_gmc_xml(xml_fallback) == []
    assert "<g:link>http://localhost:8080/product/stolik-skladany-na-szyne-moduvan/</g:link>" in xml_fallback
    assert "prod-stolik-skladany.webp" in xml_fallback

    xml_live = export_gmc_xml(
        [prod],
        base_url="http://localhost:8080",
        live_meta_by_sku={
            "MV-SYNC-TABLE-01": {
                "permalink": "http://localhost:8080/product/custom-live-slug/",
                "image_link": "http://localhost:8080/wp-content/uploads/2026/12/custom.webp",
            }
        },
    )
    assert "<g:link>http://localhost:8080/product/custom-live-slug/</g:link>" in xml_live
    assert "<g:image_link>http://localhost:8080/wp-content/uploads/2026/12/custom.webp</g:image_link>" in xml_live
