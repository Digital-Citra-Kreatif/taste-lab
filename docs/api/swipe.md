# Swipe API & Evaluate Driver Contract (SPEC §7.3)

Single source of truth for the JSON contract between the W10 swipe UI and the W9 evaluate engine (`SwipeSessionDriver`).

- **PHP DTOs**: `app/Services/Taste/Data/*` (`SwipeNextResponse`, `SwipeCardData`, `SwipeCardSourceData`, `SwipeRoundData`, `SwipeConfidenceData`, `RecordSwipeInput`, `RecordSwipeResult`, `UndoSwipeResult`, `FinishSessionResult`, `SwipeSummaryData`, `SwipeSummaryChipData`)
- **PHP Interface**: `App\Services\Taste\Contracts\SwipeSessionDriver`
- **Default driver**: `App\Services\Taste\EvaluateSwipeSessionDriver` (backed by W9's `App\Services\Taste\EvaluateService`, bound via `config('taste.selection.driver')` / `TASTE_SWIPE_DRIVER`; `FakeSwipeSessionDriver` remains available for isolated UI/mocking tests)
- **TypeScript types**: `resources/js/types/swipe.ts`

---

## Authentication & Authorization

All routes live inside the Sunrice admin panel prefix (`/admin`) under `taste.projects.manage` permission and `ProjectPolicy::manageEvaluation($user, $session->project)`:

- Unauthenticated requests receive `401` (JSON) or redirect to `/admin/login`.
- Users without `taste.projects.manage` (e.g. `viewer`) receive `403`.
- Archived sessions return `422` on swipe/next/undo/finish endpoints.

> **Path note vs SPEC §7.3:** Because Sunrice mounts plugin routes under `config('sunrice-admin.path')` (`/admin`), the full paths are `/admin/taste/sessions/{session}/...` (consistent with W8's `/admin/taste/projects/{project}/sessions/*`).

---

## `SwipeSessionDriver` PHP Interface (for W9)

```php
interface SwipeSessionDriver
{
    public function next(EvaluationSession $session, bool $advance = false): SwipeNextResponse;

    public function recordSwipe(EvaluationSession $session, RecordSwipeInput $input, ?User $actor = null): RecordSwipeResult;

    public function undoLastSwipe(EvaluationSession $session, ?User $actor = null): UndoSwipeResult;

    public function finish(EvaluationSession $session, ?User $actor = null): FinishSessionResult;

    public function summary(EvaluationSession $session): SwipeSummaryData;

    public function keepGoing(EvaluationSession $session, ?User $actor = null): EvaluationSession;
}
```

### W9 Integration Notes

1. `next($session, $advance = false)`:
   - When `round_queue` is `null` (new session), initialize Round 0 lazily and persist it on `$session`.
   - When `round_queue` has unswiped designs, return the first unswiped design as `card` and up to `config('taste.selection.prefetch_count', 3)` subsequent unswiped designs as `prefetch`.
   - When all designs in `round_queue` have been swiped:
     - If `$advance === false` (default / page reload / resume), return `card: null`, `round.round_complete: true`, and `round_summary` so reloading on the round-break interstitial resumes in place and Undo still operates on the completed round.
     - If `$advance === true`, increment `$session->round`, select the next round's `round_queue`, and return its first card + prefetch.
   - When `$session->status === SessionStatus::Concluded`, return `card: null`, `prefetch: []`, and current confidence/round state so the UI renders the converged/concluded view.

2. `recordSwipe($session, $input, $actor)`:
   - Must run inside a DB transaction with row locking (`lockForUpdate()`).
   - Must check for an existing active (`undone_at IS NULL`) swipe with `(session_id, design_id)` and return an idempotent replay (`idempotent_replay: true`) without re-updating the posterior.
   - Must store `posterior_before` on `Swipe`, update `$session->posterior` and `$session->convergence`, and conclude via `EvaluationSessionService::conclude()` when convergence (`!($session->flags['kept_going'] ?? false)`) or `max_swipes` is reached.

3. `undoLastSwipe($session, $actor)`:
   - **Undo of the last swipe only**: locate the latest swipe row in the session (by `round desc, position desc, created_at desc, id desc`). If none exists, if its `undone_at` is already non-null, or if its `round !== $session->round`, throw a conflict/invalid-transition exception (`422`).
   - Restore `$session->posterior` from `posterior_before`, set `undone_at = now()`, and recompute `$session->convergence`.

---

## Endpoints

### 1. `GET /admin/taste/sessions/{session}/next`

Query parameters:
- `advance` (`bool`, optional, default `false`): Set `true` (`?advance=1`) when continuing past a completed round break to generate the next round.

Response `200 OK`:
```json
{
  "session_id": "01J...",
  "session_status": "running",
  "round": {
    "round": 0,
    "position": 3,
    "round_size": 24,
    "remaining_in_round": 21,
    "round_complete": false,
    "total_swipes": 3,
    "min_swipes": 30,
    "max_swipes": 80
  },
  "confidence": {
    "confidence": 0.167,
    "percent": 17,
    "estimated_remaining": 33,
    "settled_groups": 1,
    "total_core_groups": 8,
    "rolling_accuracy": 0.62,
    "converged": false,
    "reached_cap": false,
    "mixed_taste": false
  },
  "can_finish": false,
  "can_undo": true,
  "hide_source": true,
  "empty_library": false,
  "exhausted_library": false,
  "card": {
    "design_id": "01J...",
    "capture_id": "01J...",
    "fold_url": "/taste-storage/captures/.../fold.webp?expires=...&signature=...",
    "full_url": "/taste-storage/captures/.../full.webp?expires=...&signature=...",
    "mobile_url": "/taste-storage/captures/.../mobile.webp?expires=...&signature=...",
    "thumb_url": "/taste-storage/captures/.../thumb.webp?expires=...&signature=...",
    "blurhash": "L6PZfSi_.AyE_3t7t7R**0o#DgR4",
    "full_truncated": false,
    "headline_summary": "Editorial serif split-screen layout...",
    "source": {
      "site_name": "Studio Example",
      "url": "https://studio.example.test",
      "source_name": "Awwwards",
      "industry": "agency_studio"
    }
  },
  "prefetch": [],
  "round_summary": null
}
```

### 2. `POST /admin/taste/sessions/{session}/swipes`

Headers:
- `Idempotency-Key`: optional header; when present, MUST equal `"{session_id}:{design_id}"` (`422` otherwise). Server always enforces idempotency on active `(session_id, design_id)` even if the header is omitted.

Request body:
```json
{
  "design_id": "01J...",
  "verdict": "like",
  "chips": ["typography", "spacing"],
  "comment": "Strong serif hierarchy",
  "dwell_ms": 4200,
  "expanded": true,
  "viewed_mobile": false
}
```

Validation rules:
- `design_id`: required, string, exists in `taste_designs.id` and is part of the session's current `round_queue` (unless already recorded as an idempotent replay).
- `verdict`: required, one of `like`, `super_like`, `dislike`, `skip`.
- `chips`: optional array of distinct values from `layout`, `typography`, `colours`, `imagery`, `spacing`, `mood`, `details`, `too_busy`, `too_plain`, `feels_dated`, `feels_generic`.
- `comment`: nullable string, max 2000 chars.
- `dwell_ms`: nullable integer, min `0`, max `3600000`.
- `expanded`: optional boolean (default `false`).
- `viewed_mobile`: optional boolean (default `false`).

Responses:
- `201 Created` (new swipe recorded) or `200 OK` (idempotent replay with `idempotent_replay: true`):
```json
{
  "swipe_id": "01J...",
  "design_id": "01J...",
  "idempotent_replay": false,
  "session_status": "running",
  "round": { "...": "..." },
  "confidence": { "...": "..." },
  "can_finish": false,
  "can_undo": true,
  "round_just_completed": false,
  "converged_now": false,
  "reached_cap_now": false
}
```
- `422 Unprocessable Entity` on validation error, mismatched `Idempotency-Key`, or non-running session.

### 3. `DELETE /admin/taste/sessions/{session}/swipes/last`

Undoes the single most recent swipe only. Calling twice in a row returns `422`.

Response `200 OK`:
```json
{
  "undone_swipe_id": "01J...",
  "restored_design_id": "01J...",
  "session_status": "running",
  "round": { "...": "..." },
  "confidence": { "...": "..." },
  "can_finish": false,
  "can_undo": false
}
```

Errors:
- `422 Unprocessable Entity` when no swipe exists, the latest swipe was already undone, the latest swipe belongs to an earlier round, or the session is not `running`.

### 4. `POST /admin/taste/sessions/{session}/finish`

Concludes the session early (`status = concluded`). Rejected with `422` if active swipes `< min_swipes`.

Response `200 OK`:
```json
{
  "session_id": "01J...",
  "session_status": "concluded",
  "concluded_at": "2026-12-11T16:30:00+00:00",
  "total_swipes": 30,
  "confidence": { "...": "..." },
  "profile_url": "/admin/taste/projects/01J.../profile"
}
```

### 5. `GET /admin/taste/sessions/{session}/summary`

Returns 3–5 chips summarizing what the model is seeing so far for the round-break interstitial.

Response `200 OK`:
```json
{
  "round": 0,
  "total_swipes": 10,
  "headline": "Here's what we're seeing so far",
  "chips": [
    { "kind": "like", "label": "Likes: editorial, serif", "detail": "Strongest signals across 6 liked designs" },
    { "kind": "dislike", "label": "Dislikes: too busy, stark contrast", "detail": "Flagged on 3 disliked designs" },
    { "kind": "unclear", "label": "Unsure: density, spacing", "detail": "Mixed verdicts so far" }
  ],
  "skipped_count": 1
}
```
