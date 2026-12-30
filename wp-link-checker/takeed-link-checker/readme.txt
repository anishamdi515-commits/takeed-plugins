=== Takeed Link Checker ===
Contributors: anishamdi
Tags: broken links, link checker, 404, dead links, seo
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links and images on your own server. No account, no credit card, no cloud, no link limit, and no false alarms.

== Description ==

**Takeed Link Checker** scans your posts, pages, menus and widgets, checks every link and image from your own server, and lists the ones that are really broken. No cloud service is used, nothing needs an account, and there is no limit on the number of links. The only outgoing requests are the checks of the links found in your own content (see "External requests").

**Built to avoid the three usual problems of link checkers**

* **No account, no credit card, no link limit.** Install it, and it works. Internal and external links, images included.
* **No false alarms.** A link is "Broken" only after it failed on **three different days**. Sites that refuse robots (HTTP 401, 403, 429, 503, Cloudflare and captcha pages, Amazon product pages) go to a separate **Blocked by site** tab ("check by hand") and are never reported as broken.
* **Light on your server and your database.** Two small tables, created once. Links are checked in small batches (20 addresses per run, 10 seconds timeout, one request at a time, never more than 5 addresses of the same site per run), paused when the server is busy, and never on a page view.

**What it does**

* Scans posts, pages and public custom post types you choose (classic editor and block editor), custom-link menu items, and text, custom HTML and block widgets.
* Pages built with **Elementor**: finds the links of buttons, images, icon lists, text and HTML widgets in the page that visitors really see, and **Edit URL** and **Unlink** change that page itself. No need to open it and save it again in Elementor.
* Checks with a HEAD request first and a small GET (the first kilobyte only) when the site refuses HEAD, with a browser-like User-Agent that also names the plugin and your site address (see "External requests"). Follows up to 5 redirects and stores the final address.
* Tabs: **Broken**, **Redirects**, **Blocked by site**, **All**. For each link: where it is used (with an edit link), the anchor text, the status, the last check, and how many days it failed.
* Actions: **Recheck**, **Edit URL** (changes the address everywhere it is used, safely and with a WordPress revision), **Unlink** (removes the link and keeps the text), **Mark as not broken** (ignore list).
* A dashboard widget with the counts, and an optional weekly e-mail to the administrator, sent only when there are broken links.
* Settings: post types, addresses to exclude (with *), how often to check, e-mail on or off.
* Works with Action Scheduler when it is installed (for example with WooCommerce) and with WP-Cron otherwise. Multisite: every site has its own tables.
* No tracking, no ads, no upsell notices.

**Translation ready.** Every string is translatable (a .pot file is included), and the screens are right-to-left safe.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it from the Plugins screen, then activate it.
2. Go to **Tools > Takeed Link Checker**. The first scan starts by itself and runs in the background.
3. Open the **Settings** tab if you want to choose post types, exclude addresses, or turn the weekly e-mail off.

== Frequently Asked Questions ==

= Why is a link "Blocked by site" and not "Broken"? =

Many sites answer automated visitors with a refusal even though the page works for people: a robot check, a login wall, a rate limit, a Cloudflare or Amazon captcha page (HTTP 401, 403, 429, 503 and similar). The plugin cannot know whether such a page exists, so it never calls it broken. Open the link in your browser to be sure. If it works, press "Mark as not broken" and it will not be listed again.

= Why does a broken link take three days to appear? =

Because sites have bad days. A link is reported as "Broken" only after it failed on three different days. Until then it shows as "Failing" in the All tab with "Failed on 1 of 3 days". A failing link is checked again every day, so a real problem is confirmed in three days and a temporary one disappears by itself.

= Does it need an account or send my data anywhere? =

It needs no account, and no data is sent to the plugin author or to any other service. To check a link, your server does send an HTTP request to the linked site, and that site receives your server's IP address and a User-Agent that contains your site address. See "External requests" below.

= Does it slow down my site or fill my database? =

No work happens on page views. Checks run in the background in small batches (20 addresses, one at a time), pause when the server load is high, and stop after 25 seconds. The plugin adds two indexed tables and stores one row per address and one row per place where it is used.

= What does "Edit URL" change? =

The address of the link (or image) in the post content, in menu custom links, in text, HTML and block widgets, and in Elementor pages, everywhere that address is used. Posts are saved through WordPress, so a revision keeps the previous version. If the content cannot be changed safely, nothing is changed and you are told.

= What does "Unlink" do? =

It removes the link and keeps what was inside it (the text, or an image). Menu items cannot be unlinked: edit or delete the menu item instead.

= How do I stop a link from being checked? =

Use "Mark as not broken", or add a pattern to "Do not check these addresses" in the Settings tab, for example `facebook.com` or `https://example.com/private/*`.

= Does it work with Elementor? =

Yes, while Elementor is active. The plugin reads the page as Elementor stores it: links of buttons, images, headings, icons, lists, containers, background images, and links inside text and HTML widgets. "Edit URL" and "Unlink" change the Elementor page itself, keep a revision (restore it from History in Elementor), and refresh the cached CSS and HTML of that page. Everything else on the page stays as it was.

Not reported, because visitors do not see them or the address is not stored in the page: links of a control that is switched off, addresses filled by a dynamic tag, and widgets whose add-on is not active. Video addresses are not checked. To scan headers, footers and other templates, tick the Elementor templates in the Settings tab.

If the page has unpublished changes in Elementor, or another user has it open, it is not changed and you are told why: publish or discard those changes first.

= Does it work with other page builders, ACF or WooCommerce product fields? =

Not yet. For those it scans the standard post content only (classic and block editor), plus menus and widgets.

= Is it compatible with multisite? =

Yes. Each site has its own tables and settings. On network activation every site gets its tables, and new sites get them when they are created.

== External requests ==

The plugin sends HTTP HEAD requests, and GET requests for the first kilobyte when a site refuses HEAD, only to the addresses (URLs) found in your site's own posts, pages, menus and widgets, in order to check whether they work. Addresses in a private network are refused by WordPress' safe HTTP API.

Each site that is checked receives your server's IP address and this User-Agent string, in which `https://your-site.example/` is replaced by your own site address:

`Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 TakeedLinkChecker/1.1.0 (+https://your-site.example/)`

No data is sent to the plugin author or to any other service. The results are stored only in your site's database.

== Privacy ==

The plugin stores, in two tables of your own database, the addresses found in your content, the anchor text of each link, and the result of each check (status code, date). It does not collect personal data about your visitors and does not use cookies.

Its only outgoing traffic is the check of the addresses found in your own content (see "External requests"): the linked sites receive your server's IP address and the User-Agent shown above, which contains your site address. No data is sent to the plugin author or to any other service, and results are stored only in your site's database. Deleting the plugin removes its tables and options.

== Screenshots ==

1. The Broken tab: every link that failed on three different days, with the page where it is used and the actions.
2. The Blocked by site tab: sites that refuse robots, listed apart so they are never called broken.
3. The Settings tab.

== Changelog ==

= 1.1.0 =
* Elementor: links are found in the page visitors see, and Edit URL and Unlink now change that page itself.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.0 =
Elementor: links are found in the page visitors see, and Edit URL and Unlink now change that page itself.

= 1.0.0 =
First release.
