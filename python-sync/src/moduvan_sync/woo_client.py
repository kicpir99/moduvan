"""WooCommerce REST API v3 client supporting idempotent SKU upserts."""

from __future__ import annotations

import os
from typing import Any

import requests


class WooCommerceClient:
    """Thin HTTP client for WooCommerce REST API v3."""

    def __init__(
        self,
        base_url: str | None = None,
        auth: tuple[str, str] | None = None,
        timeout: int = 15,
    ) -> None:
        self.base_url = (base_url or os.getenv("WOO_BASE_URL", "http://localhost:8080")).rstrip("/")
        self.timeout = timeout
        self.session = requests.Session()
        self.session.headers.update({"Accept": "application/json", "Content-Type": "application/json"})

        if auth is not None:
            self.session.auth = auth
        else:
            app_user = os.getenv("WOO_AUTH_USER", "").strip()
            app_pass = os.getenv("WOO_AUTH_APP_PASSWORD", "").strip()
            ck = os.getenv("WOO_CONSUMER_KEY", "").strip()
            cs = os.getenv("WOO_CONSUMER_SECRET", "").strip()
            if app_user and app_pass:
                self.session.auth = (app_user, app_pass)
            elif ck and cs:
                self.session.auth = (ck, cs)

        self._category_cache: dict[str, int] = {}

    def has_credentials(self) -> bool:
        return self.session.auth is not None

    def _require_auth(self) -> None:
        if not self.has_credentials():
            raise RuntimeError(
                "Missing WooCommerce API credentials. Set WOO_AUTH_USER and WOO_AUTH_APP_PASSWORD "
                "(or WOO_CONSUMER_KEY and WOO_CONSUMER_SECRET)."
            )

    def _api(self, path: str) -> str:
        return f"{self.base_url}/wp-json/wc/v3/{path.lstrip('/')}"

    def find_by_sku(self, sku: str) -> dict[str, Any] | None:
        self._require_auth()
        resp = self.session.get(
            self._api("products"),
            params={"sku": sku, "status": "any", "per_page": 10},
            timeout=self.timeout,
        )
        resp.raise_for_status()
        items = resp.json()
        if not isinstance(items, list):
            return None
        target = sku.strip().lower()
        for item in items:
            if str(item.get("sku", "")).strip().lower() == target:
                return item
        return None

    def ensure_category(self, name: str) -> int | None:
        self._require_auth()
        clean = name.strip()
        if not clean:
            return None
        if clean in self._category_cache:
            return self._category_cache[clean]

        resp = self.session.get(
            self._api("products/categories"),
            params={"search": clean, "per_page": 20},
            timeout=self.timeout,
        )
        resp.raise_for_status()
        for cat in resp.json():
            if str(cat.get("name", "")).strip().lower() == clean.lower():
                cid = int(cat["id"])
                self._category_cache[clean] = cid
                return cid

        created = self.session.post(
            self._api("products/categories"),
            json={"name": clean},
            timeout=self.timeout,
        )
        created.raise_for_status()
        cid = int(created.json()["id"])
        self._category_cache[clean] = cid
        return cid

    def create_product(self, payload: dict[str, Any]) -> dict[str, Any]:
        self._require_auth()
        resp = self.session.post(self._api("products"), json=payload, timeout=self.timeout)
        resp.raise_for_status()
        return resp.json()

    def update_product(self, product_id: int, payload: dict[str, Any]) -> dict[str, Any]:
        self._require_auth()
        resp = self.session.put(self._api(f"products/{product_id}"), json=payload, timeout=self.timeout)
        resp.raise_for_status()
        return resp.json()

    def delete_product(self, product_id: int, force: bool = True) -> dict[str, Any]:
        self._require_auth()
        resp = self.session.delete(
            self._api(f"products/{product_id}"),
            params={"force": "true" if force else "false"},
            timeout=self.timeout,
        )
        resp.raise_for_status()
        return resp.json()
