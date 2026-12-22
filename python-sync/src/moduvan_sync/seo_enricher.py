"""Gemini SEO & description enricher using the google-genai Interactions API."""

from __future__ import annotations

import os
from typing import Any

from google import genai

from moduvan_sync.models import EnrichedProduct, ProductRow, SeoEnrichment


class GeminiSeoEnricher:
    """Enriches only descriptive/SEO fields while preserving SKU, price, stock, and specs."""

    MODEL_NAME = "gemini-3.5-flash-lite"

    def __init__(
        self,
        client: Any | None = None,
        use_ai: bool = False,
        api_key: str | None = None,
    ) -> None:
        self.use_ai = use_ai
        if client is not None:
            self._client = client
        elif use_ai:
            resolved_key = api_key or os.getenv("GEMINI_API_KEY", "").strip()
            self._client = genai.Client(api_key=resolved_key) if resolved_key else None
        else:
            self._client = None

    def enrich_row(self, row: ProductRow) -> EnrichedProduct:
        """Return an EnrichedProduct with source facts untouched and SEO copy populated."""
        if self.use_ai and self._client is not None:
            seo = self._call_gemini(row)
            if seo is not None:
                return EnrichedProduct(source=row, seo=seo)

        return EnrichedProduct(source=row, seo=self._deterministic_seo(row))

    def _call_gemini(self, row: ProductRow) -> SeoEnrichment | None:
        prompt = (
            "Przygotuj zwięzłe, rzemieślnicze opisy produktu ModuVan po polsku na podstawie poniższych faktów. "
            "Nie wymyślaj parametrów ani cen; użyj podanych wymiarów i materiału.\n"
            f"Nazwa: {row.name}\n"
            f"Kategoria: {row.category}\n"
            f"Wymiary (mm): {row.dimensions_mm}\n"
            f"Materiał: {row.material}\n"
            f"Masa (kg): {row.weight_kg}\n"
            f"Istniejący opis: {row.description or 'brak'}"
        )

        try:
            interaction = self._client.interactions.create(
                model=self.MODEL_NAME,
                system_instruction=(
                    "Jesteś redaktorem technicznym polskiej pracowni zabudów kamperów ModuVan. "
                    "Zwracaj wyłącznie JSON z polami: short_description, description, meta_title, meta_description."
                ),
                input=prompt,
                store=False,
                response_format={
                    "type": "text",
                    "mime_type": "application/json",
                    "schema": SeoEnrichment.model_json_schema(),
                },
            )
            if not interaction.output_text:
                return None
            return SeoEnrichment.model_validate_json(interaction.output_text)
        except Exception:
            return None

    @staticmethod
    def _deterministic_seo(row: ProductRow) -> SeoEnrichment:
        short = row.short_description.strip() or (
            f"{row.name} ({row.dimensions_mm} mm, {row.material}) do zabudów kamperów ModuVan."
        )
        full = row.description.strip() or (
            f"{row.name}. Materiał: {row.material}. "
            f"Wymiary: {row.dimensions_mm} mm, masa własna: {row.weight_kg} kg. "
            "Element systemu zabudów modułowych ModuVan."
        )
        meta_title = row.name[:70]
        meta_desc = short[:165]
        return SeoEnrichment(
            short_description=short[:400],
            description=full[:2000],
            meta_title=meta_title,
            meta_description=meta_desc,
        )
