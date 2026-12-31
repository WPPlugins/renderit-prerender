=== Renderit Prerender ===
Contributors: renderitnow
Tags: headless, seo, prerender, nextjs, react
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Is Googlebot seeing a blank page on your headless site? Serve crawlers fully rendered pages. Free for 2,000 renders a month.

== Description ==

**Went headless? Your SEO may have gone with it.**

When WordPress powers a React, Next.js, Vue, Svelte or Astro front end, many crawlers get an empty JavaScript shell instead of your content. Google renders JavaScript slowly and not always completely. Bing and most AI crawlers (ChatGPT, Claude, Perplexity) often don't render it at all.

Renderit fixes that. Your front end sends bot traffic to Renderit, which returns a fully rendered copy of the page. This plugin is the WordPress side: it keeps those rendered pages fresh the moment you publish.

= What the plugin does =

* **Recache on publish.** When you publish, update, unpublish or trash a post, Renderit refreshes that page (and, if you choose, your homepage and archives). Repeated saves within a few minutes are grouped into one render.
* **Sitemap sync.** Once a day, Renderit learns which pages exist and when each last changed. New pages are pre-cached, removed pages are dropped, and unchanged pages are skipped at no cost. Uses your published content directly, or the sitemap from Yoast SEO, Rank Math or WordPress itself.
* **Bot test.** See how many words Googlebot reads on your front end with and without Renderit.
* **Migration check.** Thinking of moving more of your site from WordPress themes to React? Compare what bots see on the current page and on the new one before you switch.
* **Plan and usage at a glance**, with a notice at 80% of your monthly renders.

= Free plan =

* 2,000 renders a month, free.
* Bots served from cache are free and never count.
* One render per page refresh.
* Recache on publish and sitemap sync are included on every plan, Free too. Paid plans add more renders, not locked features.
* If you reach your limit, bots keep getting your cached pages. Nothing on your site breaks; pending refreshes run when your renders reset.

= Front-end setup =

Your front end needs a small middleware or server rule that sends bot requests to Renderit. Snippets for Next.js on Vercel, Netlify, Cloudflare Workers, Nginx and LiteSpeed are in your Renderit dashboard. Need a hand? Guided setup calls and done-for-you setup are available.

== External services ==

This plugin connects to **Renderit** (https://renderit.now), a prerendering service operated by Atholm, LLC (USA). It is required for the plugin to work.

Nothing is sent until an administrator ticks the consent box and connects an account. After that, the plugin sends:

* When connecting: the site's address and name, to create or link a Renderit account.
* When content is published, updated, unpublished or trashed: the front-end URLs of the affected pages.
* Once a day (sitemap sync): the list of published front-end URLs and their last-modified dates.
* When you run a bot test or migration check: the URLs you enter.
* When the settings page loads: a request for your plan and usage.

The plugin never sends post content, media files, visitor data, user accounts or passwords. The Renderit account is created with the email address the administrator enters on renderit.now.

= What Renderit stores =

* **Rendered copies of your public pages.** Renderit loads each public page of your front end, like a search engine would, and stores the rendered HTML so it can serve it to search engines and AI crawlers. That HTML contains the page's visible text, so it can include personal data that appears on your public pages (for example author names or comments).
* **Not your images or other files.** The stored HTML only contains image addresses; crawlers still download images from your own server or CDN.
* **Your page list:** URLs and last-modified dates from sitemap sync, so unchanged pages are not re-rendered.
* Cached copies are replaced when a page is refreshed and deleted when the page is trashed or unpublished in WordPress.

= What the plugin stores in WordPress =

Your settings and API key, a short queue of URLs waiting to refresh, the last 25 activity entries (URLs and status), the last sitemap sync summary, and your plan and usage numbers (kept for 10 minutes). Everything is removed when you delete the plugin.

= GDPR and privacy policy =

Site visitors are not affected: only requests from search engine and AI crawlers are sent to Renderit, so no visitor data reaches Renderit.

If your public pages contain personal data, Renderit processes it on your behalf as a processor. The plugin adds suggested wording to **Settings › Privacy › Policy Guide** that you can copy into your privacy policy. A Data Processing Agreement is available on request from support@renderit.now.

* Terms of Service: https://renderit.now/terms.html
* Privacy Policy: https://renderit.now/privacy.html

== Installation ==

1. Install and activate the plugin.
2. Go to **Renderit** in the admin menu, tick the consent box and click **Connect free Renderit account**.
3. Enter your front-end address (for example https://www.example.com).
4. Add the integration snippet for your host from the Renderit dashboard, then click **Run bot test**.

== Frequently Asked Questions ==

= Which API key should my front-end middleware use? =

The same one the plugin uses. Renderit keeps a separate cache for each API key, so when both use one key, every publish refreshes the exact page crawlers receive. Connecting creates a key named "WordPress"; the Front-end setup tab shows it for your middleware snippet. Already using Renderit? Choose "I already have an API key" and paste the key your middleware uses.

= Do I need this if my site uses a normal WordPress theme? =

Usually not. Classic WordPress themes already send full HTML to crawlers. This plugin is for headless sites, where a JavaScript front end displays your WordPress content. The Migration check is useful if you are planning that move.

= What counts as a render? =

A render happens each time Renderit loads a page in its browser and saves the result: the first time a page is cached and each time it is refreshed. Serving an already-cached page to a bot is free.

= How many renders will my site use? =

A 300-post blog uses about 300 renders for the first sync, then roughly 2 per published or updated post with the default settings. The Recache tab shows an estimate for your settings.

= My front-end routes don't match WordPress permalinks. =

Use the `renderit_frontend_url` filter to map a WordPress URL to its front-end URL, and `renderit_related_urls` to change which extra pages refresh on publish.

= Can I use a staging Renderit API? =

Define `RENDERIT_API_BASE` and `RENDERIT_APP_URL` in wp-config.php.

== Screenshots ==

1. Overview: plan and usage, connection, sitemap sync, bot test and migration check at a glance.
2. Recache on publish, with an estimate of renders per publish.
3. Sitemap sync: unchanged pages are skipped and cost nothing.

== Changelog ==

= 0.1.8 =
* Review fixes: sitemap URL comes from Yoast SEO, Rank Math or the WordPress sitemaps API; corrected links to Terms, Privacy, pricing and setup help.

= 0.1.7 =
* Front-end setup shows the API key to use in your middleware, so the plugin and crawlers share one cache.

= 0.1.6 =
* Plugin Check fixes: nonce checks inline in each connect handler; shorter short description.

= 0.1.5 =
* Readme title matches the plugin name.

= 0.1.4 =
* Ready for the plugin directory: new name, tested up to WordPress 7.2.

= 0.1.3 =
* Company name in disclosures: Atholm, LLC.

= 0.1.2 =
* Company name in disclosures: Renderit Now LLC.

= 0.1.1 =
* Readme: what Renderit and the plugin store, and GDPR notes.
* Adds suggested privacy policy text to Settings › Privacy › Policy Guide.

= 0.1.0 =
* First release: connect flow, recache on publish with grouping, sitemap sync, bot test, migration check.
