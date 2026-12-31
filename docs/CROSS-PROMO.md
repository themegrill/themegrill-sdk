# Cross-promotion notice

Shows one dismissible offer for a ThemeGrill product to people who use another one. The SDK holds the rules and the notice. Each product describes its own promotion, so a new pair of products needs no SDK change.

Nothing shows until a product registers a promotion.

## Add a promotion

Add this to the plugin (or theme) that shows the notice. The example promotes "Acme Charts" to "Acme Tables" users.

```php
add_filter(
	'themegrill_sdk_cross_promotions',
	function ( $promotions ) {
		$promotions['tables-to-charts'] = array(
			'source'      => array(
				'free' => 'acme-tables',
				'pro'  => 'acme-tables-pro',
			),
			'target'      => array(
				'name' => 'Acme Charts',
				'free' => 'acme-charts',
				'pro'  => 'acme-charts-pro',
				'logo' => plugins_url( 'assets/images/acme-charts.svg', ACME_TABLES_FILE ),
			),
			'triggers'    => array( 'some-chart-plugin', 'another-chart-plugin' ),
			'texts'       => array(
				'new'     => array(
					'title'   => __( 'Need charts too?', 'acme-tables' ),
					'message' => __( 'Try Acme Charts, from the team behind Acme Tables.', 'acme-tables' ),
				),
				'upgrade' => array(
					'title'   => __( 'You already use two of our plugins.', 'acme-tables' ),
					'message' => __( 'Acme Charts Pro adds live data.', 'acme-tables' ),
				),
			),
			'pro_url'     => 'https://example.com/pricing/',
			'own_screens' => function ( $screen ) {
				return 'toplevel_page_acme-tables' === $screen->id;
			},
		);

		return $promotions;
	}
);
```

## Settings

| Setting | Required | What it is |
|---|---|---|
| Array key | Yes | ID used for dismissals and counts. Lowercase letters, numbers, `-` and `_`. Never reuse one |
| `source` | Yes | Folders of the free and Pro editions that show the notice. Both must be registered with the SDK |
| `target` | Yes | `name`, `free` and `pro` folders, and `logo`, an image URL (square, at least 80px, or SVG) |
| `texts` | Yes | `title` and `message` for `new` and `upgrade`. Add `gift` to offer Pro users a free license, and `bundle` to offer both products together. Messages may use simple HTML |
| `pro_url` | Yes | Pricing page |
| `triggers` | No | Folders of plugins that show a need for the target |
| `claim_url` | No | Page where Pro users claim the gift. Without it, Pro users with a valid license get the free-user notice |
| `bundle_url` | No | Page that sells both Pro editions together. Needs the `bundle` text. Without them, sites with both free versions see nothing. The coupon never shows with it |
| `coupon` | No | `code`, and `texts` that replace the normal ones while the coupon runs. Mention the discount only here |
| `start`, `end` | No | First and last day, as `YYYY-MM-DD` in UTC |
| `utm` | No | `campaign` and `medium`. Without them the links carry no tags |
| `own_screens` | No | Function that gets the `WP_Screen` and returns true on the product's own screens. Leave out form builders and other full-page editors |
| `labels` | No | Translations for `install`, `try`, `activate`, `pro`, `claim`, `bundle`, `copy`, `copied` and `dismiss` |

A promotion with a missing required setting is ignored.

**The SDK and the free plugins are public. Never put a code that makes a product free in a promotion.** Use `claim_url` and check the license on that page.

## Who sees what

The first matching row wins.

| Source product | Also active on the site | Text | Buttons |
|---|---|---|---|
| Any | Target Pro | Nothing | |
| Pro, no valid license | Anything | Nothing, activating the license comes first | |
| Pro, valid license, `claim_url` set | A trigger, or target free | `gift` | Claim, Try the free version |
| Free, `bundle_url` set | Target free | `bundle` | See the bundle |
| Free | Target free | Nothing | |
| Pro, valid license | Target free | `upgrade` | See Pro plans |
| Any other | A trigger | `new` | Install free version, See Pro plans |

The install button reads "Activate" when the target is installed but inactive, and is hidden when it is active or the user may not install plugins.

The notice shows:

- to administrators only, at least 7 days after the source product was installed
- on the Dashboard, the Plugins screen and `own_screens`
- never while a ThemeGrill sale notice period is running
- one at a time, even when several promotions match
- until that user closes it, then never again for that promotion. With both products active, this also closes the reverse promotion

## Counts

The site records when each promotion was first shown, clicked, dismissed, and followed by an activation of the target. Sites that agreed to usage tracking send this with their normal log, under `data.cross_promo`. If both editions of the source are active, both logs carry it, so count sites and not logs.

## Try it before a sale ends

```php
add_filter(
	'themegrill_sdk_current_date',
	function () {
		return new DateTime( '2027-02-10' );
	}
);
```
