"""Step 5: Run tagging + quality gate via Decisions API (Jev, Luna) and Gemini 3.8 Flash baseline."""

from __future__ import annotations

import argparse
import json
import math
from concurrent.futures import ThreadPoolExecutor, as_completed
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
from taxonomy import (
    CHOICE_ATTRIBUTES,
    QUALITY_QUESTIONS,
    SCORE_ATTRIBUTES,
    TAG_ATTRIBUTES,
    build_decisions_questions,
)

DECISION_MODELS = [
    "typesafe/jev-1.14",
    "openai/gpt-6-luna-decisions",
]
CHAT_BASELINE_MODEL = "google/gemini-3.8-flash"

TRUTH_JSON = RESULTS_DIR / "reference_labels.json"
DESCRIBE_JSON = RESULTS_DIR / "describe_results.json"
OUT_JSON = RESULTS_DIR / "tag_results.json"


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


def build_state_text(site: dict[str, str], desc_entry: dict[str, Any] | None) -> str:
    base = f"Website above-the-fold screenshot (1440x900). Classify every taxonomy and quality attribute."
    if desc_entry:
        ember = (desc_entry.get("models") or {}).get("meta/muse-ember") or {}
        if ember.get("ok") and ember.get("description"):
            base += (
                f"\n\nFull-page design summary: {ember.get('headline_summary', '')}\n"
                f"Design description: {ember.get('description', '')}"
            )
    return base


def run_decisions_model(
    site: dict[str, str],
    model: str,
    fold_url: str,
    state_text: str,
    questions: dict[str, Any],
) -> dict[str, Any]:
    """Call OpenRouter /api/alpha/decisions, splitting batches only if a single call rejects size."""
    def call_batch(q_batch: dict[str, Any]) -> tuple[dict[str, Any], float, float, int]:
        payload = {
            "model": model,
            "state": [
                state_text,
                {"type": "image_url", "image_url": {"url": fold_url}},
            ],
            "questions": q_batch,
        }
        data, lat, _ = openrouter_post(
            "/api/alpha/decisions",
            payload,
            step=f"tag_{model.split('/')[-1]}",
            site_slug=site["slug"],
            timeout=90,
            max_retries=3,
        )
        usage = data.get("usage") or {}
        return data.get("answers") or {}, lat, float(usage.get("cost") or 0.0), int(usage.get("input_tokens") or 0)

    try:
        try:
            answers, latency, cost, in_tok = call_batch(questions)
            batches = 1
        except RuntimeError as e:
            # If provider limits questions per call, split into chunks of 12
            if "HTTP 400" in str(e) or "HTTP 413" in str(e) or "HTTP 422" in str(e):
                keys = list(questions.keys())
                answers = {}
                latency = 0.0
                cost = 0.0
                in_tok = 0
                batches = 0
                for i in range(0, len(keys), 12):
                    chunk = {k: questions[k] for k in keys[i : i + 12]}
                    a, l, c, t = call_batch(chunk)
                    answers.update(a)
                    latency += l
                    cost += c
                    in_tok += t
                    batches += 1
            else:
                raise

        normalized: dict[str, Any] = {}
        for attr in CHOICE_ATTRIBUTES:
            k = attr["key"]
            ans = answers.get(k) or {}
            probs = ans.get("probabilities") or {}
            choice = ans.get("choice")
            conf = ans.get("confidence")
            if conf is None and probs:
                conf = max(probs.values())
            normalized[k] = {
                "type": "choice",
                "choice": choice,
                "probabilities": probs,
                "confidence": float(conf) if conf is not None else None,
            }

        for attr in SCORE_ATTRIBUTES:
            k = attr["key"]
            ans = answers.get(k) or {}
            raw_score = ans.get("score")
            score_1_5 = float(raw_score) + 1.0 if raw_score is not None else None
            normalized[k] = {
                "type": "score",
                "score": score_1_5,
                "raw_score_0_4": raw_score,
                "probabilities": ans.get("probabilities") or {},
                "confidence": float(ans["confidence"]) if ans.get("confidence") is not None else None,
            }

        for attr in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
            k = attr["key"]
            ans = answers.get(k) or {}
            p = ans.get("noul")
            normalized[k] = {
                "type": "noul",
                "prob": float(p) if p is not None else None,
            }

        return {
            "ok": True,
            "batches": batches,
            "latency_s": round(latency, 3),
            "cost_usd": cost,
            "input_tokens": in_tok,
            "answers": normalized,
        }
    except Exception as e:
        return {"ok": False, "error": str(e)[:300]}


