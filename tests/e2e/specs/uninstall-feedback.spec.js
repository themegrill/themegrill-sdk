/**
 * WordPress dependencies
 */
import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const PLUGIN_SLUG = 'tg-feedback-sample';
const ROW = `tr[data-slug="${PLUGIN_SLUG}"]`;
const OTHER_LABEL = 'I have a different reason';
const OPTIONAL_LABELS = [
	'I found a better plugin',
	'I could not get the plugin to work',
	"It's a temporary deactivation. I'm just debugging an issue.",
	'I no longer need the plugin',
];

test.describe('Plugin deactivation feedback popup', () => {
	let popup;
	let submit;

	test.beforeEach(async ({ admin, page, requestUtils }) => {
		await requestUtils.activatePlugin(PLUGIN_SLUG);
		await admin.visitAdminPage('plugins.php');
		await page.locator(`#deactivate-${PLUGIN_SLUG}`).click();

		popup = page.locator('.tgsdk-plugin-uninstall-feedback-popup');
		submit = popup.locator('input.button-primary');
		await expect(popup).toBeVisible();
	});

	test.afterEach(async ({ requestUtils }) => {
		await requestUtils.activatePlugin(PLUGIN_SLUG);
	});

	test('shows the new heading, note and skip link', async () => {
		await expect(popup.getByRole('heading', { name: 'Quick feedback before you go' })).toBeVisible();
		await expect(popup.getByText('Takes about 10 seconds')).toBeVisible();
		await expect(popup.getByRole('link', { name: 'Skip & Deactivate' })).toBeVisible();
		await expect(popup.locator('.popup--form li').last()).toContainText(OTHER_LABEL);
		await expect(submit).toBeDisabled();
	});

	test('"different reason" needs 10 non-whitespace characters', async () => {
		await popup.getByText(OTHER_LABEL).click();
		const textarea = popup.locator('li.is-selected textarea');
		const counter = popup.locator('.tgsdk-char-counter');

		await expect(counter).toHaveText('* 0/10 characters');
		await expect(submit).toBeDisabled();

		// Spaces and line breaks do not count.
		await textarea.fill('abc defg h\n\n      ');
		await expect(counter).toHaveText('* 8/10 characters');
		await expect(submit).toBeDisabled();

		await textarea.fill('abcdefghi');
		await expect(submit).toBeDisabled();

		await textarea.fill('abcdefghij');
		await expect(counter).toHaveText('* 10/10 characters');
		await expect(submit).toBeEnabled();

		// Going back under the limit disables it again.
		await textarea.fill('abc');
		await expect(submit).toBeDisabled();
	});

	test('whitespace such as U+0085 and U+FEFF is not counted, like on the server', async () => {
		await popup.getByText(OTHER_LABEL).click();
		const textarea = popup.locator('li.is-selected textarea');
		for (const space of ['\u0085', '\uFEFF', '\u00A0', '\u3000']) {
			await textarea.fill('abcdefghi' + space);
			await expect(popup.locator('.tgsdk-char-counter')).toHaveText('* 9/10 characters');
			await expect(submit).toBeDisabled();
		}
	});

	test('tags and %xx octets are not counted, like on the server', async () => {
		await popup.getByText(OTHER_LABEL).click();
		const textarea = popup.locator('li.is-selected textarea');
		const cases = [
			['broken <br>', 6],
			['<script>alert(1)</script>abc', 0],
			['abcdefgh <a title=">">', 8],
			['%%4141abcdefg', 7],
			['abc%20%41%42%43de', 5],
		];
		for (const [text, count] of cases) {
			await textarea.fill(text);
			await expect(popup.locator('.tgsdk-char-counter')).toHaveText(`* ${count}/10 characters`);
			await expect(submit).toBeDisabled();
		}
		await textarea.fill('plain text that is long enough <b>bold</b>');
		await expect(submit).toBeEnabled();
	});

	test('pasted text is counted', async ({ page }) => {
		await popup.getByText(OTHER_LABEL).click();
		await page.evaluate(() => navigator.clipboard.writeText('pasted text here'));
		await popup.locator('li.is-selected textarea').focus();
		await page.keyboard.press('ControlOrMeta+V');
		await expect(popup.locator('.tgsdk-char-counter')).toHaveText('* 14/10 characters');
		await expect(submit).toBeEnabled();
	});

	for (const label of OPTIONAL_LABELS) {
		test(`"${label}" enables submit without text`, async () => {
			await popup.getByText(label, { exact: true }).click();
			await expect(submit).toBeEnabled();
			await expect(popup.locator('li.is-selected textarea')).toHaveValue('');
		});
	}

	test('clicking the row, not only the label, selects it', async () => {
		await popup.locator('li').first().click({ position: { x: 3, y: 3 } });
		await expect(popup.locator('li.is-selected')).toHaveCount(1);
		await expect(submit).toBeEnabled();
	});

	test('Skip & Deactivate deactivates immediately', async ({ page }) => {
		await popup.getByRole('link', { name: 'Skip & Deactivate' }).click();
		await expect(page.locator(`${ROW}.inactive`)).toBeVisible();
	});

	test('close button closes the popup without deactivating', async ({ page }) => {
		await popup.getByRole('button', { name: 'Close' }).click();
		await expect(popup).toBeHidden();
		await expect(page.locator('body')).not.toHaveClass(/tgsdk-feedback-open/);
		await expect(page.locator(`${ROW}.active`)).toBeVisible();
	});

	test('close button is usable on mobile', async ({ page }) => {
		await page.setViewportSize({ width: 375, height: 760 });
		const close = popup.getByRole('button', { name: 'Close' });
		// WP core zeroes the font size of spans inside row actions on small screens.
		await expect(close).toHaveCSS('font-size', '24px');
		const glyphWidth = await close.evaluate((el) => {
			const range = document.createRange();
			range.selectNodeContents(el);
			return range.getBoundingClientRect().width;
		});
		expect(glyphWidth).toBeGreaterThan(0);
		await close.click();
		await expect(popup).toBeHidden();
		await expect(page.locator(`${ROW}.active`)).toBeVisible();
	});

	test('still deactivates when the feedback request fails', async ({ page }) => {
		await page.route('**/admin-ajax.php', (route) => route.abort());
		await popup.getByText(OTHER_LABEL).click();
		await popup.locator('li.is-selected textarea').fill('it did not fit my needs');
		await submit.click();
		await expect(page.locator(`${ROW}.inactive`)).toBeVisible();
	});
});
