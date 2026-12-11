"""Step 4: Run description candidates (SPEC 6.6 step 1) and blind-judge with Opus 5.5."""

from __future__ import annotations

import argparse
import json
import random
import re
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from typing import Any
from urllib.parse import urlparse

from lib import (
    CAPTURES_DIR,
    RESULTS_DIR,
    image_to_data_url,
    load_manifest,
    load_sites,
    openrouter_post,
    total_spend,
)

CANDIDATE_MODELS = [
    "meta/muse-ember-1.1:free",
    "meta/muse-ember",
    "anthropic/claude-haiku-5.5",
    "google/gemini-3.8-flash",
]
JUDGE_MODEL = "anthropic/claude-opus-5.5"
OUT_JSON = RESULTS_DIR / "describe_results.json"

BANNED_VALUE_WORDS = [
    "beautiful",
    "stunning",
    "gorgeous",
    "amazing",
    "awesome",
    "impressive",
    "incredible",
    "masterpiece",
    "breathtaking",
    "flawless",
    "perfect",
    "best",
    "great",
    "sleek",
    "elegant",
    "seamless",
    "modern",
    "innovative",
    "world-class",
]

DESCRIBE_SYSTEM = (
    "You describe website designs neutrally for an internal design reference library. "
    "Return ONLY a valid JSON object with keys `headline_summary` and `description`."
)

DESCRIBE_USER = (
    "Inspect the above-the-fold screenshot (first image) and the full-page screenshot (second image).\n"
    "Write:\n"
    "1. `headline_summary`: one concise neutral sentence (10-20 words) summarizing the layout and visual direction.\n"
    "2. `description`: a 60-120 word neutral, factual description covering layout structure, typography, "
    "color palette, imagery, mood, and notable visual details across the page.\n\n"
    "STRICT RULES:\n"
    "- NEVER mention the company, brand, product, or domain name (refer to 'the brand' or 'the product' if needed).\n"
    "- NEVER use subjective value or praise words (such as 'beautiful', 'stunning', 'sleek', 'elegant', "
    "'modern', 'impressive', 'seamless', 'amazing', 'great'). Describe observable visual facts only.\n"
    "- Output strictly JSON: {\"headline_summary\": \"...\", \"description\": \"...\"}."
)


def extract_json(text: str) -> dict[str, Any]:
    s = text.strip()
    if s.startswith("```"):
        lines = s.splitlines()
        if lines[0].startswith("```"):
            lines = lines[1:]
        if lines and lines[-1].strip().startswith("```"):
            lines = lines[:-1]
        s = "\n".join(lines).strip()
    start = s.find("{")
    end = s.rfind("}")
    if start != -1 and end != -1:
        s = s[start : end + 1]
    return json.loads(s)


def check_text_rules(site: dict[str, str], headline: str, desc: str) -> dict[str, Any]:
    combined = f"{headline} {desc}".lower()
    host = urlparse(site["url"]).netloc.lower().replace("www.", "")
    stem = host.split(".")[0]
    brand_tokens = {site["name"].lower(), stem}
    # Add individual meaningful words from brand name (>= 4 chars)
    for tok in re.split(r"[^a-z0-9]+", site["name"].lower()):
        if len(tok) >= 4 and tok not in ("media", "wine", "space", "index", "home", "world", "project", "null", "studio"):
            brand_tokens.add(tok)

    leaked = [t for t in sorted(brand_tokens) if t and re.search(rf"\b{re.escape(t)}\b", combined)]
    value_hits = [w for w in BANNED_VALUE_WORDS if re.search(rf"\b{re.escape(w)}\b", combined)]
    wc = len(desc.split())
    return {
        "word_count": wc,
        "in_60_120": 60 <= wc <= 120,
        "brand_leaks": leaked,
        "value_word_hits": value_hits,
    }


