from pathlib import Path

from openpyxl import Workbook

from moduvan_sync.sync_service import run_sync


class _InMemoryWooClient:
    def __init__(self) -> None:
        self.products_by_id: dict[int, dict] = {}
        self.next_id = 100
        self.categories: dict[str, int] = {"Akcesoria": 10}
        self.create_calls = 0
        self.update_calls = 0

    def find_by_sku(self, sku: str) -> dict | None:
        for prod in self.products_by_id.values():
            if prod.get("sku") == sku:
                return prod
        return None

    def ensure_category(self, name: str) -> int | None:
        if name not in self.categories:
            self.categories[name] = len(self.categories) + 10
        return self.categories[name]

    def create_product(self, payload: dict) -> dict:
        self.create_calls += 1
        pid = self.next_id
        self.next_id += 1
        rec = dict(payload)
        rec["id"] = pid
        self.products_by_id[pid] = rec
        return rec

    def update_product(self, product_id: int, payload: dict) -> dict:
        self.update_calls += 1
        rec = dict(self.products_by_id[product_id])
        rec.update(payload)
        self.products_by_id[product_id] = rec
        return rec


def _write_two_product_xlsx(path: Path) -> None:
    wb = Workbook()
    ws = wb.active
    ws.append(
        [
            "sku",
            "name",
            "price_pln",
            "stock_qty",
            "category",
            "weight_kg",
            "dimensions_mm",
            "material",
            "short_description",
            "description",
            "shipping_class",
        ]
    )
    ws.append(["MV-SYNC-A", "Produkt A", "120.00", 5, "Akcesoria", "1.2", "200x100x20", "Aluminium", "", "", "paczka"])
    ws.append(["MV-SYNC-B", "Produkt B", "340.00", 8, "Akcesoria", "3.4", "400x300x40", "Sklejka", "", "", "paczka"])
    wb.save(path)


def test_dry_run_makes_zero_writes(tmp_path: Path) -> None:
    xlsx = tmp_path / "two.xlsx"
    _write_two_product_xlsx(xlsx)
    client = _InMemoryWooClient()

    summary = run_sync(input_xlsx=xlsx, mode="dry-run", woo_client=client)

    assert summary.valid_count == 2
    assert summary.rejected_count == 0
    assert client.create_calls == 0
    assert client.update_calls == 0
    assert len(client.products_by_id) == 0
    assert [a.action for a in summary.actions] == ["would_create", "would_create"]


def test_pilot_creates_drafts_only(tmp_path: Path) -> None:
    xlsx = tmp_path / "two.xlsx"
    _write_two_product_xlsx(xlsx)
    client = _InMemoryWooClient()

    summary = run_sync(input_xlsx=xlsx, mode="pilot", woo_client=client)

    assert summary.created == 2
    assert summary.updated == 0
    assert len(client.products_by_id) == 2
    assert all(p["status"] == "draft" for p in client.products_by_id.values())


def test_pilot_skips_published_products_and_updates_drafts(tmp_path: Path) -> None:
    xlsx = tmp_path / "two.xlsx"
    _write_two_product_xlsx(xlsx)
    client = _InMemoryWooClient()
    published = client.create_product({"sku": "MV-SYNC-A", "status": "publish", "regular_price": "99.00"})
    draft = client.create_product({"sku": "MV-SYNC-B", "status": "draft", "regular_price": "99.00"})

    summary = run_sync(input_xlsx=xlsx, mode="pilot", woo_client=client)

    assert (summary.created, summary.updated, summary.skipped) == (0, 1, 1)
    assert [(a.action, a.status) for a in summary.actions] == [("skipped", "publish"), ("updated", "draft")]
    assert client.update_calls == 1
    assert client.products_by_id[published["id"]] == published
    assert client.products_by_id[draft["id"]]["status"] == "draft"
    assert client.products_by_id[draft["id"]]["regular_price"] == "340.00"


def test_sync_twice_is_idempotent_by_sku(tmp_path: Path) -> None:
    xlsx = tmp_path / "two.xlsx"
    _write_two_product_xlsx(xlsx)
    client = _InMemoryWooClient()

    first = run_sync(input_xlsx=xlsx, mode="sync", woo_client=client)
    assert first.created == 2
    assert first.updated == 0
    assert len(client.products_by_id) == 2

    second = run_sync(input_xlsx=xlsx, mode="sync", woo_client=client)
    assert second.created == 0
    assert second.updated == 2
    assert len(client.products_by_id) == 2
    assert all(p["status"] == "publish" for p in client.products_by_id.values())


def test_woo_client_requires_credentials(monkeypatch) -> None:
    import pytest
    from moduvan_sync.woo_client import WooCommerceClient

    for var in ("WOO_AUTH_USER", "WOO_AUTH_APP_PASSWORD", "WOO_CONSUMER_KEY", "WOO_CONSUMER_SECRET"):
        monkeypatch.delenv(var, raising=False)

    client = WooCommerceClient(base_url="http://localhost:8080")
    assert client.has_credentials() is False
    with pytest.raises(RuntimeError, match="Missing WooCommerce API credentials"):
        client.find_by_sku("MV-SYNC-TABLE-01")
