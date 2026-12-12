import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';

const SCREENSHOT_DIR = join('docs', 'screenshots', 'e2e');
const ADMIN_EMAIL = process.env.TASTE_DEMO_ADMIN_EMAIL ?? 'admin@taste-lab.local';
const ADMIN_PASSWORD = process.env.TASTE_DEMO_ADMIN_PASSWORD ?? 'Demo-admin-123!';

let shotIndex = 0;

async function shot(page: Page, viewport: string, label: string): Promise<void> {
    mkdirSync(SCREENSHOT_DIR, { recursive: true });
    shotIndex += 1;
    const name = `${viewport}-${String(shotIndex).padStart(2, '0')}-${label}.png`;
    await page.screenshot({ path: join(SCREENSHOT_DIR, name) });
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(() => {
        const el = document.scrollingElement;
        return el ? el.scrollWidth - window.innerWidth : 0;
    });
    expect(overflow, 'page must not overflow horizontally').toBeLessThanOrEqual(1);
}

async function login(page: Page): Promise<void> {
    await page.goto('/admin');
    await page.locator('#email').fill(ADMIN_EMAIL);
    await page.locator('#password').fill(ADMIN_PASSWORD);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.waitForURL(/taste\/projects|admin$/, { timeout: 30_000 });
}

test('full pilot flow: project -> swipe -> profile -> create -> export', async ({ page }, testInfo) => {
    const viewport = testInfo.project.name === 'mobile' ? 'mobile' : 'desktop';
    test.setTimeout(600_000);

    await login(page);

    // Projects list (demo badge must be visible in fake-AI mode).
    await page.goto('/admin/taste/projects');
    await expect(page.getByText('Projects', { exact: true }).first()).toBeVisible();
    await expect(page.getByTestId('demo-mode-badge')).toBeVisible();
    await page.waitForTimeout(800);
    await shot(page, viewport, 'projects');

    // Create a project.
    await page.getByRole('link', { name: 'New project' }).first().click();
    await page.locator('#project-name').fill(`E2E Pilot ${viewport}`);
    await page.locator('#project-brief').fill(
        '## Goal\nFlagship marketing site for the pilot rehearsal.\n\n## Pages\n- Home\n- Work\n- About',
    );
    // Filling the form scrolls the page; return to the top so the
    // in-flow demo badge is not captured under the sticky header.
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.waitForTimeout(300);
    await shot(page, viewport, 'create-project');
    await page.getByRole('button', { name: /Create project|Save/ }).click({ timeout: 15_000 });
    // Wait for the project show URL (not the /projects/create form URL).
    let projectId = '';
    await expect
        .poll(() => {
            const match = page.url().match(/\/taste\/projects\/([^/?#]+)/);
            projectId = match && match[1] !== 'create' ? match[1] : '';
            return projectId;
        }, { timeout: 30_000 })
        .not.toBe('');
    await page.waitForURL(new RegExp(`/taste/projects/${projectId}`));
    const projectUrl = `${new URL(page.url()).origin}/admin/taste/projects/${projectId}`;

    // Start an evaluation (blank) from the Evaluation tab.
    await page.getByRole('link', { name: 'Evaluation' }).first().click({ timeout: 15_000 });
    await page.getByRole('button', { name: 'Start evaluation' }).click({ timeout: 15_000 });
    const startSwiping = page.getByRole('link', { name: /Start swiping|Resume swiping/ });
    try {
        await expect(startSwiping).toBeVisible({ timeout: 10_000 });
    } catch {
        await page.goto(`${projectUrl}/evaluation`);
    }
    await startSwiping.click({ timeout: 15_000 });
    await page.waitForURL(/swipe/, { timeout: 30_000 });

    const like = page.getByTestId('verdict-like');
    const dislike = page.getByTestId('verdict-dislike');
    const superLike = page.getByTestId('verdict-super-like');
    const whyDone = page.getByTestId('why-done-button');
    const undoButton = page.getByTestId('undo-button');

    await expect(like).toBeVisible();
    await expect(page.getByTestId('demo-mode-badge')).toBeVisible();
    // Wait for the first card image to actually load and finish its
    // blur-placeholder fade-in (blur placeholder -> opaque image).
    await page.waitForFunction(() => {
        const img = document.querySelector('[data-testid="swipe-card"] img[alt="Website fold screenshot"]');
        return img instanceof HTMLImageElement && img.complete && img.naturalWidth > 0
            && getComputedStyle(img).opacity === '1';
    }, undefined, { timeout: 20_000 }).catch(() => undefined);
    await expectNoHorizontalOverflow(page);
    await shot(page, viewport, 'swipe-cold-start');

    // Expand flyout (Space), then close it.
    await page.keyboard.press('Space');
    await page.waitForTimeout(2500);
    await shot(page, viewport, 'swipe-expand');
    await page.keyboard.press('Escape');

    // 1) Like + why chip.
    await like.click();
    await page.getByTestId('why-chip-typography').click();
    await shot(page, viewport, 'swipe-why-chips');
    await whyDone.click();
    await expect(undoButton).toBeEnabled({ timeout: 15_000 });

    // 2) Super like + comment.
    await superLike.click();
    await page.getByRole('button', { name: 'Comment' }).first().click();
    await page.getByTestId('comment-input').fill('Love the serif typography and warm colours');
    await page.keyboard.press('Enter');
    await whyDone.click();
    await expect(undoButton).toBeEnabled({ timeout: 15_000 });

    // 3) Dislike, then undo it (UX check: undo becomes disabled again).
    await dislike.click();
    await whyDone.waitFor({ state: 'visible', timeout: 10_000 }).catch(() => undefined);
    if (await whyDone.isVisible().catch(() => false)) {
        await whyDone.click();
    }
    await expect(undoButton).toBeEnabled({ timeout: 15_000 });
    await undoButton.click();
    await expect(undoButton).toBeDisabled({ timeout: 15_000 });

    // Swipe through the rest of cold start + rounds until finish/converged.
    const pattern = [like, like, dislike, like, superLike, like, dislike, like];
    let acted = 3;
    let roundBreakShot = false;
    let converged = false;

    for (let i = 0; i < 90 && !converged; i++) {
        if (await page.getByTestId('see-profile-button').isVisible().catch(() => false)) {
            converged = true;
            break;
        }

        const continueButton = page.getByTestId('continue-round-button');
        if (await continueButton.isVisible().catch(() => false)) {
            try {
                await expect(continueButton).toBeEnabled({ timeout: 90_000 });
            } catch (error) {
                const blocker = page.getByTestId('round-sync-blocker');
                const blockerText = (await blocker.isVisible().catch(() => false))
                    ? await blocker.innerText()
                    : '(no sync blocker visible)';
                const cardVisible = await page.getByTestId('verdict-like').isVisible().catch(() => false);
                throw new Error(
                    `Continue stayed disabled at round break. Blocker: ${blockerText}; card visible again: ${cardVisible}`,
                    { cause: error },
                );
            }
            if (!roundBreakShot) {
                // Let the round summary finish loading (skeleton shimmer -> findings).
                await page.waitForFunction(
                    () => !document.querySelector('.sunrice-shimmer'),
                    undefined,
                    { timeout: 15_000 },
                ).catch(() => undefined);
                await shot(page, viewport, 'swipe-round-break');
                roundBreakShot = true;
            }
            await continueButton.click({ timeout: 15_000 });
            // Wait until the next round's card replaces the round-break view,
            // otherwise the loop re-detects the (now advancing) Continue button.
            await expect(page.getByTestId('verdict-like')).toBeVisible({ timeout: 30_000 });
            continue;
        }

        const finishButton = page.getByTestId('finish-button');
        if (acted >= 30 && (await finishButton.isVisible().catch(() => false))) {
            await finishButton.click({ timeout: 30_000 });
            await page.getByTestId('see-profile-button').waitFor({ timeout: 60_000 });
            converged = true;
            break;
        }

        if (!(await like.isVisible().catch(() => false))) {
            await page.waitForTimeout(500);
            continue;
        }

        await pattern[i % pattern.length].click({ timeout: 15_000 });
        acted += 1;

        // Flush the staged swipe promptly via the Why-chips Done button.
        await page.waitForTimeout(250);
        if (await whyDone.isVisible().catch(() => false)) {
            await whyDone.click();
        }
        await page.waitForTimeout(150);
    }

    expect(converged, 'session must converge or offer finish').toBeTruthy();
    await shot(page, viewport, 'swipe-converged');

    // Profile: generated (queued job runs synchronously in this env).
    await page.getByTestId('see-profile-button').click();
    const generateNow = page.getByRole('button', { name: 'Generate profile now' });
    if (await generateNow.isVisible().catch(() => false)) {
        await generateNow.click();
    }
    await expect(page.getByRole('button', { name: 'Confirm profile' })).toBeVisible({ timeout: 60_000 });
    await expectNoHorizontalOverflow(page);
    // Let the transient session toast clear so it does not cover the header.
    await page.waitForTimeout(5000);
    await shot(page, viewport, 'profile-board');

    // Override: open the first trait chip, move it to Dislike, apply.
    const firstChip = page.locator('button').filter({ hasText: '%' }).first();
    await expect(firstChip).toBeVisible();
    await firstChip.click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('button', { name: 'Dislike', exact: true }).click();
    await dialog.getByRole('button', { name: 'Apply override' }).click();
    await expect(page.getByText('overrides', { exact: false }).first()).toBeVisible({ timeout: 15_000 });
    await page.waitForTimeout(5000);
    await shot(page, viewport, 'profile-override');

    // Pin a moodboard reference ("This is exactly it").
    const pinButton = page.getByRole('button', { name: 'This is exactly it' }).first();
    await expect(pinButton).toBeVisible({ timeout: 15_000 });
    await pinButton.click();
    await expect(page.getByRole('button', { name: 'Pinned' }).first()).toBeVisible({ timeout: 15_000 });

    // Confirm the profile.
    await page.getByRole('button', { name: 'Confirm profile' }).click();
    await expect(page.getByText(/Confirmed/).first()).toBeVisible({ timeout: 30_000 });
    await page.waitForTimeout(5000);
    await shot(page, viewport, 'profile-confirmed');

    // Create run.
    await page.goto(`${projectUrl}/create`);
    await expect(page.getByRole('button', { name: 'Run Create' })).toBeEnabled({ timeout: 30_000 });
    await page.getByRole('button', { name: 'Run Create' }).click();

    const foldShot = page.locator('img[alt*="fold screenshot"]').first();
    await expect(foldShot).toBeVisible({ timeout: 300_000 });
    await expect(page.getByText(/references synthesized/)).toBeVisible();
    // Frame the first direction preview itself (below the sticky admin
    // header, which has scroll-margin on the direction block) rather
    // than scrolling its fold screenshot to the viewport top.
    const directionHeading = page.getByRole('heading', { name: /^Direction 1\b/ }).first();
    // Align the heading to the top, then back off so the heading, its
    // leaning line, and the preview frame clear the sticky admin header.
    await directionHeading.evaluate((el) => {
        el.scrollIntoView({ block: 'start' });
        window.scrollBy(0, -140);
    });
    await page.waitForTimeout(5000);
    await expectNoHorizontalOverflow(page);
    await shot(page, viewport, 'create-review-sheet');

    // In fake-AI demo mode the clone check is synthetic/incomplete, so a
    // reviewer must record a decision before the ZIP unblocks.
    const reviewNote = page.getByLabel(/Reviewer note for/).first();
    if (await reviewNote.isVisible().catch(() => false)) {
        await reviewNote.fill('Reviewed the direction against its references in the pilot rehearsal.');
        await page.getByRole('button', { name: 'Approve export' }).first().click();
    }

    // Export ZIP of the first direction.
    const zipLink = page.locator('a[href*="export.zip"]').first();
    await expect(zipLink).toBeVisible();
    const downloadPromise = page.waitForEvent('download', { timeout: 30_000 });
    await zipLink.click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toContain('.zip');
    const zipPath = await download.path();
    expect(zipPath).toBeTruthy();
});