def run_candidate(site: dict[str, str], model: str, fold_url: str, full_url: str) -> dict[str, Any]:
    payload: dict[str, Any] = {
        "model": model,
        "temperature": 0.2,
        "max_tokens": 500,
        "response_format": {"type": "json_object"},
        "messages": [
            {"role": "system", "content": DESCRIBE_SYSTEM},
            {
                "role": "user",
                "content": [
                    {"type": "text", "text": DESCRIBE_USER},
                    {"type": "image_url", "image_url": {"url": fold_url}},
                    {"type": "image_url", "image_url": {"url": full_url}},
                ],
            },
        ],
    }

    try:
        try:
            data, latency, _ = openrouter_post(
                "/api/v1/chat/completions",
                payload,
                step="describe",
                site_slug=site["slug"],
                timeout=90,
                max_retries=4 if ":free" in model else 3,
            )
        except RuntimeError as e:
            # If response_format json_object rejected with 400, retry once without it
            if "HTTP 400" in str(e) and "response_format" in payload:
                del payload["response_format"]
                data, latency, _ = openrouter_post(
                    "/api/v1/chat/completions",
                    payload,
                    step="describe",
                    site_slug=site["slug"],
                    timeout=90,
                    max_retries=3,
                )
            else:
                raise

        meta = data.get("_bakeoff_meta") or {}
        content = data["choices"][0]["message"]["content"] or ""
        usage = data.get("usage") or {}
        json_valid = True
        try:
            parsed = extract_json(content)
            headline = str(parsed.get("headline_summary") or "").strip()
            desc = str(parsed.get("description") or "").strip()
            if not desc:
                json_valid = False
        except Exception:
            json_valid = False
            headline = ""
            desc = content.strip()

        checks = check_text_rules(site, headline, desc)
        return {
            "ok": True,
            "json_valid": json_valid,
            "headline_summary": headline,
            "description": desc,
            "raw_content": content if not json_valid else None,
            "checks": checks,
            "latency_s": round(latency, 3),
            "cost_usd": float(usage.get("cost") or 0.0),
            "input_tokens": int(usage.get("prompt_tokens") or 0),
            "output_tokens": int(usage.get("completion_tokens") or 0),
            "attempts": meta.get("attempts", 1),
            "rate_limit_429s": meta.get("rate_limit_429s", 0),
        }
    except Exception as e:
        err = str(e)
        return {
            "ok": False,
            "json_valid": False,
            "error": err[:300],
            "rate_limited": "429" in err,
        }


