"""Step 3: Generate proxy ground-truth labels using anthropic/claude-opus-5.5 twice."""

from __future__ import annotations

import argparse
import csv
import json
import sys
import threading
from concurrent.futures import ThreadPoolExecutor, as_completed
from typing import Any

from lib import (
    CAPTURES_DIR,
    RESULTS_DIR,
    ROOT,
    image_to_data_url,
    load_manifest,
    load_sites,
    openrouter_post,
    total_spend,
)
from taxonomy import CHOICE_ATTRIBUTES, QUALITY_QUESTIONS, SCORE_ATTRIBUTES, TAG_ATTRIBUTES

MODEL = "anthropic/claude-opus-5.5"
OUT_JSON = RESULTS_DIR / "reference_labels.json"
OUT_CSV = ROOT / "labels-for-owner.csv"
_FILE_LOCK = threading.Lock()


def _schema_block(reverse_groups: bool = False) -> str:
    choices_txt = "\n".join(
        f"- {a['key']} (one of: {', '.join(a['criteria'].keys())}): {a['instructions']} "
        + " | ".join(f"{k}: {v}" for k, v in a["criteria"].items())
        for a in CHOICE_ATTRIBUTES
    )
    scores_txt = "\n".join(
        f"- {a['key']} (integer 1..5): {a['instructions']} "
        + " | ".join(a["criteria"])
        for a in SCORE_ATTRIBUTES
    )
    tags_txt = "\n".join(
        f"- {a['key']} (boolean true/false): {a['instructions']}"
        for a in TAG_ATTRIBUTES
    )
    qual_txt = "\n".join(
        f"- {a['key']} (boolean true/false): {a['instructions']}"
        for a in QUALITY_QUESTIONS
    )
    sections = [
        ("CHOICE ATTRIBUTES", choices_txt),
        ("SCORE ATTRIBUTES (integers 1 to 5)", scores_txt),
        ("BOOLEAN TAG ATTRIBUTES", tags_txt),
        ("QUALITY GATE ATTRIBUTES", qual_txt),
    ]
    if reverse_groups:
        sections = list(reversed(sections))
    return "\n\n".join(f"### {title}\n{body}" for title, body in sections)


def build_prompt_a(site: dict[str, str]) -> tuple[str, str]:
    system = (
        "You are a meticulous web design taxonomist. Classify the website fold screenshot "
        "strictly against the Taste Lab taxonomy. Return ONLY valid JSON with no markdown fences."
    )
    user = (
        f"Classify this website's above-the-fold screenshot ({site['name']} - {site['url']}).\n"
        "Return a single JSON object containing exact keys for every attribute below:\n\n"
        + _schema_block(reverse_groups=False)
        + "\n\nEnsure every choice value is an exact option string, every score is an integer 1..5, "
        "and every tag/quality value is a JSON boolean true or false."
    )
    return system, user


def build_prompt_b(site: dict[str, str]) -> tuple[str, str]:
    system = (
        "You are a senior creative director and design critic auditing a web design archive. "
        "Inspect the visual hierarchy, typography, color temperature, spacing, ornamentation, and mood "
        "before assigning exact taxonomy labels. Return ONLY valid JSON with no markdown fences."
    )
    user = (
        f"Audit the above-the-fold design of {site['name']} ({site['url']}).\n"
        "First include a brief `_impression` string (1-2 sentences noting key visual cues and boundary calls, "
        "e.g. minimal vs swiss/grid vs brutalist, or editorial vs corporate-clean), then output all exact "
        "taxonomy keys below:\n\n"
        + _schema_block(reverse_groups=True)
        + "\n\nUse exact option strings for choices, integers 1..5 for scores, and booleans true/false for tags/quality."
    )
    return system, user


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


def normalize_labels(raw: dict[str, Any]) -> dict[str, Any]:
    out: dict[str, Any] = {}
    for a in CHOICE_ATTRIBUTES:
        k = a["key"]
        val = str(raw.get(k, "")).strip()
        opts = list(a["criteria"].keys())
        if val not in opts:
            low = {o.lower(): o for o in opts}
            val = low.get(val.lower(), val)
        out[k] = val
    for a in SCORE_ATTRIBUTES:
        k = a["key"]
        try:
            v = int(round(float(raw[k])))
            out[k] = max(1, min(5, v))
        except Exception:
            out[k] = None
    for a in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
        k = a["key"]
        v = raw.get(k)
        if isinstance(v, bool):
            out[k] = v
        elif isinstance(v, str):
            out[k] = v.strip().lower() in ("true", "yes", "1")
        elif isinstance(v, (int, float)):
            out[k] = bool(v)
        else:
            out[k] = None
    return out


