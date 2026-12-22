"""Command-line entry point for moduvan-catalog-sync."""

from __future__ import annotations

import argparse
import json
import os
import sys
from pathlib import Path
from typing import Literal

from moduvan_sync.sync_service import run_sync
from moduvan_sync.woo_client import WooCommerceClient


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        prog="moduvan-sync",
        description="Synchronize an Excel (.xlsx) catalog to WooCommerce REST API v3 and export GMC XML.",
    )
    parser.add_argument("--input", required=True, type=Path, help="Path to source .xlsx catalog.")

    mode_group = parser.add_mutually_exclusive_group()
    mode_group.add_argument("--dry-run", action="store_true", help="Validate and report plan without writing.")
    mode_group.add_argument("--pilot", action="store_true", help="Create drafts, update existing drafts, and skip other products.")
    mode_group.add_argument("--sync", action="store_true", help="Full idempotent sync by SKU (published).")
    parser.add_argument("--check-remote", action="store_true", help="With --dry-run, query WooCommerce REST API for existing SKUs (read-only).")

    parser.add_argument("--enrich-ai", action="store_true", help="Use Gemini API for descriptions/SEO when GEMINI_API_KEY is set.")
    parser.add_argument("--rejected-csv", type=Path, default=None, help="Output CSV path for rejected rows.")
    parser.add_argument("--export-xml", type=Path, default=None, help="Output XML path for Google Merchant Center feed.")
    parser.add_argument(
        "--base-url",
        default=os.getenv("WOO_BASE_URL", "http://localhost:8080"),
        help="WordPress/WooCommerce base URL.",
    )
    return parser


def main(argv: list[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)

    mode: Literal["dry-run", "pilot", "sync"] = "dry-run"
    if args.pilot:
        mode = "pilot"
    elif args.sync:
        mode = "sync"

    client = None
    if mode != "dry-run" or args.check_remote:
        client = WooCommerceClient(base_url=args.base_url)

    try:
        summary = run_sync(
            input_xlsx=args.input,
            mode=mode,
            woo_client=client,
            use_ai=args.enrich_ai,
            rejected_csv=args.rejected_csv,
            export_xml=args.export_xml,
            base_url=args.base_url,
        )
    except Exception as exc:
        print(json.dumps({"error": str(exc)}, ensure_ascii=False), file=sys.stderr)
        return 1

    print(summary.model_dump_json(indent=2))
    if summary.xml_errors:
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