def judge_site(site: dict[str, str], fold_url: str, full_url: str, model_outputs: dict[str, Any]) -> dict[str, Any]:
    valid_models = [m for m in CANDIDATE_MODELS if model_outputs.get(m, {}).get("ok") and model_outputs[m].get("description")]
    if not valid_models:
        return {"skipped": True, "scores": {}}

    rng = random.Random(f"judge-{site['slug']}")
    shuffled = list(valid_models)
    rng.shuffle(shuffled)
    labels = ["A", "B", "C", "D"][: len(shuffled)]
    label_to_model = dict(zip(labels, shuffled))

    cand_blocks = []
    for lbl, m in label_to_model.items():
        out = model_outputs[m]
        cand_blocks.append(
            f"Candidate {lbl}:\n"
            f"  headline_summary: {out.get('headline_summary', '')}\n"
            f"  description: {out.get('description', '')}"
        )

    prompt = (
        f"You are blind-judging AI descriptions of the website '{site['name']}' ({site['url']}).\n"
        "Compare each candidate description against the fold screenshot (image 1) and full screenshot (image 2).\n"
        "Score each candidate from 1 to 5 (integer) on three criteria:\n"
        "1. `accuracy` (1-5): How faithfully it describes the actual visual design (layout, colors, typography, imagery, mood) without hallucinations.\n"
        "2. `specificity` (1-5): How concrete, detailed, and design-specific it is (exact layout patterns, type categories, color tones, structural details vs generic filler).\n"
        "3. `no_brand_or_value_words` (1-5): 5 = strictly omits brand/company/domain names AND avoids subjective praise/value words ('beautiful', 'stunning', 'sleek', 'elegant', 'modern', 'impressive', 'seamless'); 3 = minor subjective adjective; 1 = leaks brand name or uses overt marketing praise.\n\n"
        + "\n\n".join(cand_blocks)
        + "\n\nReturn ONLY JSON: {\"scores\": {\"A\": {\"accuracy\": 4, \"specificity\": 4, \"no_brand_or_value_words\": 5, \"note\": \"...\"}, ...}}"
    )

    payload = {
        "model": JUDGE_MODEL,
        "temperature": 0.0,
        "max_tokens": 900,
        "response_format": {"type": "json_object"},
        "messages": [
            {
                "role": "system",
                "content": "You are an impartial senior design critic scoring descriptions blindly. Return ONLY valid JSON.",
            },
            {
                "role": "user",
                "content": [
                    {"type": "text", "text": prompt},
                    {"type": "image_url", "image_url": {"url": fold_url}},
                    {"type": "image_url", "image_url": {"url": full_url}},
                ],
            },
        ],
    }

    data, latency, _ = openrouter_post(
        "/api/v1/chat/completions",
        payload,
        step="describe_judge",
        site_slug=site["slug"],
        timeout=120,
    )
    parsed = extract_json(data["choices"][0]["message"]["content"])
    raw_scores = parsed.get("scores") or parsed
    by_model: dict[str, Any] = {}
    for lbl, m in label_to_model.items():
        s = raw_scores.get(lbl) or {}
        by_model[m] = {
            "blind_label": lbl,
            "accuracy": int(s.get("accuracy", 0)),
            "specificity": int(s.get("specificity", 0)),
            "no_brand_or_value_words": int(s.get("no_brand_or_value_words", 0)),
            "note": s.get("note", ""),
        }
    return {
        "mapping": label_to_model,
        "scores": by_model,
        "latency_s": round(latency, 3),
        "cost_usd": float((data.get("usage") or {}).get("cost") or 0.0),
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--slug", help="Run only one site")
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--judge-only", action="store_true")
    parser.add_argument("--eval-only", action="store_true", help="Print summary from disk without API calls")
    args = parser.parse_args()

    sites = load_sites()
    manifest = load_manifest()
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    results: dict[str, Any] = json.loads(OUT_JSON.read_text()) if OUT_JSON.exists() else {}

    targets = [s for s in sites if not args.slug or s["slug"] == args.slug]

    if not args.eval_only:
        for site in targets:
            slug = site["slug"]
            m = manifest["sites"].get(slug)
            if not m or m.get("error"):
                print(f"[SKIP] {slug}: missing capture")
                continue

            entry = results.setdefault(slug, {"models": {}, "judge": None})
            paid_models = [
                cm
                for cm in CANDIDATE_MODELS
                if ":free" not in cm
                and (args.force or not entry["models"].get(cm, {}).get("ok"))
            ]
            free_model = "meta/muse-ember-1.1:free"
            need_free = args.force or not entry["models"].get(free_model, {}).get("ok")
            need_judge = (
                args.force
                or not entry.get("judge")
                or entry["judge"].get("skipped")
                or not entry["judge"].get("scores")
            )

            if not args.judge_only and not paid_models and not need_free and not need_judge:
                print(f"[SKIP] {slug} (already described & judged)")
                continue
            if args.judge_only and not need_judge:
                print(f"[SKIP] {slug} (already judged)")
                continue

            fold_url = image_to_data_url(CAPTURES_DIR / m["files"]["fold_png"], fmt="jpeg", max_width=1280, jpeg_quality=85)
            full_url = image_to_data_url(CAPTURES_DIR / m["files"]["full_png"], fmt="jpeg", max_width=900, max_height=3600, jpeg_quality=80)

            if not args.judge_only:
                if paid_models:
                    with ThreadPoolExecutor(max_workers=3) as pool:
                        futs = {pool.submit(run_candidate, site, cm, fold_url, full_url): cm for cm in paid_models}
                        for fut in as_completed(futs):
                            cm = futs[fut]
                            entry["models"][cm] = fut.result()

                if need_free:
                    entry["models"][free_model] = run_candidate(site, free_model, fold_url, full_url)
                    time.sleep(1.5)

                OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")

            if need_judge:
                try:
                    entry["judge"] = judge_site(site, fold_url, full_url, entry["models"])
                    OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
                except Exception as e:
                    print(f"[ERR] judge {slug}: {e}", flush=True)
                    if "402" in str(e) or "budget cap" in str(e).lower():
                        return 1

            # Stop early if any candidate hit 402 or budget cap
            fatal = [
                v.get("error", "")
                for v in entry["models"].values()
                if not v.get("ok") and ("402" in v.get("error", "") or "budget cap" in v.get("error", "").lower())
            ]
            if fatal:
                print(f"[STOP] Fatal credit/budget error on {slug}: {fatal[0]}", flush=True)
                return 1

            print(f"[DESCRIBE] {site['id']}/30 {slug:16s} spend=${total_spend():.4f}", flush=True)

    # Print summary
    print("\n=== DESCRIPTION BAKE-OFF SUMMARY ===")
    for cm in CANDIDATE_MODELS:
        ok_rows = [r["models"][cm] for r in results.values() if r.get("models", {}).get(cm, {}).get("ok")]
        all_rows = [r["models"][cm] for r in results.values() if cm in r.get("models", {})]
        j_rows = [r["judge"]["scores"][cm] for r in results.values() if r.get("judge") and cm in r["judge"].get("scores", {})]
        n = len(all_rows) or 1
        acc = sum(x["accuracy"] for x in j_rows) / len(j_rows) if j_rows else 0
        spec = sum(x["specificity"] for x in j_rows) / len(j_rows) if j_rows else 0
        clean = sum(x["no_brand_or_value_words"] for x in j_rows) / len(j_rows) if j_rows else 0
        lat = sum(x["latency_s"] for x in ok_rows) / len(ok_rows) if ok_rows else 0
        cost = sum(x["cost_usd"] for x in ok_rows)
        r429 = sum(x.get("rate_limit_429s", 0) for x in ok_rows) + sum(1 for x in all_rows if not x.get("ok") and x.get("rate_limited"))
        print(
            f"{cm:28s} ok={len(ok_rows)}/{len(all_rows)} acc={acc:.2f} spec={spec:.2f} "
            f"rules={clean:.2f} lat={lat:.2f}s cost=${cost:.4f} 429s={r429}"
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