def run_chat_baseline(
    site: dict[str, str],
    fold_url: str,
    state_text: str,
) -> dict[str, Any]:
    choices_txt = "\n".join(
        f"- {a['key']} ({', '.join(a['criteria'].keys())}): {a['instructions']} "
        + " | ".join(f"{k}: {v}" for k, v in a["criteria"].items())
        for a in CHOICE_ATTRIBUTES
    )
    scores_txt = "\n".join(
        f"- {a['key']} (1..5): {a['instructions']} " + " | ".join(a["criteria"])
        for a in SCORE_ATTRIBUTES
    )
    nouls_txt = "\n".join(
        f"- {a['key']}: {a['instructions']}"
        for a in TAG_ATTRIBUTES + QUALITY_QUESTIONS
    )

    prompt = (
        f"{state_text}\n\n"
        "Output ONLY a JSON object with one key per attribute below:\n"
        "- For CHOICE attributes, return {\"choice\": \"<exact_option>\", \"confidence\": <0.0..1.0>}.\n"
        "- For SCORE attributes, return {\"score\": <1.0..5.0>, \"confidence\": <0.0..1.0>}.\n"
        "- For BOOLEAN/QUALITY attributes, return {\"prob\": <0.0..1.0 probability of true>}.\n\n"
        f"### CHOICE\n{choices_txt}\n\n### SCORE\n{scores_txt}\n\n### BOOLEAN/QUALITY\n{nouls_txt}"
    )

    payload = {
        "model": CHAT_BASELINE_MODEL,
        "temperature": 0.0,
        "max_tokens": 2500,
        "response_format": {"type": "json_object"},
        "messages": [
            {
                "role": "system",
                "content": "You are a design classification engine. Output strictly valid JSON matching the requested schema.",
            },
            {
                "role": "user",
                "content": [
                    {"type": "text", "text": prompt},
                    {"type": "image_url", "image_url": {"url": fold_url}},
                ],
            },
        ],
    }

    try:
        data, latency, _ = openrouter_post(
            "/api/v1/chat/completions",
            payload,
            step="tag_gemini_flash",
            site_slug=site["slug"],
            timeout=90,
        )
        usage = data.get("usage") or {}
        parsed = extract_json(data["choices"][0]["message"]["content"])
        normalized: dict[str, Any] = {}

        for attr in CHOICE_ATTRIBUTES:
            k = attr["key"]
            v = parsed.get(k)
            if isinstance(v, dict):
                ch = str(v.get("choice", "")).strip()
                conf = v.get("confidence")
            else:
                ch = str(v or "").strip()
                conf = None
            opts = list(attr["criteria"].keys())
            if ch not in opts:
                low = {o.lower(): o for o in opts}
                ch = low.get(ch.lower(), ch)
            normalized[k] = {
                "type": "choice",
                "choice": ch,
                "confidence": float(conf) if conf is not None else 0.75,
            }

        for attr in SCORE_ATTRIBUTES:
            k = attr["key"]
            v = parsed.get(k)
            if isinstance(v, dict):
                sc = v.get("score")
                conf = v.get("confidence")
            else:
                sc = v
                conf = None
            try:
                sc_f = max(1.0, min(5.0, float(sc)))
            except Exception:
                sc_f = None
            normalized[k] = {
                "type": "score",
                "score": sc_f,
                "confidence": float(conf) if conf is not None else 0.75,
            }

        for attr in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
            k = attr["key"]
            v = parsed.get(k)
            if isinstance(v, dict):
                p = v.get("prob")
            else:
                p = v
            if isinstance(p, bool):
                pf = 1.0 if p else 0.0
            else:
                try:
                    pf = max(0.0, min(1.0, float(p)))
                except Exception:
                    pf = None
            normalized[k] = {"type": "noul", "prob": pf}

        return {
            "ok": True,
            "latency_s": round(latency, 3),
            "cost_usd": float(usage.get("cost") or 0.0),
            "input_tokens": int(usage.get("prompt_tokens") or 0),
            "output_tokens": int(usage.get("completion_tokens") or 0),
            "answers": normalized,
        }
    except Exception as e:
        return {"ok": False, "error": str(e)[:300]}


