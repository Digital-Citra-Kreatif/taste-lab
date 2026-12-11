# W10 Swipe UI — Manual QA Checklist

1. **Entry & focus mode**
   - Open a project's **Evaluation** tab and start a session.
   - Click **Start swiping** (or **Resume swiping** when swipes exist).
   - Confirm the admin sidebar and header collapse (`bare` focus mode) and zero horizontal overflow occurs at 1440 px desktop and 390 px mobile.
2. **Card, blur placeholder, and expand flyout**
   - Confirm the `fold` screenshot renders inside the card with a BlurHash placeholder while loading.
   - Tap/click the card or press `Space`: verify the full-page flyout opens over a darkened backdrop with a plain `X` close button.
   - Confirm **Show source** is off by default; toggle it on and verify site name, source, and URL appear.
   - Toggle **Desktop / Mobile** in the flyout and verify the 390 px capture displays.
3. **Verdicts: gestures, keyboard, and buttons**
   - Drag left (`Dislike`), right (`Like`), up (`Super like`), down (`Skip`): verify spring snap-back below threshold and smooth exit above threshold.
   - Press `←`, `→`, `↑`, `↓`, `Space` (expand), `C` (comment), `Z` (undo). Confirm shortcuts are ignored while typing inside the comment input.
   - Confirm the 4 verdict buttons are comfortably tappable on a 390 px phone.
4. **Why chips & non-blocking comment**
   - After a verdict, confirm the 11 why chips appear for ~2 s (pausing on interaction) while the next card is already interactive.
   - Add a comment via `C` before or right after a verdict and confirm it does not block swiping.
5. **Undo, resume, prefetch, and failure handling**
   - Press `Z` / click **Undo**: confirm the last card returns and a second consecutive undo is disabled.
   - Refresh mid-round and on the round-break screen: confirm the session resumes at the exact round and position.
   - Simulate a 500 error on `POST /swipes`: verify the next card in the round still appears immediately, while **Continue** on the round-break screen is blocked until **Retry sync** succeeds.
6. **Round break, convergence, and finish early**
   - Finish a round and verify `"Here's what we're seeing so far"` shows 3–5 chips; tap **Continue** to start the next round.
   - Before `min_swipes`, verify **I'm done** is hidden; after `min_swipes`, click **I'm done** and verify the concluded screen offers **See my profile** and **Keep going**.
7. **Telemetry**
   - Inspect `taste_swipes` and verify `dwell_ms`, `expanded`, `viewed_mobile`, `chips`, and `comment` are stored accurately.
