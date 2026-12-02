const { execFileSync } = require('node:child_process');
const { test, expect } = require('@playwright/test');
const { collectPageErrors } = require('./helpers');

function fixture(mode) {
	execFileSync('npx', ['wp-env', 'run', 'cli', 'wp', 'eval-file', '/var/www/html/wp-content/plugins/avpvh-ai-search/tests/e2e/fixtures/broker.php', mode], { stdio: 'pipe', timeout: 20_000 });
}

test('a broker key can be selected and access requested through the panel', async ({ page, baseURL }) => {
	test.skip(!/^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?\/?$/.test(baseURL), 'The fixture requires local wp-env.');
	fixture('setup');
	try {
		const errors = collectPageErrors(page);
		await page.goto('/ai-search/');
		const panel = page.locator('details.geweb-ai-user-key');
		await panel.locator('summary').click();
		const radio = panel.locator('input[value="b:kfixture"]');
		await expect(panel).toContainText('Fixture budget (from Fixture group)');
		await radio.check();
		await expect(panel.locator('.geweb-ai-user-key-status')).toContainText('Your AI answers now use:');
		await page.reload();
		await panel.locator('summary').click();
		await expect(radio).toBeChecked();
		await panel.locator('select[name="node"]').selectOption('tenant:child');
		await panel.locator('input[name="note"]').fill('Fixture access request');
		await panel.getByRole('button', { name: 'Request', exact: true }).click();
		await expect(panel.locator('.geweb-ai-user-key-status')).toContainText('sent to the group admins');
		expect(errors).toEqual([]);
	} finally {
		fixture('cleanup');
	}
});
