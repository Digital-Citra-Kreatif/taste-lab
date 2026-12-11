"""Shared utilities for the Taste Lab W3 model bake-off."""

from __future__ import annotations

import base64
import csv
import gzip
import io
import json
import os
import threading
import time
from pathlib import Path
from typing import Any

import requests
from PIL import Image

ROOT = Path(__file__).resolve().parent
CAPTURES_DIR = ROOT / "captures"
RESULTS_DIR = ROOT / "results"
ENV_PATH = ROOT / ".env"
SPEND_LOG = RESULTS_DIR / "spend.jsonl"

HARD_BUDGET_USD = 5.00
_SPEND_LOCK = threading.Lock()


class BudgetExceededError(RuntimeError):
    """Raised when cumulative OpenRouter spend reaches the hard budget cap."""


def load_env() -> dict[str, str]:
    env: dict[str, str] = {}
    if ENV_PATH.exists():
        for line in ENV_PATH.read_text().splitlines():
            line = line.strip()
            if not line or line.startswith("#") or "=" not in line:
                continue
            k, v = line.split("=", 1)
            env[k.strip()] = v.strip().strip('"').strip("'")
    return env


def get_env(name: str) -> str:
    val = os.environ.get(name) or load_env().get(name)
    if not val:
        raise RuntimeError(f"Missing required environment variable: {name}")
    return val


def load_sites() -> list[dict[str, str]]:
    with (ROOT / "sites.csv").open(newline="", encoding="utf-8") as f:
        return list(csv.DictReader(f))


def load_manifest() -> dict[str, Any]:
    path = CAPTURES_DIR / "manifest.json"
    if not path.exists():
        return {"sites": {}}
    return json.loads(path.read_text(encoding="utf-8"))


