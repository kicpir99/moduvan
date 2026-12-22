"""Excel (.xlsx) reader with Pydantic v2 validation and duplicate SKU detection."""

from __future__ import annotations

from pathlib import Path
from typing import Any

from openpyxl import load_workbook
from pydantic import ValidationError

from moduvan_sync.models import ProductRow, RejectedRow


def read_catalog_xlsx(path: Path) -> tuple[list[ProductRow], list[RejectedRow]]:
    """Load an Excel workbook and partition rows into valid ProductRows and RejectedRows."""
    wb = load_workbook(filename=path, read_only=True, data_only=True)
    try:
        ws = wb.active
        rows_iter = ws.iter_rows(values_only=True)
        try:
            header_row = next(rows_iter)
        except StopIteration:
            return [], []

        headers = [str(col).strip().lower() if col is not None else "" for col in header_row]
        valid: list[ProductRow] = []
        rejected: list[RejectedRow] = []
        seen_skus: set[str] = set()

        for row_idx, values in enumerate(rows_iter, start=2):
            if values is None or all(v is None or str(v).strip() == "" for v in values):
                continue

            raw: dict[str, Any] = {}
            for idx, header in enumerate(headers):
                if not header:
                    continue
                val = values[idx] if idx < len(values) else None
                if val is None and header in {"short_description", "description", "image_url"}:
                    val = ""
                elif header in {"short_description", "description", "image_url", "sku", "name", "category", "dimensions_mm", "material", "shipping_class"} and val is not None:
                    val = str(val)
                raw[header] = val

            sku_preview = str(raw.get("sku") or "").strip()
            try:
                model = ProductRow.model_validate(raw)
            except ValidationError as exc:
                first_err = exc.errors()[0]
                field = ".".join(str(part) for part in first_err.get("loc", ())) or "row"
                rejected.append(
                    RejectedRow(
                        row_number=row_idx,
                        sku=sku_preview,
                        error_field=field,
                        error_message=first_err.get("msg", "Validation error"),
                        raw_values=raw,
                    )
                )
                continue

            sku_key = model.sku.upper()
            if sku_key in seen_skus:
                rejected.append(
                    RejectedRow(
                        row_number=row_idx,
                        sku=model.sku,
                        error_field="sku",
                        error_message=f"Duplicate SKU in spreadsheet: {model.sku}",
                        raw_values=raw,
                    )
                )
                continue

            seen_skus.add(sku_key)
            valid.append(model)

        return valid, rejected
    finally:
        wb.close()
