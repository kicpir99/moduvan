import json
from decimal import Decimal
from types import SimpleNamespace

from moduvan_sync.models import ProductRow
from moduvan_sync.seo_enricher import GeminiSeoEnricher


class _FakeInteractions:
    def __init__(self, payload_text: str) -> None:
        self.payload_text = payload_text
        self.calls: list[dict] = []

    def create(self, **kwargs):
        self.calls.append(kwargs)
        return SimpleNamespace(output_text=self.payload_text)


class _FakeGenAiClient:
    def __init__(self, payload_text: str) -> None:
        self.interactions = _FakeInteractions(payload_text)


def _sample_row() -> ProductRow:
    return ProductRow(
        sku="MV-SYNC-TABLE-01",
        name="Stolik składany na szynę ModuVan",
        price_pln=Decimal("890.00"),
        stock_qty=14,
        category="Akcesoria",
        weight_kg=Decimal("6.5"),
        dimensions_mm="700x450x18",
        material="Sklejka brzozowa 15 mm",
        short_description="",
        description="",
        shipping_class="paczka",
    )


def test_ai_boundary_never_overrides_sku_price_stock_or_specs() -> None:
    row = _sample_row()
    # Even if an LLM payload attempts to inject extra price/sku/stock keys,
    # only descriptive/SEO fields are accepted and source numeric/SKU fields win.
    hallucinated_json = json.dumps(
        {
            "short_description": "Składany stolik ze sklejki brzozowej do szyny ModuVan.",
            "description": "Wytrzymały blat roboczy o wymiarach 700x450x18 mm mocowany do szyny.",
            "meta_title": "Stolik składany na szynę ModuVan",
            "meta_description": "Składany stolik kamperowy 700x450x18 mm ze sklejki brzozowej.",
            "sku": "HACKED-SKU",
            "price_pln": "1.00",
            "stock_qty": 9999,
            "weight_kg": "0.1",
        }
    )
    fake_client = _FakeGenAiClient(hallucinated_json)
    enricher = GeminiSeoEnricher(client=fake_client, use_ai=True)

    enriched = enricher.enrich_row(row)

    assert len(fake_client.interactions.calls) == 1
    call = fake_client.interactions.calls[0]
    assert call["model"] == "gemini-3.5-flash-lite"
    assert call["store"] is False
    assert call["response_format"]["type"] == "text"
    assert call["response_format"]["mime_type"] == "application/json"

    # Hard boundary: SKU, price, stock, and technical specs come strictly from source row.
    assert enriched.source.sku == "MV-SYNC-TABLE-01"
    assert enriched.source.price_pln == Decimal("890.00")
    assert enriched.source.stock_qty == 14
    assert enriched.source.weight_kg == Decimal("6.5")
    assert enriched.source.dimensions_mm == "700x450x18"
    assert enriched.source.material == "Sklejka brzozowa 15 mm"

    payload = enriched.to_woo_payload(status="publish")
    assert payload["sku"] == "MV-SYNC-TABLE-01"
    assert payload["regular_price"] == "890.00"
    assert payload["stock_quantity"] == 14
    assert payload["weight"] == "6.5"
    assert "Składany stolik" in payload["short_description"]


def test_deterministic_fallback_without_api_key() -> None:
    row = _sample_row()
    enricher = GeminiSeoEnricher(client=None, use_ai=False)

    enriched = enricher.enrich_row(row)

    assert enriched.source.sku == "MV-SYNC-TABLE-01"
    assert enriched.source.price_pln == Decimal("890.00")
    assert enriched.seo.meta_title == "Stolik składany na szynę ModuVan"
    assert "Sklejka brzozowa 15 mm" in enriched.seo.description
