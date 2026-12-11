"""Step 6: Evaluate fold screenshot embeddings (Gemini Embedding 2 vs Cohere Embed 5 Fast)."""

from __future__ import annotations

import argparse
import json
import math
from typing import Any

from lib import (
    CAPTURES_DIR,
    RESULTS_DIR,
    image_to_data_url,
    load_manifest,
    load_sites,
    openrouter_post,
    total_spend,
)

EMBED_MODELS = [
    "google/gemini-embedding-2",
    "cohere/embed-5-fast",
]
OUT_JSON = RESULTS_DIR / "embed_results.json"
METRICS_JSON = RESULTS_DIR / "embed_metrics.json"
TRUTH_JSON = RESULTS_DIR / "reference_labels.json"


def cosine_sim(a: list[float], b: list[float]) -> float:
    dot = sum(x * y for x, y in zip(a, b))
    na = math.sqrt(sum(x * x for x in a))
    nb = math.sqrt(sum(y * y for y in b))
    if na == 0 or nb == 0:
        return 0.0
    return dot / (na * nb)


def embed_image(site: dict[str, str], model: str, fold_url: str) -> dict[str, Any]:
    payload = {
        "model": model,
        "input": [
            {
                "content": [
                    {"type": "image_url", "image_url": {"url": fold_url}},
                ]
            }
        ],
        "encoding_format": "float",
    }
    try:
        data, latency, _ = openrouter_post(
            "/api/v1/embeddings",
            payload,
            step=f"embed_{model.split('/')[-1]}",
            site_slug=site["slug"],
            timeout=60,
        )
        vec = data["data"][0]["embedding"]
        usage = data.get("usage") or {}
        return {
            "ok": True,
            "dims": len(vec),
            "latency_s": round(latency, 3),
            "cost_usd": float(usage.get("cost") or 0.0),
            "input_tokens": int(usage.get("prompt_tokens") or usage.get("total_tokens") or 0),
            "vector": vec,
        }
    except Exception as e:
        return {"ok": False, "error": str(e)[:300]}


