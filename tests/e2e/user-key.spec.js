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
