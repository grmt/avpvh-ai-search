// Letters written from chats: the composer in the chat list, and the
// e-mail / Word downloads on a letter page.
const { execFileSync } = require('child_process');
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

/** WP-CLI on the local wp-env site; only available there. */
function wpCli(args) {
	return execFileSync('npx', ['wp-env', 'run', 'cli', 'wp', ...args], { encoding: 'utf8' }).trim();
}

test.describe('Letters from chats', () => {
	test('chats can be selected for a letter', async ({ page }) => {
		const errors = collectPageErrors(page);
		await openWorkspace(page);
		const workspaces = await page.evaluate(() => globalThis.geweb_aisearch.share_workspaces || []);
		test.skip(!workspaces.length, 'the signed-in user belongs to no workspace');

		const conversationId = `geweb-ai-e2e-letter-${Date.now().toString(36)}`;
		const question = `E2E letter check ${conversationId}`;
		await callAjax(page, 'geweb_save_frontend_conversation', {
			conversation_id: conversationId,
			summary: question,
			'messages[0][role]': 'user',
			'messages[0][content]': question,
			'messages[1][role]': 'model',
			'messages[1][content]': 'Answer',
		});

		try {
			await openWorkspace(page);
			await page.locator('.geweb-ai-letter-toggle').click();
			const create = page.locator('.geweb-ai-letter-create');
			await expect(create).toBeDisabled();

			const item = page.locator('.geweb-ai-overview-item--conversation', { hasText: question }).first();
			await item.click();
			await expect(item).toHaveClass(/is-letter-selected/);
			await expect(page.locator('.geweb-ai-letter-count')).toContainText('1');
			await page.locator('.geweb-ai-letter-instruction').fill('Write a short letter to the trustee.');
			await expect(create).toBeEnabled();

			// Without a working AI key the request ends with a message, not a hanging spinner.
			if (process.env.E2E_HAS_GEMINI_KEY !== '1') {
				await create.click();
				const status = page.locator('.geweb-ai-letter-status');
				await expect(status).not.toHaveText(/Writing the letter/, { timeout: 60_000 });
				await expect(status).not.toBeEmpty();
				await expect(create).toBeEnabled();
			}

			// Selecting does not open the chat; closing the composer clears the selection.
			await page.locator('.geweb-ai-letter-toggle').click();
			await expect(page.locator('.geweb-ai-letter-composer')).toHaveCount(0);
			expect(errors, 'uncaught JavaScript errors').toEqual([]);
		} finally {
			await callAjax(page, 'geweb_frontend_delete_conversation', { conversation_id: conversationId });
		}
	});

	test('a letter page offers the e-mail draft and the Word document', async ({ page }) => {
		test.skip(Boolean(process.env.WP_BASE_URL), 'creates its page through wp-env');
		const meta = JSON.stringify({
			_geweb_letter: {
				instruction: 'E2E',
				markdown: '# E2E letter\n\nThe claim is EUR 12,000 [1].',
				references: [{ title: 'Request', url: 'https://example.test/request.pdf', text: 'The claim is EUR 12,000.' }],
			},
		});
		const pageId = wpCli(['post', 'create', '--post_type=page', '--post_status=publish', '--post_title=E2E letter',
			'--post_content=<p>The claim is EUR 12,000.</p>', `--meta_input=${meta}`, '--porcelain']);

		try {
			await page.goto(`/?page_id=${pageId}`);
			const actions = page.locator('.geweb-letter-actions');
			await expect(actions).toBeVisible();

			const [word] = await Promise.all([page.waitForEvent('download'), actions.locator('a', { hasText: 'Word' }).click()]);
			expect(word.suggestedFilename()).toMatch(/\.docx$/);
			const wordBytes = require('fs').readFileSync(await word.path());
			expect(wordBytes.subarray(0, 2).toString()).toBe('PK');

			const [mail] = await Promise.all([page.waitForEvent('download'), actions.locator('a', { hasText: 'E-mail' }).click()]);
			expect(mail.suggestedFilename()).toMatch(/\.eml$/);
			const mailText = require('fs').readFileSync(await mail.path(), 'utf8');
			expect(mailText).toContain('X-Unsent: 1');
			expect(mailText).toContain('Subject: E2E letter');
		} finally {
			wpCli(['post', 'delete', pageId, '--force']);
		}
	});
});
