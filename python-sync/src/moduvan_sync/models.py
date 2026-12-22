"""Pydantic v2 models for Excel catalog rows, AI SEO enrichment, and WooCommerce payloads."""

from __future__ import annotations

from decimal import Decimal
from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator


class ProductRow(BaseModel):
    """Authoritative product row parsed from the source Excel spreadsheet."""

    model_config = ConfigDict(str_strip_whitespace=True)

    sku: str = Field(min_length=1, max_length=64)
    name: str = Field(min_length=1, max_length=200)
    price_pln: Decimal = Field(gt=Decimal("0"))
    stock_qty: int = Field(ge=0)
    category: str = Field(default="Akcesoria", min_length=1, max_length=100)
    weight_kg: Decimal = Field(gt=Decimal("0"))
    dimensions_mm: str = Field(min_length=1, max_length=80)
    material: str = Field(min_length=1, max_length=120)
    short_description: str = Field(default="")
    description: str = Field(default="")
    shipping_class: str = Field(default="paczka", min_length=1, max_length=64)
    image_url: str = Field(default="")

    @field_validator("price_pln", "weight_kg", mode="before")
    @classmethod
    def normalize_decimal_comma(cls, value: Any) -> Any:
        if isinstance(value, str):
            return value.strip().replace(" ", "").replace(",", ".")
        return value

    @field_validator("stock_qty", mode="before")
    @classmethod
    def validate_whole_stock_qty(cls, value: Any) -> Any:
        if isinstance(value, bool):
            raise ValueError("stock_qty must be a whole number.")
        if isinstance(value, int):
            return value
        if isinstance(value, float):
            if not value.is_integer():
                raise ValueError("stock_qty must be a whole number.")
            return int(value)
        if isinstance(value, str):
            clean = value.strip()
            if not clean:
                raise ValueError("stock_qty cannot be empty.")
            if "," in clean or "." in clean:
                raise ValueError("stock_qty must be a whole number.")
            return int(clean)
        return value

    @field_validator("sku")
    @classmethod
    def normalize_sku(cls, value: str) -> str:
        clean = value.strip()
        if not clean:
            raise ValueError("SKU cannot be empty.")
        return clean


class SeoEnrichment(BaseModel):
    """Descriptive and SEO-only fields allowed from the Gemini enrichment step."""

    model_config = ConfigDict(extra="ignore", str_strip_whitespace=True)

    short_description: str = Field(min_length=1, max_length=400)
    description: str = Field(min_length=1, max_length=2000)
    meta_title: str = Field(min_length=1, max_length=70)
    meta_description: str = Field(min_length=1, max_length=170)


class EnrichedProduct(BaseModel):
    """Combines immutable spreadsheet facts with descriptive/SEO copy."""

    source: ProductRow
    seo: SeoEnrichment

    def to_woo_payload(
        self,
        status: Literal["draft", "publish"],
        category_id: int | None = None,
    ) -> dict[str, Any]:
        """Build a WooCommerce REST v3 product payload where SKU, price, stock, and specs come strictly from source."""
        payload: dict[str, Any] = {
            "name": self.source.name,
            "type": "simple",
            "status": status,
            "catalog_visibility": "visible",
            "sku": self.source.sku,
            "regular_price": f"{self.source.price_pln:.2f}",
            "manage_stock": True,
            "stock_quantity": self.source.stock_qty,
            "stock_status": "instock" if self.source.stock_qty > 0 else "outofstock",
            "weight": str(self.source.weight_kg),
            "shipping_class": self.source.shipping_class,
            "short_description": self.seo.short_description,
            "description": self.seo.description,
            "attributes": [
                {
                    "name": "Wymiary (mm)",
                    "visible": True,
                    "variation": False,
                    "options": [self.source.dimensions_mm],
                },
                {
                    "name": "Materiał",
                    "visible": True,
                    "variation": False,
                    "options": [self.source.material],
                },
            ],
            "meta_data": [
                {"key": "_moduvan_seo_title", "value": self.seo.meta_title},
                {"key": "_moduvan_seo_description", "value": self.seo.meta_description},
                {"key": "_moduvan_dimensions_mm", "value": self.source.dimensions_mm},
                {"key": "_moduvan_material", "value": self.source.material},
            ],
        }
        if category_id is not None:
            payload["categories"] = [{"id": category_id}]
        return payload


class RejectedRow(BaseModel):
    """Represents a spreadsheet row rejected during validation or duplicate SKU detection."""

    row_number: int
    sku: str
    error_field: str
    error_message: str
    raw_values: dict[str, Any]


class SyncAction(BaseModel):
    """Single planned or executed synchronization operation for one SKU."""

    sku: str
    name: str
    action: Literal["would_create", "would_update", "created", "updated", "skipped"]
    status: str
    woo_id: int | None = None
    price_pln: str


class SyncSummary(BaseModel):
    """Aggregate result returned by run_sync."""

    mode: Literal["dry-run", "pilot", "sync"]
    valid_count: int
    rejected_count: int
    created: int
    updated: int
    skipped: int = 0
    actions: list[SyncAction]
    xml_path: str | None = None
    xml_errors: list[str] = Field(default_factory=list)
    rejected_csv_path: str | None = None
