"""Capture the 30 bake-off websites using Firecrawl v2 /scrape."""

from __future__ import annotations

import argparse
import gzip
import io
import json
import sys
import time
from pathlib import Path
from typing import Any

import requests
from PIL import Image

from lib import CAPTURES_DIR, get_env, load_manifest, load_sites, save_manifest

FIRECRAWL_API = "https://api.firecrawl.dev/v2/scrape"
MAX_FULL_HEIGHT = 12000


def download_image(url_or_data: str) -> Image.Image:
    if url_or_data.startswith("data:image/"):
        import base64

        _, b64 = url_or_data.split(",", 1)
        return Image.open(io.BytesIO(base64.b64decode(b64)))
    r = requests.get(url_or_data, timeout=60)
    r.raise_for_status()
    return Image.open(io.BytesIO(r.content))


def scrape_site(site: dict[str, str], api_key: str) -> dict[str, Any]:
    payload = {
        "url": site["url"],
        "formats": [
            "rawHtml",
            "branding",
            {
                "type": "screenshot",
                "fullPage": True,
                "viewport": {"width": 1440, "height": 900},
            },
        ],
        "waitFor": 2500,
        "actions": [
            {
                "type": "screenshot",
                "fullPage": False,
                "viewport": {"width": 1440, "height": 900},
            }
        ],
    }

    t0 = time.monotonic()
    for attempt in range(4):
        r = requests.post(
            FIRECRAWL_API,
            headers={
                "Authorization": f"Bearer {api_key}",
                "Content-Type": "application/json",
            },
            json=payload,
            timeout=120,
        )
        if r.status_code == 429:
            wait = int(r.headers.get("Retry-After", 10 * (attempt + 1)))
            time.sleep(min(wait, 30))
            continue
        break

    latency = time.monotonic() - t0
    if r.status_code != 200:
        raise RuntimeError(f"Firecrawl HTTP {r.status_code}: {r.text[:400]}")

    res = r.json()
    if not res.get("success", True):
        raise RuntimeError(f"Firecrawl error: {json.dumps(res)[:400]}")

    data = res.get("data") or {}
    slug = site["slug"]

    # Extract fold and full screenshots
    full_url = data.get("screenshot")
    action_shots = (data.get("actions") or {}).get("screenshots") or []
    fold_url = action_shots[0] if action_shots else None

    if not full_url and not fold_url:
        raise RuntimeError(f"No screenshots returned. Keys: {list(data.keys())}")

    full_img = download_image(full_url) if full_url else None
    fold_img = download_image(fold_url) if fold_url else None

    # Fallback: if fold missing, crop top 1440x900 of full_img
    if fold_img is None and full_img is not None:
        fold_img = full_img.crop((0, 0, min(1440, full_img.width), min(900, full_img.height)))
    if full_img is None and fold_img is not None:
        full_img = fold_img

    # Enforce fold exact 1440x900 (or crop/resize if needed)
    if fold_img.size != (1440, 900):
        if fold_img.width != 1440:
            new_h = max(1, int(fold_img.height * (1440 / fold_img.width)))
            fold_img = fold_img.resize((1440, new_h), Image.LANCZOS)
        if fold_img.height > 900:
            fold_img = fold_img.crop((0, 0, 1440, 900))

    # Enforce full cap 12,000 px
    orig_full_size = full_img.size
    full_truncated = False
    if full_img.height > MAX_FULL_HEIGHT:
        full_img = full_img.crop((0, 0, full_img.width, MAX_FULL_HEIGHT))
        full_truncated = True

    CAPTURES_DIR.mkdir(parents=True, exist_ok=True)
    fold_png = CAPTURES_DIR / f"{slug}-fold.png"
    full_png = CAPTURES_DIR / f"{slug}-full.png"
    fold_webp = CAPTURES_DIR / f"{slug}-fold.webp"
    full_webp = CAPTURES_DIR / f"{slug}-full.webp"
    thumb_webp = CAPTURES_DIR / f"{slug}-thumb.webp"
    html_gz = CAPTURES_DIR / f"{slug}.html.gz"
    branding_json = CAPTURES_DIR / f"{slug}-branding.json"

    fold_img.save(fold_png, format="PNG", optimize=True)
    full_img.save(full_png, format="PNG", optimize=True)
    fold_img.save(fold_webp, format="WEBP", quality=82)
    full_img.save(full_webp, format="WEBP", quality=82)

    thumb_h = max(1, int(fold_img.height * (480 / fold_img.width)))
    fold_img.resize((480, thumb_h), Image.LANCZOS).save(thumb_webp, format="WEBP", quality=82)

    raw_html = data.get("rawHtml") or ""
    with gzip.open(html_gz, "wt", encoding="utf-8") as f:
        f.write(raw_html)

    branding = data.get("branding")
    branding_json.write_text(
        json.dumps(branding, indent=2, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )

    meta = data.get("metadata") or {}
    return {
        "id": int(site["id"]),
        "slug": slug,
        "name": site["name"],
        "url": site["url"],
        "final_url": meta.get("sourceURL") or meta.get("url") or site["url"],
        "expected_visual_style": site["expected_visual_style"],
        "gallery_source": site["gallery_source"],
        "captured_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "status_code": meta.get("statusCode"),
        "title": meta.get("title"),
        "latency_s": round(latency, 2),
        "fold_size": list(fold_img.size),
        "full_size": list(full_img.size),
        "orig_full_size": list(orig_full_size),
        "full_truncated": full_truncated,
        "has_fold_action": bool(fold_url),
        "has_branding": bool(branding),
        "raw_html_bytes": len(raw_html.encode("utf-8")),
        "raw_html_gz_bytes": html_gz.stat().st_size,
        "fold_png_bytes": fold_png.stat().st_size,
        "fold_webp_bytes": fold_webp.stat().st_size,
        "full_webp_bytes": full_webp.stat().st_size,
        "files": {
            "fold_png": fold_png.name,
            "full_png": full_png.name,
            "fold_webp": fold_webp.name,
            "full_webp": full_webp.name,
            "thumb_webp": thumb_webp.name,
            "html_gz": html_gz.name,
            "branding": branding_json.name,
        },
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--slug", help="Capture only a single site slug")
    parser.add_argument("--force", action="store_true", help="Re-capture even if already in manifest")
    args = parser.parse_args()

    api_key = get_env("FIRECRAWL_API_KEY")
    sites = load_sites()
    manifest = load_manifest()

    if args.slug:
        sites = [s for s in sites if s["slug"] == args.slug]
        if not sites:
            print(f"Slug not found: {args.slug}", file=sys.stderr)
            return 1

    errors = 0
    for site in sites:
        slug = site["slug"]
        existing = manifest["sites"].get(slug)
        if existing and not existing.get("error") and not args.force:
            print(f"[SKIP] {slug} (already captured)")
            continue

        print(f"[CAPTURE] {site['id']}/30 {slug} ({site['url']}) ...", flush=True)
        try:
            entry = scrape_site(site, api_key)
            manifest["sites"][slug] = entry
            save_manifest(manifest)
            print(
                f"  OK status={entry['status_code']} fold={entry['fold_size']} "
                f"full={entry['full_size']} action={entry['has_fold_action']} "
                f"branding={entry['has_branding']} {entry['latency_s']}s",
                flush=True,
            )
        except Exception as e:
            errors += 1
            manifest["sites"][slug] = {
                "id": int(site["id"]),
                "slug": slug,
                "url": site["url"],
                "error": str(e),
                "captured_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            }
            save_manifest(manifest)
            print(f"  ERR: {e}", file=sys.stderr, flush=True)

    return 1 if errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
