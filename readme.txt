=== Metricet ===
Contributors: shahab-safari
Tags: analytics, statistics, heatmap, session recording, woocommerce
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight website analytics with heatmaps and session recordings, right in your WordPress dashboard.

== Description ==

Metricet shows who visits your site, where they come from and what they do there. This plugin connects your WordPress site to [Metricet](https://wp.metricet.com/) in one click and adds:

* **Tracking that survives theme changes.** The tracker is added from the plugin, not pasted into the theme, so switching or updating the theme never removes it.
* **A dashboard widget** with the last 7 days of visits and visitors, who is online now and your top source.
* **A summary page** with a 30-day chart, top sources and top pages.
* **The full Metricet dashboard one click away**: audience, acquisition, behaviour, goals, ecommerce, heatmaps, session recordings, custom events, funnels and insight reports.
* **A health check** that tells you when tracking stopped, or when the code was added twice.
* **Cache-plugin friendly**: WP Rocket, LiteSpeed Cache, Autoptimize, SiteGround Optimizer, W3 Total Cache and Perfmatters are told to leave the tracker alone.
* **Asks before it tracks.** Tracking is off until you turn it on. If your cookie banner supports the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/), each visitor is tracked only after agreeing to statistics cookies.
* **Persian (فارسی) translation** included, with right-to-left screens.

Metricet has a free plan (one site, up to 100 visits a day). Heatmaps, session recordings, funnels, custom events, insight reports and longer date ranges are part of Metricet premium. All plan limits are applied by the Metricet service; this plugin contains no locked code.

== External services ==

This plugin connects your site to **Metricet** (https://www.metricet.com), the analytics service it was made for. It does nothing without it. Nothing is sent before you press "Connect", and no visitor is tracked before you turn tracking on.

**Connecting (metricet.com).** When you press "Connect to Metricet", the plugin first reads your own home page to see whether Metricet code is already on it. Your browser then opens metricet.com, where you log in or sign up and choose a site. That link carries your site's address, the address of the settings page to come back to, a one-time code, and the numbers of any Metricet sites found on your home page. Your server then exchanges the code for a site key. The key is stored in your WordPress database and never printed in a page.

**Tracking visitors (analytics.metricet.com and metricet.com).** Only after you turn tracking on in Metricet → Settings, your pages load a script from Metricet's analytics server, which loads its other parts from metricet.com. For each page view they send:

* the page address and title, and the page the visitor came from;
* the browser, device, screen size and language;
* the visitor's IP address, from which an approximate location is worked out;
* random visitor ids, kept in a cookie and in the browser's storage on your own domain;
* for logged-in visitors, an id made from their account number by a one-way hash. It does not contain the name, the username or the email address.

Page views go to analytics.metricet.com and, for funnels, also to metricet.com. If heatmaps or session recordings are on (premium), metricet.com also gets clicks, scrolling and movements on the page, what the page shows and what visitors type on it, except passwords. Administrators are not tracked unless you choose so.

**WooCommerce orders (metricet.com).** Only with tracking on. Product views, category views and cart contents (SKU, name, category, price, quantity) go with the page views. When an order becomes Processing or Completed, your server sends it once: the order number, totals, items, time and the address of the order page without its secret key. To connect the order to a visit it also sends the visitor id, the buyer's IP address and browser, and a one-way hash made from the buyer's account, email address or phone number. Names, addresses, email addresses and phone numbers themselves are not sent.

**Your numbers in wp-admin (metricet.com).** Your server asks Metricet for your numbers, plan and tracking health when you open the dashboard widget, a Metricet page or the settings, and once a day for the health check. These requests carry the site key, your admin language, and the versions of this plugin, WordPress, PHP and WooCommerce. The full dashboard is your Metricet panel on metricet.com.

**Disconnecting (metricet.com).** When you disconnect or delete the plugin, your server tells Metricet to revoke the site key.

* Terms of service: https://wp.metricet.com/terms/
* Privacy policy for this plugin and the service: https://wp.metricet.com/privacy/
* General privacy policy of metricet.com (in Persian): https://www.metricet.com/privacy-policy

== Installation ==

1. Install the plugin from **Plugins → Add New**, or upload the zip, and activate it.
2. Open **Metricet** in the admin menu and press **Connect to Metricet**.
3. Log in to Metricet (or sign up for free) and choose the site, or create it.
4. Back in WordPress, turn tracking on in **Metricet → Settings**.

Already have a key from the Metricet panel (tracking code page)? Use **Way 2 · with a connection key** on the connect screen instead.

== Frequently Asked Questions ==

= Does it slow my site down? =

The tracker loads asynchronously, so your page does not wait for it. Visits are stored by Metricet, not in your WordPress database: the plugin only keeps its settings, a short-lived copy of your latest numbers and, with WooCommerce, a visitor id and a "sent" mark on each order.

= I already pasted the Metricet code into my theme. =

Remove it after turning tracking on in the plugin. The health check warns you when it finds the code twice, because every visit would be counted twice.

= What happens when I deactivate or delete the plugin? =

Deactivating stops tracking and keeps the connection, so reactivating continues where you left off. Deleting the plugin also tells Metricet to revoke the site key and removes everything the plugin saved: settings, scheduled tasks and its data on WooCommerce orders. Your numbers stay in your Metricet account.

= Does it work with my cookie banner? =

Yes, if the banner supports the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/). The visitor's browser then loads nothing from Metricet and sends nothing until the visitor agrees to statistics cookies. When they withdraw it, page views stop at once, and a heatmap or session recording that is already running ends when they leave the page. The plugin sends orders of visitors who did not agree without anything about the buyer. Without the WP Consent API, visitors are tracked as soon as you turn tracking on, so check what the law asks of you.

