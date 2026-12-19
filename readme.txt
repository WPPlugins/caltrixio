=== Caltrixio for WooCommerce ===
Contributors: caltrixio
Tags: email marketing, abandoned cart, marketing automation, newsletter, woocommerce
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.2
Stable tag: 0.7.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Email marketing automation for WooCommerce: abandoned cart and checkout emails, sign-up forms, campaigns and revenue reporting with Caltrixio.

== Description ==

Caltrixio is a customer marketing platform for online stores. This plugin connects your WooCommerce store to your Caltrixio account, so you can send the right email at the right moment and see the revenue it brings in.

**What you can do with Caltrixio**

* Abandoned cart, abandoned checkout, browse abandonment, welcome, post-purchase and win-back flows, from ready-made templates.
* Campaigns built in a drag-and-drop editor, sent to segments that refresh on their own.
* Sign-up forms (popup, flyout or embedded) with double opt-in, a second step and spin to win.
* Order emails (confirmation, shipping, cancellation, refund) sent by Caltrixio instead of WooCommerce, if you choose.
* Back in stock alerts on sold-out product pages, and product reviews.
* Revenue reporting by email, net of refunds and cancellations.

**What the plugin does in your store**

* Sends customers, orders, refunds, cancellations, carts and checkouts from your server with your secret key, so ad blockers can't drop them. Failed requests are retried.
* Adds a first-party script that records product views and visits, and links a guest to their email as soon as they type it at checkout.
* Keeps your product catalog in sync and creates unique single-use coupon codes as WooCommerce coupons.
* Adds abandoned cart links that restore the exact cart (signed, valid for 7 days, never logging anyone in).
* Shows an optional marketing opt-in at checkout. It is never pre-checked.
* Brings in all customers and the last 24 months of paid orders with a one-time sync that never sends an email.

Works with High-Performance Order Storage (HPOS) and with both the classic checkout and the Cart and Checkout blocks.

