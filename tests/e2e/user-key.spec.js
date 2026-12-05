// "Your Gemini key" in the workspace toolbar: users bring their own key for AI answers.
const { test, expect } = require('@playwright/test');
const { collectPageErrors, openWorkspace } = require('./helpers');

test.describe('Own Gemini key', () => {
	test('the toolbar panel explains the key and refuses something that is not one', async ({ page }) => {
		const errors = collectPageErrors(page);
		await openWorkspace(page);

		const panel = page.locator('details.geweb-ai-user-key');
		await expect(panel.locator('summary')).toContainText('Your Gemini key');
		await panel.locator('summary').click();
		await expect(panel.locator('.geweb-ai-user-key-help')).toContainText('billed to you');
		await expect(panel.locator('.geweb-ai-user-key-delete')).toBeHidden();

		await panel.locator('#geweb-ai-user-key-input').fill('not-a-key');
		await panel.getByRole('button', { name: 'Save' }).click();
		await expect(panel.locator('.geweb-ai-user-key-status.is-error')).toContainText('does not look like a Gemini API key');
		await page.screenshot({ path: 'test-results/e2e/user-key-panel.png' });
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});
});

test.describe('Shared group keys', () => {
	test('a group admin reaches the key page from the panel and a bad key is refused', async ({ page }) => {
		const errors = collectPageErrors(page);
		await openWorkspace(page);
		const panel = page.locator('details.geweb-ai-user-key');
		await panel.locator('summary').click();
		await expect(panel.locator('.geweb-ai-key-choice legend')).toHaveText('Key for your AI answers');

		await panel.getByRole('link', { name: 'Manage shared keys and usage' }).click();
		await expect(page.locator('.geweb-ai-keys-page h1')).toHaveText('Shared Gemini keys');
		await expect(page.locator('.geweb-ai-keys-page')).toContainText('No AI requests with these keys yet.');

		const add = page.locator('.geweb-ai-keys-form').filter({ has: page.locator('input[name="label"]') });
		await add.locator('input[name="label"]').fill('Test budget');
		await add.locator('input[name="api_key"]').fill('not-a-key');
		await add.getByRole('button', { name: 'Add key' }).click();
		await expect(page.locator('.geweb-ai-keys-notice')).toHaveText('Give the key a name and paste a Gemini API key.');
		await page.screenshot({ path: 'test-results/e2e/shared-keys-page.png', fullPage: true });
		expect(errors, 'uncaught JavaScript errors').toEqual([]);
	});
});