def call_opus(site: dict[str, str], fold_url: str, pass_name: str, temperature: float) -> dict[str, Any]:
    system, user = build_prompt_a(site) if pass_name == "A" else build_prompt_b(site)
    payload = {
        "model": MODEL,
        "temperature": temperature,
        "max_tokens": 1800,
        "response_format": {"type": "json_object"},
        "messages": [
            {"role": "system", "content": system},
            {
                "role": "user",
                "content": [
                    {"type": "text", "text": user},
                    {"type": "image_url", "image_url": {"url": fold_url}},
                ],
            },
        ],
    }
    data, latency, _ = openrouter_post(
        "/api/v1/chat/completions",
        payload,
        step=f"label_truth_{pass_name}",
        site_slug=site["slug"],
        timeout=120,
    )
    content = data["choices"][0]["message"]["content"]
    parsed = extract_json(content)
    norm = normalize_labels(parsed)
    return {
        "raw": parsed,
        "labels": norm,
        "latency_s": round(latency, 3),
        "cost_usd": float((data.get("usage") or {}).get("cost") or 0.0),
    }


def reconcile(a: dict[str, Any], b: dict[str, Any]) -> dict[str, Any]:
    consensus: dict[str, Any] = {}
    uncertain: dict[str, bool] = {}

    for attr in CHOICE_ATTRIBUTES:
        k = attr["key"]
        va, vb = a.get(k), b.get(k)
        agree = va == vb and va in attr["criteria"]
        uncertain[k] = not agree
        consensus[k] = va if agree else None

    for attr in SCORE_ATTRIBUTES:
        k = attr["key"]
        va, vb = a.get(k), b.get(k)
        if va is None or vb is None:
            uncertain[k] = True
            consensus[k] = None
        else:
            uncertain[k] = va != vb
            consensus[k] = (va + vb) / 2.0

    for attr in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
        k = attr["key"]
        va, vb = a.get(k), b.get(k)
        if va is None or vb is None:
            uncertain[k] = True
            consensus[k] = None
        else:
            uncertain[k] = va != vb
            consensus[k] = 1.0 if (va and vb) else (0.0 if (not va and not vb) else 0.5)

    return {
        "consensus": consensus,
        "uncertain": uncertain,
        "uncertain_keys": [k for k, u in uncertain.items() if u],
    }


