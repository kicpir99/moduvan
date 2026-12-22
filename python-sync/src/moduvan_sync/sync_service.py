"""End-to-end catalog synchronization orchestrator."""

from __future__ import annotations

from pathlib import Path
from typing import Any, Literal

from moduvan_sync.excel_reader import read_catalog_xlsx
from moduvan_sync.models import EnrichedProduct, SyncAction, SyncSummary
from moduvan_sync.reports import write_rejected_csv
from moduvan_sync.seo_enricher import GeminiSeoEnricher
from moduvan_sync.woo_client import WooCommerceClient
from moduvan_sync.xml_exporter import export_gmc_xml, validate_gmc_xml


def run_sync(
    input_xlsx: Path,
    mode: Literal["dry-run", "pilot", "sync"] = "dry-run",
    woo_client: Any | None = None,
    use_ai: bool = False,
    rejected_csv: Path | None = None,
    export_xml: Path | None = None,
    base_url: str = "http://localhost:8080",
) -> SyncSummary:
    """Read Excel catalog, enrich descriptions, optionally sync to WooCommerce, and export reports."""
    valid_rows, rejected_rows = read_catalog_xlsx(input_xlsx)

    if rejected_csv is not None:
        write_rejected_csv(rejected_rows, rejected_csv)

    enricher = GeminiSeoEnricher(use_ai=use_ai)
    enriched: list[EnrichedProduct] = [enricher.enrich_row(row) for row in valid_rows]

    actions: list[SyncAction] = []
    live_meta_by_sku: dict[str, dict[str, str]] = {}
    created = 0
    updated = 0
    skipped = 0

    def _capture_live_meta(sku: str, record: dict[str, Any] | None) -> None:
        if not record:
            return
        meta: dict[str, str] = {}
        permalink = str(record.get("permalink") or "").strip()
        if permalink:
            meta["permalink"] = permalink
        images = record.get("images")
        if isinstance(images, list) and images and isinstance(images[0], dict):
            src = str(images[0].get("src") or "").strip()
            if src:
                meta["image_link"] = src
        if meta:
            live_meta_by_sku[sku.upper()] = meta

    if mode == "dry-run":
        for item in enriched:
            existing = woo_client.find_by_sku(item.source.sku) if woo_client is not None else None
            _capture_live_meta(item.source.sku, existing)
            act: Literal["would_create", "would_update"] = "would_update" if existing else "would_create"
            actions.append(
                SyncAction(
                    sku=item.source.sku,
                    name=item.source.name,
                    action=act,
                    status="dry-run",
                    woo_id=int(existing["id"]) if existing else None,
                    price_pln=f"{item.source.price_pln:.2f}",
                )
            )
    else:
        if woo_client is None:
            woo_client = WooCommerceClient(base_url=base_url)

        target_status: Literal["draft", "publish"] = "draft" if mode == "pilot" else "publish"
        for item in enriched:
            existing = woo_client.find_by_sku(item.source.sku)
            if mode == "pilot" and existing is not None and existing.get("status") != "draft":
                _capture_live_meta(item.source.sku, existing)
                skipped += 1
                actions.append(
                    SyncAction(
                        sku=item.source.sku,
                        name=item.source.name,
                        action="skipped",
                        status=existing.get("status") or "unknown",
                        woo_id=int(existing["id"]),
                        price_pln=f"{item.source.price_pln:.2f}",
                    )
                )
                continue

            category_id = woo_client.ensure_category(item.source.category)
            payload = item.to_woo_payload(status=target_status, category_id=category_id)
            if mode == "pilot" and existing is not None:
                # Preserve status if the draft was published after the SKU lookup.
                payload.pop("status")
            if existing is not None:
                res = woo_client.update_product(int(existing["id"]), payload)
                _capture_live_meta(item.source.sku, res)
                updated += 1
                actions.append(
                    SyncAction(
                        sku=item.source.sku,
                        name=item.source.name,
                        action="updated",
                        status=res.get("status") or target_status,
                        woo_id=int(res["id"]),
                        price_pln=f"{item.source.price_pln:.2f}",
                    )
                )
            else:
                res = woo_client.create_product(payload)
                _capture_live_meta(item.source.sku, res)
                created += 1
                actions.append(
                    SyncAction(
                        sku=item.source.sku,
                        name=item.source.name,
                        action="created",
                        status=target_status,
                        woo_id=int(res["id"]),
                        price_pln=f"{item.source.price_pln:.2f}",
                    )
                )

    xml_errors: list[str] = []
    xml_path_str: str | None = None
    if export_xml is not None:
        xml_text = export_gmc_xml(
            enriched,
            base_url=base_url,
            output_path=export_xml,
            live_meta_by_sku=live_meta_by_sku,
        )
        xml_errors = validate_gmc_xml(xml_text)
        xml_path_str = str(export_xml)

    return SyncSummary(
        mode=mode,
        valid_count=len(valid_rows),
        rejected_count=len(rejected_rows),
        created=created,
        updated=updated,
        skipped=skipped,
        actions=actions,
        xml_path=xml_path_str,
        xml_errors=xml_errors,
        rejected_csv_path=str(rejected_csv) if rejected_csv is not None else None,
    )
