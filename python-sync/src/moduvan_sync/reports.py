"""CSV reporting utilities for rejected spreadsheet rows."""

from __future__ import annotations

import csv
import json
from pathlib import Path

from moduvan_sync.models import RejectedRow


def write_rejected_csv(rejected: list[RejectedRow], path: Path) -> None:
    """Write rejected rows with field-level validation messages to UTF-8 CSV."""
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.DictWriter(
            handle,
            fieldnames=["row_number", "sku", "error_field", "error_message", "raw_values"],
        )
        writer.writeheader()
        for row in rejected:
            writer.writerow(
                {
                    "row_number": row.row_number,
                    "sku": row.sku,
                    "error_field": row.error_field,
                    "error_message": row.error_message,
                    "raw_values": json.dumps(row.raw_values, ensure_ascii=False, default=str),
                }
            )