def evaluate_model(
    model: str,
    vectors: dict[str, list[float]],
    labels: dict[str, str],
) -> dict[str, Any]:
    slugs = [s for s in vectors if labels.get(s)]
    n = len(slugs)
    if n < 3:
        return {"n": n, "error": "Insufficient vectors/labels"}

    sim: dict[tuple[str, str], float] = {}
    same_sims: list[float] = []
    diff_sims: list[float] = []

    for i in range(n):
        for j in range(i + 1, n):
            s1, s2 = slugs[i], slugs[j]
            c = cosine_sim(vectors[s1], vectors[s2])
            sim[(s1, s2)] = c
            sim[(s2, s1)] = c
            if labels[s1] == labels[s2]:
                same_sims.append(c)
            else:
                diff_sims.append(c)

    # 1-NN and 3-NN style agreement
    nn1_hits = 0
    nn3_hits = 0
    silhouettes: list[float] = []
    by_label: dict[str, list[str]] = {}
    for s in slugs:
        by_label.setdefault(labels[s], []).append(s)

    for s in slugs:
        peers = sorted(
            ((sim[(s, o)], o) for o in slugs if o != s),
            reverse=True,
        )
        if peers and labels[peers[0][1]] == labels[s]:
            nn1_hits += 1
        if any(labels[o] == labels[s] for _, o in peers[:3]):
            nn3_hits += 1

        same_group = [o for o in by_label[labels[s]] if o != s]
        if same_group:
            a_i = sum(1.0 - sim[(s, o)] for o in same_group) / len(same_group)
            other_means = []
            for lbl, members in by_label.items():
                if lbl == labels[s] or not members:
                    continue
                other_means.append(sum(1.0 - sim[(s, o)] for o in members) / len(members))
            if other_means:
                b_i = min(other_means)
                sil = (b_i - a_i) / max(a_i, b_i) if max(a_i, b_i) > 0 else 0.0
                silhouettes.append(sil)

    mean_same = sum(same_sims) / len(same_sims) if same_sims else 0.0
    mean_diff = sum(diff_sims) / len(diff_sims) if diff_sims else 0.0
    return {
        "n": n,
        "num_styles": len(by_label),
        "mean_same_style_cos": round(mean_same, 4),
        "mean_diff_style_cos": round(mean_diff, 4),
        "same_minus_diff_gap": round(mean_same - mean_diff, 4),
        "nn1_style_acc": round(nn1_hits / n, 4),
        "nn3_style_hit_rate": round(nn3_hits / n, 4),
        "mean_silhouette": round(sum(silhouettes) / len(silhouettes), 4) if silhouettes else None,
        "random_baseline_nn1": round(sum(len(v) ** 2 for v in by_label.values()) / (n * n), 4),
    }


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--slug", help="Run only one site")
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--eval-only", action="store_true")
    args = parser.parse_args()

    sites = load_sites()
    manifest = load_manifest()
    truth = json.loads(TRUTH_JSON.read_text()) if TRUTH_JSON.exists() else {}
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

            fold_url = image_to_data_url(CAPTURES_DIR / m["files"]["fold_png"], fmt="jpeg", jpeg_quality=88)
            entry = results.setdefault(slug, {"models": {}})
            for em in EMBED_MODELS:
                if args.force or em not in entry["models"] or not entry["models"][em].get("ok"):
                    entry["models"][em] = embed_image(site, em, fold_url)
            OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
            st = " ".join(
                f"{k.split('/')[-1]}={'OK' if v.get('ok') else 'ERR'}"
                for k, v in entry["models"].items()
            )
            print(f"[EMBED] {site['id']}/30 {slug:16s} {st} spend=${total_spend():.4f}", flush=True)
            fatal = [
                v.get("error", "")
                for v in entry["models"].values()
                if not v.get("ok") and ("402" in v.get("error", "") or "budget cap" in v.get("error", "").lower())
            ]
            if fatal:
                print(f"[STOP] Fatal credit/budget error on {slug}: {fatal[0]}", flush=True)
                return 1

    # Evaluate against both curated expected_visual_style and Opus consensus visual_style
    expected_labels = {s["slug"]: s["expected_visual_style"] for s in sites}
    opus_labels = {}
    for slug, t in truth.items():
        v = t.get("reconciled", {}).get("consensus", {}).get("visual_style")
        if v:
            opus_labels[slug] = v

    metrics: dict[str, Any] = {}
    for em in EMBED_MODELS:
        vecs = {
            slug: r["models"][em]["vector"]
            for slug, r in results.items()
            if (r.get("models") or {}).get(em, {}).get("ok")
        }
        ok_rows = [
            r["models"][em]
            for r in results.values()
            if (r.get("models") or {}).get(em, {}).get("ok")
        ]
        dims = ok_rows[0]["dims"] if ok_rows else None
        lats = [x["latency_s"] for x in ok_rows]
        costs = [x["cost_usd"] for x in ok_rows]
        metrics[em] = {
            "ok_count": len(ok_rows),
            "dims": dims,
            "mean_latency_s": round(sum(lats) / len(lats), 3) if lats else None,
            "total_cost_usd": round(sum(costs), 6),
            "cost_per_1k_usd": round((sum(costs) / len(ok_rows)) * 1000, 3) if ok_rows else None,
            "vs_curated_style": evaluate_model(em, vecs, expected_labels),
            "vs_opus_consensus_style": evaluate_model(em, vecs, opus_labels) if opus_labels else None,
        }

    METRICS_JSON.write_text(json.dumps(metrics, indent=2) + "\n", encoding="utf-8")
    print("\n=== EMBEDDING BAKE-OFF SUMMARY ===")
    for em, m in metrics.items():
        c = m["vs_curated_style"]
        print(
            f"{em:28s} ok={m['ok_count']} dims={m['dims']} "
            f"same={c.get('mean_same_style_cos')} diff={c.get('mean_diff_style_cos')} "
            f"gap={c.get('same_minus_diff_gap')} nn1={c.get('nn1_style_acc')} "
            f"sil={c.get('mean_silhouette')} $/1k=${m['cost_per_1k_usd']}"
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
