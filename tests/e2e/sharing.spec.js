// Sharing a personal chat with a group (workspace) from the chat list.
const { test, expect } = require('@playwright/test');
const { collectPageErrors, openWorkspace } = require('./helpers');

/** Calls a frontend AJAX action from inside the page, with its search nonce. */
async function callAjax(page, action, fields) {
	return page.evaluate(async ({ action, fields }) => {
		const nonce = await globalThis.GewebAISearchShared.ensureSearchNonce();
		const body = new URLSearchParams({ action, nonce, ...fields });
		const response = await fetch(globalThis.geweb_aisearch.ajax_url, { method: 'POST', body, credentials: 'same-origin' });
		return response.json();
	}, { action, fields });
}

test.describe('Chat sharing', () => {
	test('a chat can be shared with a group and unshared again', async ({ page }) => {
		const errors = collectPageErrors(page);
		await openWorkspace(page);
		const workspaces = await page.evaluate(() => globalThis.geweb_aisearch.share_workspaces || []);
		test.skip(!workspaces.length, 'the signed-in user belongs to no workspace');

		const conversationId = `geweb-ai-e2e-share-${Date.now().toString(36)}`;
		const question = `E2E sharing check ${conversationId}`;
		const saved = await callAjax(page, 'geweb_save_frontend_conversation', {
			conversation_id: conversationId,
			summary: question,
			'messages[0][role]': 'user',
			'messages[0][content]': question,
			'messages[1][role]': 'model',
			'messages[1][content]': 'Shared answer',
		});
		expect(saved.success, 'the test chat is saved').toBe(true);

		try {
			await openWorkspace(page);
			const item = page.locator('.geweb-ai-overview-item--conversation', { hasText: question }).first();
			const chip = item.locator('.geweb-ai-overview-share-chip').first();
			await expect(chip).toHaveAttribute('aria-pressed', 'false');

			await chip.click();
			await expect(item.locator('.geweb-ai-overview-share-chip').first()).toHaveAttribute('aria-pressed', 'true');

			// The share is stored on the server, not only in the page.
			await openWorkspace(page);
			const reloadedChip = page.locator('.geweb-ai-overview-item--conversation', { hasText: question })
				.first().locator('.geweb-ai-overview-share-chip').first();
			await expect(reloadedChip).toHaveAttribute('aria-pressed', 'true');

			await reloadedChip.click();
			await expect(page.locator('.geweb-ai-overview-item--conversation', { hasText: question })
				.first().locator('.geweb-ai-overview-share-chip').first()).toHaveAttribute('aria-pressed', 'false');
			expect(errors, 'uncaught JavaScript errors').toEqual([]);
		} finally {
			await callAjax(page, 'geweb_frontend_delete_conversation', { conversation_id: conversationId });
		}
	});
});
