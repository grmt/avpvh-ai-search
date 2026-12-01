// The workspace search box searches the Meilisearch passage index. Needs a
// Meilisearch next to the test site (E2E_MEILISEARCH=1, see tests/e2e/README.md).
const { test, expect } = require('@playwright/test');
const { collectPageErrors, openWorkspace } = require('./helpers');

test.describe('Passage search', () => {
	test.skip(process.env.E2E_MEILISEARCH !== '1', 'needs a Meilisearch next to the test site');

	test('the search box shows matching passages with their section', async ({ page }) => {
		const errors = collectPageErrors(page);
		const aiRequests = [];
		page.on('request', (request) => {
			if (/action=geweb_ai_chat\b/.test(request.postData() || '')) {
				aiRequests.push(request.url());
			}
		});
		await openWorkspace(page);
		// The search panel starts collapsed: its 🔎 opens it, then the box takes the query.
		const panel = page.locator('.geweb-ai-search-results-panel').first();
		if (/\bis-collapsed\b/.test(String(await panel.getAttribute('class')))) {
			await page.locator('.geweb-ai-panel-collapse[data-panel-toggle="search"]').first().click();
		}
		const input = page.locator('.geweb-ai-inline-search-form input[name="s"]');
		await input.fill('rente');
		await input.press('Enter');

		const result = page.locator('.geweb-ai-passage-result').first();
		await expect(result).toBeVisible();
		await expect(result.locator('.geweb-ai-passage-heading')).toContainText('Wettelijke rente');
		await expect(result.locator('mark').first()).toHaveText(/rente/i);
		await expect(result.locator('a')).toHaveAttribute('href', /geweb_ai_match=rente/);
		await page.locator('.geweb-ai-search-results-panel').first().screenshot({ path: 'test-results/e2e/passage-search-results.png' });
		// Searching is not a question for the AI.
		await expect(page.locator('#geweb-ai-search-textarea, .geweb-ai-question-input, textarea').first()).not.toHaveValue('rente');
		expect(aiRequests, 'no AI request for a plain search').toEqual([]);
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});

	test('the Files tab rebuilds the index and shows its size', async ({ page }) => {
		const errors = collectPageErrors(page);
		await page.goto('/wp-admin/admin.php?page=geweb-ai-search&geweb_tab=documents');
		const status = page.locator('#geweb-passage-index-status');
		await expect(status).toContainText(/passages in the index|not been built/);

		await page.locator('#geweb-passage-index-rebuild').click();
		await expect(status).toContainText('Rebuilt from', { timeout: 60_000 });
		await expect(status).toContainText(/\d+ passages in the index/, { timeout: 30_000 });
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});
});

