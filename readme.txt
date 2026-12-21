=== Metricet ===
Contributors: metricet
Tags: analytics, statistics, heatmap, session recording, woocommerce
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight website analytics with heatmaps and session recordings, right in your WordPress dashboard.

== Description ==

Metricet shows who visits your site, where they come from and what they do there. This plugin connects your WordPress site to [Metricet](https://www.metricet.com) in one click and adds:

* **Tracking that survives theme changes.** The tracker is added from the plugin, not pasted into the theme, so switching or updating the theme never removes it.
* **A dashboard widget** with today's visits, the last 7 days, visitors online now and your top source.
* **A summary page** with a 30-day chart, top sources and top pages.
* **The full Metricet dashboard inside wp-admin**: audience, acquisition, behaviour, goals, ecommerce, heatmaps, session recordings, custom events, funnels and insight reports.
* **A health check** that tells you when tracking stopped, or when the code was added twice.
* **Cache-plugin friendly**: WP Rocket, LiteSpeed Cache, Autoptimize, SiteGround Optimizer, W3 Total Cache and Perfmatters are told to leave the tracker alone.
* **Persian (فارسی) translation** included, with right-to-left screens.

Metricet has a free plan (one site, up to 100 visits a day). Heatmaps, session recordings, funnels, custom events, insight reports and longer date ranges are part of Metricet premium. All plan limits are applied by the Metricet service; this plugin contains no locked code.

== External services ==

This plugin connects to **Metricet**, an analytics service run by Metricet (https://www.metricet.com). It cannot work without it.

* **When you press "Connect to Metricet"**, your browser opens metricet.com, where you log in or sign up and choose a site. Your site's address (home URL) and a one-time code are sent. Your WordPress server then sends that code to metricet.com and receives a site key, which is stored in your WordPress database and never shown in pages.
* **Only after you turn tracking on** in Metricet → Settings, every front-end page includes a script that loads from Metricet's analytics server (analytics.metricet.com). For each page view it sends the page address and title, the referrer, the browser, device and screen size, the language, the approximate location derived from the visitor's IP address, and a random visitor id kept in a first-party cookie. Logged-in administrators are not tracked by default.
* **If heatmaps or session recordings are enabled** (premium, in Settings), the same script also sends clicks, scrolling and page interactions for those features.
* **In wp-admin**, your WordPress server asks metricet.com for your numbers, plan status and tracking health when you open the dashboard widget, the Metricet pages or the settings, and once a day for the health check. These requests carry your site key and the versions of the plugin, WordPress and PHP.
* **The "Full dashboard" page** shows metricet.com inside wp-admin in a frame.
* **With WooCommerce, and only after you turn tracking on:** product and category views and cart contents (product SKU, name, category, price, quantity) are sent with the page views. When an order becomes Processing or Completed, your WordPress server sends it to metricet.com once: order number, totals (revenue, subtotal, tax, shipping, discount), the items, the Metricet visitor id saved at checkout, the buyer's IP address (for an approximate location; Metricet anonymises it) and the order time. No names, addresses, emails or phone numbers are sent.

Metricet privacy policy: https://www.metricet.com/privacy-policy

== Installation ==

1. Install the plugin from **Plugins → Add New**, or upload the zip, and activate it.
2. Open **Metricet** in the admin menu and press **Connect to Metricet**.
3. Log in to Metricet (or sign up for free) and choose the site, or create it.
4. Back in WordPress, turn tracking on in **Metricet → Settings**.

Already have a key from the Metricet panel (tracking code page)? Use **I have a key** on the connect screen instead.

== Frequently Asked Questions ==

= Does it slow my site down? =

No. The tracker loads asynchronously after your page, and nothing is stored in your WordPress database except the connection settings.

= I already pasted the Metricet code into my theme. =

Remove it after turning tracking on in the plugin. The health check warns you when it finds the code twice, because every visit would be counted twice.

= What happens when I deactivate or delete the plugin? =

Deactivating stops tracking and keeps the connection, so reactivating continues where you left off. Deleting the plugin also tells Metricet to revoke the site key and removes all the plugin's settings.

= Who can see the numbers? =

Administrators, and any roles you choose in Metricet → Settings.

== Screenshots ==

1. Dashboard widget.
2. Summary page.
3. The full Metricet dashboard inside wp-admin.
4. Settings and health check.

== Changelog ==

= 1.0.1 =
* The plugin now speaks your admin language: an English dashboard shows no Persian labels, dates or messages, and a Persian one stays fully Persian.

= 1.0.0 =
* First release: one-click connect, tracker injection, cache-plugin compatibility, dashboard widget, summary page, full dashboard, health check, Persian translation.

== Credits ==

* Admin font: Vazirmatn by Saber Rastikerdar, SIL Open Font License 1.1 (assets/fonts/OFL.txt).
