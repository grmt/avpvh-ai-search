const path = require('path');
const { test, expect } = require('@playwright/test');

const root = path.join(__dirname, '..', '..');

test.beforeEach(async ({ page }) => {
	await page.setContent('<!doctype html><html><body></body></html>');
	await page.evaluate(() => {
		// No workspace markup: initialization exits before binding UI events.
		globalThis.jQuery = () => ({ length: 0, ready: (callback) => callback(globalThis.jQuery) });
		globalThis.GewebAISearchShared = { ensureSearchNonce: () => Promise.resolve('test-nonce') };
		globalThis.securityExecutions = 0;
	});
	for (const file of ['assets/js/admin-utils.js', 'assets/js/admin-markdown.js', 'assets/js/markdown-renderer.js', 'assets/js/ai-sources.js', 'assets/script.js']) {
		await page.addScriptTag({ path: path.join(root, file) });
	}
});

test('sanitizers keep active HTML inert before and after insertion', async ({ page }) => {
	const requests = [];
	await page.route('https://security.invalid/**', (route) => {
		requests.push(route.request().url());
		return route.abort();
	});
	const results = await page.evaluate(() => {
		const payloads = [
			'<img src="https://security.invalid/probe" onerror="globalThis.securityExecutions++"><p>safe</p>',
			'<svg onload="globalThis.securityExecutions++"><a href="javascript:alert(1)">link</a></svg>',
			'<iframe srcdoc="<script>parent.securityExecutions++</script>"></iframe><p onclick="globalThis.securityExecutions++">safe</p>',
			'<math><mtext><table><mglyph><style><!--</style><img title="--><img src=https://security.invalid/nested onerror=globalThis.securityExecutions++>">',
		];
		const sanitizers = [
			(html) => globalThis.GewebAIChat.sanitizeAnswer(html),
			(html) => globalThis.GewebAISearchSourceMethods.sanitizeChunkHtml(html),
			(html) => globalThis.GewebAisearchMarkdown.sanitizeHtml(html),
			(html) => globalThis.GewebAISearchAdminMarkdown.sanitizePreviewHtml(html),
		];
		return sanitizers.flatMap((sanitize) => payloads.map((payload) => {
			const output = sanitize(payload);
			const div = document.createElement('div');
			div.innerHTML = output;
			document.body.append(div);
			return { output, unsafe: Boolean(div.querySelector('img,svg,iframe,script,[onerror],[onload],[onclick],a[href^="javascript:"]')) };
		}));
	});
	// Allow queued image errors and load handlers to run if any escaped cleanup.
	await page.waitForTimeout(100);
	expect(results.every((result) => !result.unsafe), JSON.stringify(results)).toBe(true);
	expect(await page.evaluate(() => globalThis.securityExecutions)).toBe(0);
	expect(requests).toEqual([]);
});

test('Markdown sanitizers discard active subtrees and restrict anchor IDs', async ({ page }) => {
	const results = await page.evaluate(() => {
		const payload = '<p>before</p><script>DROP_SCRIPT_TEXT</script><style>DROP_STYLE_TEXT</style>'
			+ '<svg><a id="foreign">DROP_SVG_TEXT</a></svg><math><mtext>DROP_MATH_TEXT</mtext></math>'
			+ '<object><p>DROP_OBJECT_TEXT</p></object><iframe>DROP_IFRAME_TEXT</iframe>'
			+ '<section><p id="clobber">retained text</p></section><a id="note-1" href="#note-1">anchor</a>'
			+ '<a id="invalid id" href="https://example.test/">external</a>';
		return [globalThis.GewebAisearchMarkdown.sanitizeHtml, globalThis.GewebAISearchAdminMarkdown.sanitizePreviewHtml].map((sanitize) => {
			const output = sanitize(payload);
			const container = document.createElement('div');
			container.innerHTML = output;
			return {
				text: container.textContent,
				ids: Array.from(container.querySelectorAll('[id]'), (element) => ({ tag: element.tagName, id: element.id })),
				unsafe: Boolean(container.querySelector('script,style,svg,math,object,iframe')),
			};
		});
	});
	for (const result of results) {
		expect(result.text).toContain('retained text');
		expect(result.text).not.toContain('DROP_');
		expect(result.ids).toEqual([{ tag: 'A', id: 'note-1' }]);
		expect(result.unsafe).toBe(false);
	}
});

test('HTML decoders and error extraction never activate markup', async ({ page }) => {
	const result = await page.evaluate(() => {
		const payload = '</textarea><img src=x onerror="globalThis.securityExecutions++">';
		return {
			decoded: globalThis.GewebAISearchAdminUtils.decodeHtmlEntities('&lt;b&gt;safe&lt;/b&gt;' + payload),
			error: globalThis.GewebAIChat.getAjaxErrorMessage({ responseText: '<img src=x onerror="globalThis.securityExecutions++"><p>Request failed</p>' }, 'fallback'),
		};
	});
	await page.waitForTimeout(100);
	expect(result.decoded).toBe('<b>safe</b></textarea><img src=x onerror="globalThis.securityExecutions++">');
	expect(result.error).toBe('Request failed');
	expect(await page.evaluate(() => globalThis.securityExecutions)).toBe(0);
});

test('source extraction and highlighting do not activate untrusted markup', async ({ page }) => {
	await page.evaluate(() => {
		const methods = globalThis.GewebAISearchSourceMethods;
		const payload = '<img src=x onerror="globalThis.securityExecutions++"><p>safe phrase</p>';
		methods.highlightMatchPhraseInHtml(payload, 'safe');
		methods.extractSourcesFromAnswerText(payload, new Set());
	});
	await page.waitForTimeout(100);
	expect(await page.evaluate(() => globalThis.securityExecutions)).toBe(0);
});
