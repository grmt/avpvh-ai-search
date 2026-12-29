// Admin screens (desktop only).
const { test, expect } = require('@playwright/test');
const { ADMIN_PAGE, allowsWrites, collectPageErrors, demoPause, postAdminAjax } = require('./helpers');

test.describe('Admin settings', () => {
	test('General tab shows the model table with a working filter', async ({ page }) => {
		const errors = collectPageErrors(page);
		await page.goto(`${ADMIN_PAGE}&geweb_tab=general`);

		const table = page.locator('.geweb-model-diagnostics-table');
		await expect(table).toBeVisible();
		const rows = table.locator('tbody tr');
		await expect(rows.first()).toBeVisible();
		const total = await rows.count();
		const count = page.locator('.geweb-model-filter-count');
		// Retired models are hidden by default, so the counter may already show.
		const initialCount = (await count.textContent()) || '';

		await page.locator('.geweb-model-filter-search').fill('gemini-4');
		await expect(rows.filter({ visible: true }).first()).toContainText('gemini-4');
		const shown = await rows.filter({ visible: true }).count();
		expect(shown).toBeGreaterThan(0);
		expect(shown).toBeLessThan(total);
		await expect(count).toContainText(`Showing ${shown} of`);
		await demoPause(page);

		await page.locator('.geweb-model-filter-search').fill('');
		await expect(count).toHaveText(initialCount);

		await page.locator('.geweb-model-filter-hide-retired').uncheck();
		await expect(count, 'all models shown when retired ones are included').toHaveText('');
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});

	test('other tabs load their lists when opened, not with the page', async ({ page }) => {
		const errors = collectPageErrors(page);
		await page.goto(`${ADMIN_PAGE}&geweb_tab=general`);

		// Built later: the containers start empty and ask to be loaded.
		for (const id of ['geweb-referenced-documents-container', 'geweb-conversations-container']) {
			await expect(page.locator(`#${id}`)).toHaveAttribute('data-needs-refresh', '1');
		}

		await page.locator('.nav-tab-wrapper [data-geweb-tab="documents"]').click();
		await expect(page.locator('#geweb-referenced-documents-container')).toHaveAttribute('data-needs-refresh', '0', { timeout: 60_000 });
		await page.locator('.nav-tab-wrapper [data-geweb-tab="conversations"]').click();
		await expect(page.locator('#geweb-conversations-container')).toHaveAttribute('data-needs-refresh', '0', { timeout: 60_000 });
		await expect(page.locator('#geweb-conversations-container')).not.toContainText('Loading chats...');
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});

	test('a stale save is refused with 409 and can be retried', async ({ page, baseURL }) => {
		test.skip(!allowsWrites(baseURL), 'changes settings; only on local sites or with E2E_ALLOW_WRITES=1');

		await page.goto(`${ADMIN_PAGE}&geweb_tab=prompts`);
		const state = await page.evaluate(() => ({
			nonce: String(globalThis.gewebAisearchAdmin?.adminActionNonce || ''),
			revision: String(document.getElementById('geweb_ai_search_group_revision')?.value || ''),
		}));
		expect(state.nonce, 'admin action nonce').not.toBe('');
		expect(state.revision, 'group revision field').not.toBe('');

		const first = await postAdminAjax(page, {
			action: 'geweb_clear_prompt_history',
			nonce: state.nonce,
			group_revision: state.revision,
		});
		expect(first.status).toBe(200);
		expect(first.body?.success).toBe(true);

		const stale = await postAdminAjax(page, {
			action: 'geweb_clear_prompt_history',
			nonce: state.nonce,
			group_revision: state.revision,
		});
		expect(stale.status, 'second save with the old revision').toBe(409);
		const current = String(stale.body?.data?.current_revision || '');
		expect(current).not.toBe('');

		const retry = await postAdminAjax(page, {
			action: 'geweb_clear_prompt_history',
			nonce: state.nonce,
			group_revision: current,
		});
		expect(retry.status).toBe(200);
		expect(retry.body?.success).toBe(true);
	});
	test('Save Settings confirms the save', async ({ page, baseURL }) => {
		test.skip(!allowsWrites(baseURL), 'saves settings; only on local sites or with E2E_ALLOW_WRITES=1');
		const errors = collectPageErrors(page);
		await page.goto(`${ADMIN_PAGE}&geweb_tab=general`);

		// Save the form as it is: the button only needs to be clickable.
		await page.locator('#geweb-save-settings').evaluate((button) => {
			button.disabled = false;
		});
		await Promise.all([
			page.waitForURL(/geweb_saved=1|page=geweb-ai-search/),
			page.locator('#geweb-save-settings').click(),
		]);

		await expect(page.locator('.geweb-ai-settings-saved-notice')).toContainText('Settings saved.');
		// WordPress strips the flag again, so a reload shows no stale notice.
		await expect.poll(() => page.url()).not.toContain('geweb_saved');
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});

	test('the pause after an update is explained instead of failing silently', async ({ page }) => {
		const errors = collectPageErrors(page);
		await page.goto(`${ADMIN_PAGE}&geweb_tab=general`);

		// Answer the next list request the way the server does during the pause.
		await page.route('**/admin-ajax.php', (route) => route.fulfill({
			status: 503,
			contentType: 'application/json',
			body: JSON.stringify({
				success: false,
				data: { message: 'AV-PvH AI Search is updating. Files are temporarily unavailable.', plugin_updating: true, retry_after: 2 },
			}),
		}));
		await page.locator('.nav-tab-wrapper [data-geweb-tab="documents"]').click();

		const notice = page.locator('#geweb-ai-update-pause-notice');
		await expect(notice).toContainText('Files are temporarily unavailable.');
		await expect(notice).toContainText(/Try again in \d+ s\./);
		await expect(notice).toContainText('The update is done.', { timeout: 10_000 });
		await expect(notice.locator('.geweb-ai-update-pause-reload')).toBeVisible();
		await page.unroute('**/admin-ajax.php');
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});
});
