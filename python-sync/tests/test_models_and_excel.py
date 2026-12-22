import csv
from decimal import Decimal
from pathlib import Path

from openpyxl import Workbook

from moduvan_sync.excel_reader import read_catalog_xlsx
from moduvan_sync.models import ProductRow
from moduvan_sync.reports import write_rejected_csv


def _make_workbook(path: Path, rows: list[list[object]]) -> None:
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
    for row in rows:
        ws.append(row)
    wb.save(path)


def test_valid_and_rejected_excel_rows_and_csv_report(tmp_path: Path) -> None:
    xlsx_path = tmp_path / "catalog.xlsx"
    _make_workbook(
        xlsx_path,
        [
            [
                "MV-SYNC-01",
                "Stolik ścienny L1",
                "890.00",
                12,
                "Akcesoria",
                "6.5",
                "700x450x18",
                "Sklejka brzozowa",
                "Składany stolik",
                "Opis szczegółowy stolika.",
                "paczka",
            ],
            [
                "",
                "Brak SKU",
                "100",
                5,
                "Akcesoria",
                "1.0",
                "100x100x20",
                "Stal",
                "",
                "",
                "paczka",
            ],
            [
                "MV-BAD-PRICE",
                "Ujemna cena",
                "-50",
                3,
                "Akcesoria",
                "1.0",
                "100x100x20",
                "Stal",
                "",
                "",
                "paczka",
            ],
            [
                "MV-BAD-STOCK",
                "Ujemny stan",
                "150",
                -2,
                "Akcesoria",
                "1.0",
                "100x100x20",
                "Stal",
                "",
                "",
                "paczka",
            ],
            [
                "MV-SYNC-01",
                "Duplikat SKU",
                "910",
                4,
                "Akcesoria",
                "6.5",
                "700x450x18",
                "Sklejka",
                "",
                "",
                "paczka",
            ],
        ],
    )

    valid_rows, rejected_rows = read_catalog_xlsx(xlsx_path)

    assert len(valid_rows) == 1
    assert isinstance(valid_rows[0], ProductRow)
    assert valid_rows[0].sku == "MV-SYNC-01"
    assert valid_rows[0].price_pln == Decimal("890.00")
    assert valid_rows[0].stock_qty == 12

    assert len(rejected_rows) == 4
    csv_path = tmp_path / "rejected.csv"
    write_rejected_csv(rejected_rows, csv_path)

    with csv_path.open("r", encoding="utf-8", newline="") as f:
        reader = list(csv.DictReader(f))

    assert len(reader) == 4
    assert list(reader[0].keys()) == ["row_number", "sku", "error_field", "error_message", "raw_values"]


def test_polish_decimal_comma_fractional_stock_and_case_insensitive_sku(tmp_path: Path) -> None:
    xlsx_path = tmp_path / "edge_cases.xlsx"
    _make_workbook(
        xlsx_path,
        [
            [
                "MV-PL-01",
                "Szyna 1500 mm",
                "299,50",
                "5",
                "Akcesoria",
                "2,4",
                "1500x42x12",
                "Aluminium",
                "",
                "",
                "paczka",
            ],
            [
                "MV-FRAC-STOCK",
                "Ułamkowy stan",
                "120",
                3.9,
                "Akcesoria",
                "1.0",
                "100x100x20",
                "Stal",
                "",
                "",
                "paczka",
            ],
            [
                "mv-pl-01",
                "Duplikat wielkości liter",
                "300",
                2,
                "Akcesoria",
                "2.4",
                "1500x42x12",
                "Aluminium",
                "",
                "",
                "paczka",
            ],
        ],
    )

    valid_rows, rejected_rows = read_catalog_xlsx(xlsx_path)

    assert len(valid_rows) == 1
    assert valid_rows[0].price_pln == Decimal("299.50")
    assert valid_rows[0].weight_kg == Decimal("2.4")
    assert valid_rows[0].stock_qty == 5
    assert len(rejected_rows) == 2
    assert rejected_rows[0].sku == "MV-FRAC-STOCK"
    assert rejected_rows[0].error_field == "stock_qty"
    assert rejected_rows[1].sku == "mv-pl-01"
    assert "Duplicate SKU" in rejected_rows[1].error_message