= Does it help with privacy requests? =

The plugin suggests a text for your privacy policy (Settings → Privacy). What it keeps on WooCommerce orders is part of the WordPress personal data export and is removed by the erasure tool. For data already in Metricet, contact Metricet.

= I copied my site to a staging address. Will it be counted? =

No. When the site address changes, the plugin pauses and asks an administrator what to do. A copy sends no visits or orders and cannot disconnect the real site.

= Who can see the numbers? =

Administrators, and any roles you choose in Metricet → Settings.

== Screenshots ==

1. The dashboard widget: the last 7 days, visitors online now and your top source.
2. The summary page: visits over time, sources and most visited pages.
3. Settings, with the tracking switch and the health check.
4. Connecting the site to Metricet: one click, or a key.

== Changelog ==

= 1.1.0 =
* New: support for the WP Consent API. Visitors and orders are tracked only with consent when your cookie banner asks for it.
* New: suggested privacy policy text, and support for the WordPress personal data export and erasure tools.
* Fixed: a copy of the site (staging, local) no longer sends orders or health reports for the real site, and disconnecting or deleting the plugin there no longer disconnects the real site.
* Fixed: deleting the plugin now also removes its scheduled tasks and its data on WooCommerce orders, on every site of a network.
* Fixed: a malformed cookie could cause a PHP warning at checkout.
* Fixed: unusual characters in a product or category name could break the page on older WordPress versions.
* Fixed: page addresses no longer include the key of an order.
* Fixed: a finished order no longer counts as one more abandoned cart.
* Fixed: a product or category with "&" in its name is counted under one name, not two.
* Fixed: "Open in Metricet" opens your site's dashboard.
* Fixed: the settings and the privacy text now say exactly what a session recording contains.
* Fixed: the screens no longer keep loading forever when Metricet cannot be reached.

= 1.0.1 =
* The plugin now speaks your admin language: an English dashboard shows no Persian labels, dates or messages, and a Persian one stays fully Persian.

= 1.0.0 =
* First release: one-click connect, tracker injection, cache-plugin compatibility, dashboard widget, summary page, full dashboard, health check, Persian translation.

== Upgrade Notice ==

= 1.1.0 =
Adds cookie consent support and fixes staging copies that could affect the real site.

== Credits ==

* Admin font: Vazirmatn by Saber Rastikerdar, SIL Open Font License 1.1 (assets/fonts/OFL.txt).