A Caltrixio account is required. There is a free plan; see [pricing](https://caltrixio.com/pricing).

== Installation ==

1. Install and activate the plugin from Plugins > Add New in your WordPress admin.
2. Open Caltrixio in the WordPress admin menu (under WooCommerce).
3. Paste the public key and a secret key from your Caltrixio account (Integrations > API keys). No account yet? [Sign up free](https://account.caltrixio.com/signup).
4. Choose whether to show the marketing opt-in at checkout, then click "Sync historical data".

== Frequently Asked Questions ==

= Does the history sync email my customers? =

No. Past customers and orders are imported for segments and reporting only; they never start a flow.

= Does it work if a shopper uses an ad blocker? =

Orders, carts and checkouts are sent from your server, so they are recorded either way. Product views and visits come from the browser script and can be blocked.

= What about shoppers who ask not to be tracked? =

Browsers that send the Global Privacy Control signal are not tracked: the script sets no cookie and records no browsing.

= My product landing page doesn't record visits. =

A template that prints its own HTML without calling wp_head() and wp_footer() gets no Caltrixio script. Print the tags before </head> in that template:

    <?php if ( function_exists( 'caltrixio_tracking_tags' ) ) { echo caltrixio_tracking_tags(); } ?>

On a product page they also record Viewed Product. They are the same for every visitor (no signed-in customer's details), so a page your template caches publicly stays safe. Pages that already load the script print nothing more.

== External services ==

This plugin connects your store to Caltrixio (https://caltrixio.com), the email marketing service it is made for, operated by Caltrixio, Inc. Nothing is sent until you paste your Caltrixio keys on the plugin's settings page.

From your store's server, to https://api.caltrixio.com, with your secret key:

* Customers: email address, name, phone number, billing city, state, ZIP and country, and the WooCommerce customer ID, when an account is created or edited.
* Orders: items, totals, discounts, shipping and billing addresses, phone, shipping and payment method names (never card numbers), when an order is paid, completed, cancelled or refunded.
* Carts and checkouts: Added to Cart and Started Checkout with the cart's items, and the name and location (city, state, ZIP, country) a guest types at checkout before placing the order.
* Marketing consent from the checkout opt-in, back in stock requests, approved product reviews, your product catalog and the coupon codes Caltrixio creates.
* Your plugin version and whether Order emails is on, when you save the settings and once a day.
* All customers and the last 24 months of paid orders, once, when you click "Sync historical data".

From your shoppers' browsers, to https://api.caltrixio.com, with your public key, through the script the plugin adds to your storefront:

* Page visits and product views, the email address typed at checkout, and sign-up form entries. The script sets a first-party cookie (cx_aid) with a random ID to connect them. It sends nothing and sets no cookie when the browser sends the Global Privacy Control signal.
* When a shopper opens your store from a link in one of your Caltrixio emails, the one-hour code in that link (it doesn't contain their email address), so the visit joins their profile.
* It also loads your Caltrixio sign-up forms and product reviews to show them on your store.

Caltrixio Terms of Service: https://caltrixio.com/legal/terms
Caltrixio Privacy Policy: https://caltrixio.com/legal/privacy

== Source code ==

assets/js/caltrixio.js is built from the TypeScript source in assets/js/src with esbuild 0.25:

    esbuild assets/js/src/index.ts --bundle --minify --format=iife --target=es2018 --outfile=assets/js/caltrixio.js

== Changelog ==

= 0.7.9 =
* "Added to Cart" sends the right cart_value: the sum of the cart's items, including the one just added. It was the cart total from before the item was added (often 0).

= 0.7.8 =
* The back-in-stock form and the settings page load their scripts and styles from files with WordPress's enqueue functions.
* The back-in-stock form works on product pages served from a page cache: it gets a fresh security token when the shopper submits it, instead of using one printed in the page that could expire.
* No "translation loading triggered too early" notice with WP_DEBUG on WordPress 6.7 and later: the default labels are translated only when they are shown.
* Declares WooCommerce as a required plugin (WordPress 6.5 and later).
* Deleting the plugin also cancels its queued requests to Caltrixio, which hold customer details.

= 0.7.7 =
* Ready for the WordPress.org plugin directory: the readme describes the plugin and the Caltrixio service it sends data to, the browser script's TypeScript source ships in assets/js/src, and the tracking tags for custom templates are printed with WordPress's script tag functions.
* Tested with WordPress 7.1 and WooCommerce 11.2.

= 0.7.6 =
* The name and location (city, state, ZIP, country) a guest types at checkout reach their profile before the order is placed, so abandoned checkout emails can greet them by name. They fill only what the profile is missing and never replace details from an order; phone numbers still come only from orders. Works with the classic checkout and the Checkout block.

= 0.7.5 =
* Placed Order adds the billing city, state, ZIP and country to the customer's profile, so guest shoppers can be segmented by location too.
* US and Canadian phone numbers typed without +1, such as (312) 555-0142, are now sent with the customer's details instead of being left out.
* Fulfilled Order carries the carrier's name and tracking link for the built-in carriers (USPS, UPS, ...) of Shipment Tracking and Advanced Shipment Tracking.

= 0.7.4 =
* Placed Order carries the billing address and billing phone next to the shipping address, so order confirmations can show both.
* Product, category, shipping and payment method names are sent as plain text: names with an ampersand no longer show as "&amp;" in emails.

= 0.7.3 =
* Custom templates that skip wp_head() and wp_footer(), such as product landing pages, can load the Caltrixio script with caltrixio_tracking_tags(), so their visits and product views are recorded.
* The plugin clears the page cache (LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache) when it's activated and when the public key, the checkout consent checkbox or the back-in-stock form changes: pages cached before then lacked the script or showed old settings.

= 0.7.2 =
* The API endpoint is no longer a setting: the plugin always uses https://api.caltrixio.com. Test sites can set CALTRIXIO_ENDPOINT (and CALTRIXIO_SERVER_ENDPOINT) in wp-config.php.

= 0.7.1 =
* Caltrixio has its own menu in the WordPress admin, under WooCommerce, instead of Settings > Caltrixio. Old links lead there, and the Plugins page has a Settings link.
* Historical sync shows its progress as it runs (customers, orders, then products) without reloading the page, says when it's done only after the products are sent, and points to Scheduled Actions if it stops making progress.
* Shoppers who click a link in one of your Caltrixio emails are recognized when they land on your store, so browse and cart reminders reach them. The link carries a one-hour code the script trades and removes from the address; nothing happens when the browser sends Global Privacy Control.
* Tells Caltrixio whether Order emails is on (when you save, after an upgrade and daily), so Caltrixio warns if customers would get order emails twice, or none.
* Spin to win: after signing up, shoppers press Spin (or click the wheel), watch it turn and stop on their prize, then press Claim my prize to get the code.

= 0.7.0 =
* Signup forms: an opening yes/no step, spin to win with an animated prize wheel, a skippable second step (phone, birthday, a question saved to the profile), and A/B tests that keep each visitor on one version.

= 0.6.1 =
* Signup forms show each subscriber their own unique coupon code when the form uses a Caltrixio coupon.

= 0.6.0 =
* Unique coupon codes: every 5 minutes, creates the single-use codes Caltrixio generates as WooCommerce coupons (and sets their expiry once given out). Coupons you create by hand are never changed.

= 0.5.0 =
* "Notify me when it is back" form on sold-out product pages (and sold-out variations), sent as "Subscribed to Back in Stock". Caltrixio emails subscribers when the product is in stock again.
* Approved product reviews are sent as "Submitted Review" with the rating.
* Catalog sync now also powers Price Drop alerts in Caltrixio.

= 0.4.0 =
* Sends "Fulfilled Order" when an order is completed, with tracking details from the common shipment tracking plugins.
* Orders carry the shipping address and a link to view the order, for order confirmation emails.
* New setting to let Caltrixio send customer order emails instead of WooCommerce.

= 0.3.0 =
* Syncs the product catalog (name, price, image, categories, stock) for product recommendations in emails.

= 0.2.0 =
* Abandoned checkout emails link to a signed cart restore URL that rebuilds the cart on any device.
* Sends Refunded Order and Cancelled Order so email-attributed revenue stays net of refunds.