def save_manifest(manifest: dict[str, Any]) -> None:
    CAPTURES_DIR.mkdir(parents=True, exist_ok=True)
    (CAPTURES_DIR / "manifest.json").write_text(
        json.dumps(manifest, indent=2, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )


def total_spend() -> float:
    if not SPEND_LOG.exists():
        return 0.0
    total = 0.0
    with SPEND_LOG.open(encoding="utf-8") as f:
        for line in f:
            line = line.strip()
            if not line:
                continue
            try:
                rec = json.loads(line)
                total += float(rec.get("cost_usd") or 0.0)
            except Exception:
                pass
    return total


def check_budget() -> float:
    spent = total_spend()
    if spent >= HARD_BUDGET_USD:
        raise BudgetExceededError(
            f"Hard budget cap reached: ${spent:.4f} >= ${HARD_BUDGET_USD:.2f}"
        )
    return spent


def log_spend(
    *,
    step: str,
    site_slug: str,
    model: str,
    endpoint: str,
    input_tokens: int = 0,
    output_tokens: int = 0,
    cost_usd: float = 0.0,
    latency_s: float = 0.0,
    status: int = 200,
    attempts: int = 1,
    rate_limit_429s: int = 0,
    error: str | None = None,
) -> float:
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    rec = {
        "ts": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "step": step,
        "site": site_slug,
        "model": model,
        "endpoint": endpoint,
        "input_tokens": input_tokens,
        "output_tokens": output_tokens,
        "cost_usd": float(cost_usd or 0.0),
        "latency_s": round(latency_s, 3),
        "status": status,
        "attempts": attempts,
        "rate_limit_429s": rate_limit_429s,
        "error": error,
    }
    with _SPEND_LOCK:
        with SPEND_LOG.open("a", encoding="utf-8") as f:
            f.write(json.dumps(rec) + "\n")
    return total_spend()


def image_to_data_url(
    path: Path,
    *,
    fmt: str = "png",
    max_width: int | None = None,
    max_height: int | None = None,
    jpeg_quality: int = 85,
) -> str:
    """Load an image file, optionally resize/cap dimensions, and return a base64 data URL."""
    img = Image.open(path)
    if fmt.lower() in ("jpg", "jpeg") and img.mode in ("RGBA", "P", "LA"):
        bg = Image.new("RGB", img.size, (255, 255, 255))
        if img.mode == "P":
            img = img.convert("RGBA")
        bg.paste(img, mask=img.split()[-1] if "A" in img.mode else None)
        img = bg

    w, h = img.size
    if max_height and h > max_height:
        # Proportional scale if requested width cap, otherwise crop or scale
        if max_width and w > max_width:
            scale = min(max_width / w, max_height / h)
            img = img.resize((max(1, int(w * scale)), max(1, int(h * scale))), Image.LANCZOS)
        else:
            scale = max_height / h
            img = img.resize((max(1, int(w * scale)), max_height), Image.LANCZOS)
    elif max_width and w > max_width:
        scale = max_width / w
        img = img.resize((max_width, max(1, int(h * scale))), Image.LANCZOS)

    buf = io.BytesIO()
    if fmt.lower() in ("jpg", "jpeg"):
        if img.mode != "RGB":
            img = img.convert("RGB")
        img.save(buf, format="JPEG", quality=jpeg_quality, optimize=True)
        mime = "image/jpeg"
    elif fmt.lower() == "webp":
        img.save(buf, format="WEBP", quality=jpeg_quality)
        mime = "image/webp"
    else:
        img.save(buf, format="PNG", optimize=True)
        mime = "image/png"

    b64 = base64.b64encode(buf.getvalue()).decode("ascii")
    return f"data:{mime};base64,{b64}"


def openrouter_post(
    endpoint: str,
    payload: dict[str, Any],
    *,
    step: str,
    site_slug: str,
    timeout: int = 120,
    max_retries: int = 3,
) -> tuple[dict[str, Any], float, int]:
    """Call an OpenRouter endpoint with budget guard, retry on 429/5xx, and spend logging."""
    check_budget()
    key = get_env("OPENROUTER_API_KEY")
    url = f"https://openrouter.ai{endpoint}"
    headers = {
        "Authorization": f"Bearer {key}",
        "Content-Type": "application/json",
        "HTTP-Referer": "https://taste-lab.local",
        "X-Title": "Taste Lab W3 Bakeoff",
    }

    last_err = None
    last_status = 0
    rate_limit_429s = 0
    t0 = time.monotonic()
    for attempt in range(max_retries):
        check_budget()
        t_call = time.monotonic()
        try:
            resp = requests.post(url, headers=headers, json=payload, timeout=timeout)
            latency = time.monotonic() - t_call
            last_status = resp.status_code
            if resp.status_code == 429:
                rate_limit_429s += 1
            if resp.status_code == 200:
                data = resp.json()
                usage = data.get("usage") or {}
                in_tok = int(usage.get("prompt_tokens") or usage.get("input_tokens") or 0)
                out_tok = int(usage.get("completion_tokens") or usage.get("output_tokens") or 0)
                cost = float(usage.get("cost") or 0.0)
                log_spend(
                    step=step,
                    site_slug=site_slug,
                    model=payload.get("model", ""),
                    endpoint=endpoint,
                    input_tokens=in_tok,
                    output_tokens=out_tok,
                    cost_usd=cost,
                    latency_s=latency,
                    status=200,
                    attempts=attempt + 1,
                    rate_limit_429s=rate_limit_429s,
                )
                data["_bakeoff_meta"] = {
                    "attempts": attempt + 1,
                    "rate_limit_429s": rate_limit_429s,
                    "latency_s": round(latency, 3),
                }
                return data, latency, 200

            err_body = resp.text[:500]
            last_err = f"HTTP {resp.status_code}: {err_body}"
            if resp.status_code in (429, 500, 502, 503, 504) and attempt < max_retries - 1:
                retry_after = resp.headers.get("Retry-After")
                wait_s = int(retry_after) if retry_after and retry_after.isdigit() else 2 ** (attempt + 1)
                wait_s = min(wait_s, 15)
                time.sleep(wait_s)
                continue

            log_spend(
                step=step,
                site_slug=site_slug,
                model=payload.get("model", ""),
                endpoint=endpoint,
                cost_usd=0.0,
                latency_s=latency,
                status=resp.status_code,
                attempts=attempt + 1,
                rate_limit_429s=rate_limit_429s,
                error=last_err,
            )
            raise RuntimeError(last_err)
        except requests.RequestException as e:
            latency = time.monotonic() - t_call
            last_err = f"RequestException: {e}"
            if attempt < max_retries - 1:
                time.sleep(2 ** (attempt + 1))
                continue
            log_spend(
                step=step,
                site_slug=site_slug,
                model=payload.get("model", ""),
                endpoint=endpoint,
                cost_usd=0.0,
                latency_s=time.monotonic() - t0,
                status=last_status or 0,
                attempts=attempt + 1,
                rate_limit_429s=rate_limit_429s,
                error=last_err,
            )
            raise RuntimeError(last_err) from e

    raise RuntimeError(last_err or "Unknown OpenRouter error")
