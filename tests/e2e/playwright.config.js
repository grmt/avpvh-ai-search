// Browser tests for the AI workspace and admin screens, on grmt/wp-plugin-ci's
// shared Playwright setup (login once, screen sizes, failure artefacts).
//
// Default target: the local wp-env site (npm run e2e:env:start).
// Another site: set WP_BASE_URL, WP_USERNAME and WP_PASSWORD (see tests/e2e/README.md).
const { defineWpConfig } = require('wp-plugin-ci/playwright');

// E2E_BROWSER_CHANNEL=chrome uses the installed Google Chrome instead of
// Playwright's own Chromium.
const channel = process.env.E2E_BROWSER_CHANNEL || undefined;
const phone = { isMobile: true, hasTouch: true, deviceScaleFactor: 2.6 };

module.exports = defineWpConfig({
	testDir: __dirname,
	port: 8890,
	// Every test runs on desktop; the other sizes run the tests tagged @layout.
	layoutTag: /@layout/,
	sizes: [
		{ name: 'desktop', testIgnore: /sanitizers\.spec\.js/ },
		{ name: 'narrow-desktop', use: { viewport: { width: 412, height: 925 } } },
		{ name: 'mobile', use: { viewport: { width: 412, height: 925 }, ...phone } },
		{ name: 'mobile-landscape', use: { viewport: { width: 925, height: 412 }, ...phone } },
		'tablet',
	],
	projects: [
		// The sanitizers run on a blank page, logged out.
		{ name: 'security', testDir: __dirname, testMatch: /sanitizers\.spec\.js/, use: { browserName: 'chromium', channel } },
	],
});