def compute_metrics(results: dict[str, Any], truth: dict[str, Any]) -> dict[str, Any]:
    models = DECISION_MODELS + [CHAT_BASELINE_MODEL]
    summary: dict[str, Any] = {}

    for m in models:
        ok_sites = [slug for slug, r in results.items() if (r.get("models") or {}).get(m, {}).get("ok")]
        choice_stats: dict[str, dict[str, Any]] = {}
        for attr in CHOICE_ATTRIBUTES:
            k = attr["key"]
            certain_n = 0
            certain_hit = 0
            any_n = 0
            any_hit = 0
            for slug in ok_sites:
                t = truth.get(slug)
                if not t or "reconciled" not in t:
                    continue
                pred = results[slug]["models"][m]["answers"].get(k, {}).get("choice")
                pa = t["pass_a"]["labels"].get(k)
                pb = t["pass_b"]["labels"].get(k)
                if not t["reconciled"]["uncertain"].get(k):
                    certain_n += 1
                    if pred == pa:
                        certain_hit += 1
                any_n += 1
                if pred in (pa, pb):
                    any_hit += 1
            choice_stats[k] = {
                "certain_n": certain_n,
                "top1_acc": round(certain_hit / certain_n, 4) if certain_n else None,
                "any_of_2_acc": round(any_hit / any_n, 4) if any_n else None,
            }

        score_stats: dict[str, dict[str, Any]] = {}
        for attr in SCORE_ATTRIBUTES:
            k = attr["key"]
            errs = []
            certain_errs = []
            for slug in ok_sites:
                t = truth.get(slug)
                if not t or "reconciled" not in t:
                    continue
                pred = results[slug]["models"][m]["answers"].get(k, {}).get("score")
                gt = t["reconciled"]["consensus"].get(k)
                if pred is None or gt is None:
                    continue
                err = abs(float(pred) - float(gt))
                errs.append(err)
                if not t["reconciled"]["uncertain"].get(k):
                    certain_errs.append(err)
            score_stats[k] = {
                "n": len(errs),
                "mae": round(sum(errs) / len(errs), 4) if errs else None,
                "certain_n": len(certain_errs),
                "certain_mae": round(sum(certain_errs) / len(certain_errs), 4) if certain_errs else None,
            }

        tag_stats: dict[str, dict[str, Any]] = {}
        all_briers = []
        for attr in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
            k = attr["key"]
            briers = []
            hits = []
            for slug in ok_sites:
                t = truth.get(slug)
                if not t or "reconciled" not in t:
                    continue
                if t["reconciled"]["uncertain"].get(k):
                    continue
                gt = t["reconciled"]["consensus"].get(k)
                pred = results[slug]["models"][m]["answers"].get(k, {}).get("prob")
                if gt is None or pred is None:
                    continue
                b = (float(pred) - float(gt)) ** 2
                briers.append(b)
                all_briers.append(b)
                hits.append(1 if (float(pred) >= 0.5) == (float(gt) >= 0.5) else 0)
            tag_stats[k] = {
                "certain_n": len(briers),
                "brier": round(sum(briers) / len(briers), 4) if briers else None,
                "acc": round(sum(hits) / len(hits), 4) if hits else None,
            }

        # Calibration buckets across certain choice + noul predictions
        bins = [(0.5, 0.6), (0.6, 0.7), (0.7, 0.8), (0.8, 0.9), (0.9, 1.01)]
        cal_data: list[tuple[float, int]] = []
        for slug in ok_sites:
            t = truth.get(slug)
            if not t or "reconciled" not in t:
                continue
            ans_map = results[slug]["models"][m]["answers"]
            for attr in CHOICE_ATTRIBUTES:
                k = attr["key"]
                if t["reconciled"]["uncertain"].get(k):
                    continue
                a = ans_map.get(k) or {}
                conf = a.get("confidence")
                if conf is not None:
                    cal_data.append((float(conf), 1 if a.get("choice") == t["reconciled"]["consensus"].get(k) else 0))
            for attr in TAG_ATTRIBUTES + QUALITY_QUESTIONS:
                k = attr["key"]
                if t["reconciled"]["uncertain"].get(k):
                    continue
                p = (ans_map.get(k) or {}).get("prob")
                gt = t["reconciled"]["consensus"].get(k)
                if p is not None and gt is not None:
                    conf = max(float(p), 1.0 - float(p))
                    hit = 1 if ((float(p) >= 0.5) == (float(gt) >= 0.5)) else 0
                    cal_data.append((conf, hit))

        calibration = []
        ece = 0.0
        for lo, hi in bins:
            items = [(c, h) for c, h in cal_data if lo <= c < hi]
            if items:
                mean_c = sum(c for c, _ in items) / len(items)
                emp_acc = sum(h for _, h in items) / len(items)
                ece += (len(items) / len(cal_data)) * abs(mean_c - emp_acc)
                calibration.append(
                    {
                        "bin": f"[{lo:.1f},{min(hi, 1.0):.1f}]",
                        "n": len(items),
                        "mean_conf": round(mean_c, 4),
                        "empirical_acc": round(emp_acc, 4),
                    }
                )
            else:
                calibration.append({"bin": f"[{lo:.1f},{min(hi, 1.0):.1f}]", "n": 0})

        lats = [results[s]["models"][m]["latency_s"] for s in ok_sites]
        costs = [results[s]["models"][m]["cost_usd"] for s in ok_sites]
        choice_vals = [v["top1_acc"] for v in choice_stats.values() if v["top1_acc"] is not None]
        score_vals = [v["mae"] for v in score_stats.values() if v["mae"] is not None]
        summary[m] = {
            "ok_count": len(ok_sites),
            "total_sites": len(results),
            "mean_latency_s": round(sum(lats) / len(lats), 3) if lats else None,
            "total_cost_usd": round(sum(costs), 6),
            "cost_per_1k_usd": round((sum(costs) / len(ok_sites)) * 1000, 3) if ok_sites else None,
            "mean_choice_top1_acc": round(sum(choice_vals) / len(choice_vals), 4) if choice_vals else None,
            "mean_score_mae": round(sum(score_vals) / len(score_vals), 4) if score_vals else None,
            "overall_tag_brier": round(sum(all_briers) / len(all_briers), 4) if all_briers else None,
            "ece": round(ece, 4) if cal_data else None,
            "calibration": calibration,
            "choices": choice_stats,
            "scores": score_stats,
            "tags": tag_stats,
        }
    return summary


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--slug", help="Run only one site")
    parser.add_argument("--force", action="store_true")
    parser.add_argument("--eval-only", action="store_true")
    args = parser.parse_args()

    sites = load_sites()
    manifest = load_manifest()
    truth = json.loads(TRUTH_JSON.read_text()) if TRUTH_JSON.exists() else {}
    desc_data = json.loads(DESCRIBE_JSON.read_text()) if DESCRIBE_JSON.exists() else {}
    RESULTS_DIR.mkdir(parents=True, exist_ok=True)
    results: dict[str, Any] = json.loads(OUT_JSON.read_text()) if OUT_JSON.exists() else {}

    questions = build_decisions_questions(include_quality=True)
    targets = [s for s in sites if not args.slug or s["slug"] == args.slug]

    if not args.eval_only:
        for site in targets:
            slug = site["slug"]
            m = manifest["sites"].get(slug)
            if not m or m.get("error"):
                print(f"[SKIP] {slug}: missing capture")
                continue

            fold_url = image_to_data_url(CAPTURES_DIR / m["files"]["fold_png"], fmt="jpeg", jpeg_quality=88)
            state_text = build_state_text(site, desc_data.get(slug))
            entry = results.setdefault(slug, {"models": {}})

            tasks = {}
            with ThreadPoolExecutor(max_workers=3) as pool:
                for dm in DECISION_MODELS:
                    if args.force or dm not in entry["models"] or not entry["models"][dm].get("ok"):
                        tasks[pool.submit(run_decisions_model, site, dm, fold_url, state_text, questions)] = dm
                if args.force or CHAT_BASELINE_MODEL not in entry["models"] or not entry["models"][CHAT_BASELINE_MODEL].get("ok"):
                    tasks[pool.submit(run_chat_baseline, site, fold_url, state_text)] = CHAT_BASELINE_MODEL

                for fut in as_completed(tasks):
                    model_name = tasks[fut]
                    entry["models"][model_name] = fut.result()

            OUT_JSON.write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8")
            status_str = " ".join(
                f"{k.split('/')[-1]}={'OK' if v.get('ok') else 'ERR'}"
                for k, v in entry["models"].items()
            )
            print(f"[TAG] {site['id']}/30 {slug:16s} {status_str} spend=${total_spend():.4f}", flush=True)
            fatal = [
                v.get("error", "")
                for v in entry["models"].values()
                if not v.get("ok") and ("402" in v.get("error", "") or "budget cap" in v.get("error", "").lower())
            ]
            if fatal:
                print(f"[STOP] Fatal credit/budget error on {slug}: {fatal[0]}", flush=True)
                return 1

    if truth:
        metrics = compute_metrics(results, truth)
        (RESULTS_DIR / "tag_metrics.json").write_text(json.dumps(metrics, indent=2) + "\n", encoding="utf-8")
        print("\n=== TAGGING BAKE-OFF SUMMARY ===")
        for m, s in metrics.items():
            print(
                f"{m:30s} ok={s['ok_count']}/{s['total_sites']} "
                f"choice_top1={s['mean_choice_top1_acc']} mae={s['mean_score_mae']} "
                f"brier={s['overall_tag_brier']} ece={s['ece']} "
                f"lat={s['mean_latency_s']}s $/1k=${s['cost_per_1k_usd']}"
            )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
