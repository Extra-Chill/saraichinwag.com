# Checkout flow browser test

A [WP Codebox](https://github.com/Automattic/wp-codebox) recipe that buys an image
the way a phone visitor does: see the price on the button, open the modal at that
same price, check out **without typing an email**,
pay on a fake Stripe page, and land back on the post with a download link.

`checkout-flow-seed.php` replaces Stripe and the upscaler with fakes, so no real
session, charge or upscale is ever created.

The plugin must be built first (`npm run build`) and have its Composer `vendor/`.

```bash
cd tests/wp-codebox
wp-codebox recipe-run --recipe ./checkout-flow.json --json
```

The post's picture is a lazy-load placeholder, so the modal has to find the real one.

It guards four bugs found in December 2026: a blank email crashed checkout, the
return URL used parameters the modal never read, the checkout button sat below the
fold on phones, and the preview was blank when the picture had not lazy-loaded.