def write_owner_csv(sites: list[dict[str, str]], results: dict[str, Any]) -> None:
    attr_keys = (
        [a["key"] for a in CHOICE_ATTRIBUTES]
        + [a["key"] for a in SCORE_ATTRIBUTES]
        + [a["key"] for a in TAG_ATTRIBUTES]
        + [a["key"] for a in QUALITY_QUESTIONS]
    )
    fieldnames = [
        "id",
        "slug",
        "name",
        "url",
        "expected_visual_style",
        "uncertain_count",
        "uncertain_fields",
        *attr_keys,
        "owner_notes",
    ]
    with OUT_CSV.open("w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=fieldnames)
        writer.writeheader()
        for site in sites:
            slug = site["slug"]
            entry = results.get(slug)
            if not entry or "reconciled" not in entry:
                continue
            rec = entry["reconciled"]
            pa = entry["pass_a"]["labels"]
            pb = entry["pass_b"]["labels"]
            row: dict[str, Any] = {
                "id": site["id"],
                "slug": slug,
                "name": site["name"],
                "url": site["url"],
                "expected_visual_style": site["expected_visual_style"],
                "uncertain_count": len(rec["uncertain_keys"]),
                "uncertain_fields": ";".join(rec["uncertain_keys"]),
                "owner_notes": "",
            }
            for k in attr_keys:
                if rec["uncertain"].get(k):
                    row[k] = f"UNCERTAIN: {pa.get(k)} | {pb.get(k)}"
                else:
                    val = pa.get(k)
                    if isinstance(val, bool):
                        row[k] = "true" if val else "false"
                    else:
                        row[k] = val
            writer.writerow(row)


def print_summary(results: dict[str, Any]) -> None:
    completed = [r for r in results.values() if "reconciled" in r]
    n = len(completed)
    print(f"\n=== REFERENCE LABELS SUMMARY ({n} completed sites) ===")
    if not n:
        return
    for attr in CHOICE_ATTRIBUTES:
        k = attr["key"]
        agree = sum(1 for r in completed if not r["reconciled"]["uncertain"].get(k))
        print(f"  choice {k:16s}: {agree}/{n} ({100 * agree / n:.1f}%)")
    for attr in SCORE_ATTRIBUTES:
        k = attr["key"]
        exact = sum(1 for r in completed if not r["reconciled"]["uncertain"].get(k))
        within1 = sum(
            1
            for r in completed
            if r["pass_a"]["labels"].get(k) is not None
            and r["pass_b"]["labels"].get(k) is not None
            and abs(r["pass_a"]["labels"][k] - r["pass_b"]["labels"][k]) <= 1
        )
        print(f"  score  {k:16s}: exact={exact}/{n} ({100 * exact / n:.1f}%) within_1={within1}/{n}")
    tag_agree = [
        sum(1 for r in completed if not r["reconciled"]["uncertain"].get(a["key"])) / n
        for a in TAG_ATTRIBUTES + QUALITY_QUESTIONS
    ]
    print(f"  tags+quality mean agreement: {100 * sum(tag_agree) / len(tag_agree):.1f}%")


def save_results(results: dict[str, Any]) -> None:
    with _FILE_LOCK:
        OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--slug", help="Run only one site")
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--eval-only", action="store_true", help="Print summary and write CSV from disk without API calls")
    parser.add_argument("--workers", type=int, default=4)
    args = parser.parse_args()

    sites = load_sites()
    manifest = load_manifest()
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    results: dict[str, Any] = json.loads(OUT_JSON.read_text()) if OUT_JSON.exists() else {}

    if not args.eval_only:
        targets = [s for s in sites if not args.slug or s["slug"] == args.slug]

        def process_one(site: dict[str, str]) -> tuple[str, dict[str, Any]]:
            slug = site["slug"]
            m = manifest["sites"].get(slug)
            if not m or m.get("error"):
                raise RuntimeError(f"Missing capture for {slug}")
            fold_path = CAPTURES_DIR / m["files"]["fold_png"]
            fold_url = image_to_data_url(fold_path, fmt="jpeg", jpeg_quality=88)

            with _FILE_LOCK:
                entry = dict(
                    results.get(
                        slug,
                        {
                            "id": int(site["id"]),
                            "slug": slug,
                            "name": site["name"],
                            "url": site["url"],
                            "expected_visual_style": site["expected_visual_style"],
                        },
                    )
                )

            if args.force or "pass_a" not in entry:
                entry["pass_a"] = call_opus(site, fold_url, "A", 0.0)
                with _FILE_LOCK:
                    results[slug] = entry
                    OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")

            if args.force or "pass_b" not in entry:
                entry["pass_b"] = call_opus(site, fold_url, "B", 0.3)
                with _FILE_LOCK:
                    results[slug] = entry
                    OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")

            entry["reconciled"] = reconcile(entry["pass_a"]["labels"], entry["pass_b"]["labels"])
            with _FILE_LOCK:
                results[slug] = entry
                OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
            return slug, entry

        todo = [
            s
            for s in targets
            if args.force or "reconciled" not in results.get(s["slug"], {})
        ]
        errors = []
        if todo:
            with ThreadPoolExecutor(max_workers=args.workers) as pool:
                futs = {pool.submit(process_one, s): s for s in todo}
                for fut in as_completed(futs):
                    s = futs[fut]
                    try:
                        slug, entry = fut.result()
                        rec = entry["reconciled"]
                        print(
                            f"[LABEL] {slug:16s} style={entry['pass_a']['labels']['visual_style']} / "
                            f"{entry['pass_b']['labels']['visual_style']} "
                            f"uncertain={len(rec['uncertain_keys'])} spend=${total_spend():.4f}",
                            flush=True,
                        )
                    except Exception as e:
                        errors.append((s["slug"], str(e)))
                        print(f"[ERR] {s['slug']}: {e}", file=sys.stderr, flush=True)

        write_owner_csv(sites, results)
        print_summary(results)
        print(f"Wrote {OUT_CSV} and {OUT_JSON}. Total spend=${total_spend():.4f}")
        return 1 if errors else 0

    write_owner_csv(sites, results)
    print_summary(results)
    print(f"Wrote {OUT_CSV} from disk ({len(results)} entries).")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
