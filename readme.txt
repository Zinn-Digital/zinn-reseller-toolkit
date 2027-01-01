=== Zinn® Reseller Toolkit ===
Contributors: zinndigital
Plugin URI: https://zinndigital.com/wordpress-plugins/zinn-reseller
Author: Neil Lock — CEO, Zinn Digital® Ltd
Author URI: https://zinndigital.com
Tags: hosting, reseller, domains, woocommerce, api
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.7.64
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell Zinn Digital® hosting from your own site: search domains, sign clients into their panel, provision hosting on a paid WooCommerce order.

== Description ==

Run a hosting business from your own WordPress site. Zinn® Reseller Toolkit connects it to your Zinn® reseller account so your customers search for a domain, buy hosting through your own WooCommerce checkout and manage it, without ever leaving your brand.

= At a glance =

* **Live domain search** with your own prices, as a shortcode that needs no JavaScript.
* **One-click sign-in** from your site to your customer's hosting panel.
* **Hosting set up the moment a WooCommerce order is paid**, through your own payment gateway, with retries that can never provision twice.
* **AI agents (MCP)**: let your own AI app see your reseller overview, add clients, set plans and create or suspend sites, and order SEO and AI products for your clients.
* Every part is a separate switch; anything off loads no code at all.

It has three parts and **they are separate switches**. Turn on only what you need — nothing that is switched off loads any code, registers any hook or enqueues any stylesheet.

**1. Domain search**

Put `[zinn_domain_search]` on any page. A visitor types a name, and the results come back live. Once your reseller key is set they come from your own domain account with your own prices on them; before that, the search already works against the public catalogue and its prices.

* No JavaScript at all. The form is a plain search that works with scripting off, is crawlable, and produces a shareable result URL.
* Three honest answers, not two. Available, already registered, and **"we could not check"** — because when no registrar can be reached, telling a visitor a name is taken makes them abandon a name that may well be free.
* Results are cached for five minutes so a busy page does not hammer the registry.

Attributes:

`[zinn_domain_search placeholder="Find your domain" button="Search" tlds="com,co.uk,io"]`

`tlds` accepts up to five extensions. Leave it out and the default set is used.

**2. Panel link**

Put `[zinn_panel_link]` anywhere a signed-in customer will see it — a My Account page is the usual home. It renders a single link that takes them straight into their hosting panel, already signed in.

The sign-in link is minted **when the link is clicked**, not when the page is rendered, so it never sits in a page cache and never reaches a crawler. It is single-use and expires within minutes.

`[zinn_panel_link label="Manage my hosting"]`

**3. WooCommerce provisioning**

Sell hosting as an ordinary WooCommerce product, take the money through your own gateway into your own account, and hosting is set up the moment the order is paid.

* Set the Zinn® product line on the product's **Inventory** tab, or set one default for the whole shop in the plugin settings.
* On the same tab choose the **package** (one of your plans: it sets the client's allowances and the line on your wholesale statement), the **stack** (WordPress unless you choose otherwise) and the **billing interval**. A product with no package is not provisioned, and the order note says why.
* **Free domain with annual orders** (same tab, your choice per product): when the product is billed annually, the client's first domain bought through your domain product in the same order costs them nothing, once per client per product. You pay for the name from your Zinn® credit at your wholesale domain price. Leave it off and the domain is sold at its normal price. Guest checkouts get no free domain, as there is no account to record it against.
* **Region** (same tab): where new sites for the product are placed (a city such as `eu-de`, from the regions that can take a site today; blank = any region; not used on Footprint-Free, which has no region choice). A city with no room is refused at order, naming those that can.
* **Move a site to another region** from the order screen: the Zinn® hosting panel shows each site's region and a **Move to** choice with the charge stated first. The first move of a site in 12 months is free; after that the region move fee is added to your Zinn® statement (your client is not charged), and a paid move starts only when you tick **Accept the charge** (or the product's **Allow paid region moves** is on). Update the order to start it; the order note says what happened, and a webhook note follows when the move completes.
* The customer's chosen hostname is read from the order item's `zinn_domain` meta — set it from your own domain field, or from the domain search above.
* A returning customer's second order lands under the **same** client account, not a second one.
* Every call is idempotent, so a gateway retry or an order moved from Processing to Completed can never provision twice.
* If provisioning fails, the reason is written to the order as a note **and** shown in a panel on the order screen — never only to a PHP log where nobody would find it.

**4. AI agents (MCP)**

Connect an AI app such as Claude to this site with a WordPress application password, and it can work your reseller account for you: read your reseller overview, list or create clients, read or set a client's plan, list your plans and sites, create a site, suspend or unsuspend one with your own note, list the SEO and AI products you can resell with your prices, and order or stop one for a client. Nothing happens unless an administrator connected the app and it called the action, and you can switch it off under **Reseller Toolkit → AI agents (MCP)**.

= Compatibility =

* WordPress 6.6 or later, PHP 8.2 or later, single site or multisite.
* WooCommerce for provisioning on a paid order; the domain search and panel link work without it.
* Any payment gateway WooCommerce supports: the money goes to your own account.
* Works with most well-built WordPress themes and plugins.

= Zinn® Pro Membership =

Everything described above is free and stays free. If you want more, one Zinn® Pro Membership gives you the Pro versions of Page Builder Sandwich, Tranzly™, Zinn® SEO, Zinn® Cache and Zinn® Backups, and every Pro plugin we release next, from $149 a year: https://zinndigital.com/pro-membership

= Free support, 24/7 =

Help is free for everyone, free and Pro alike, around the clock. Ask on this plugin's wordpress.org support forum or at https://zinndigital.com/contact and Zinn Digital® answers.

= Source code =

The complete source is public at https://github.com/Zinn-Digital/zinn-reseller-toolkit

== Installation ==

1. Install and activate the plugin.
2. In your Zinn® dashboard, go to **Developer → API keys** and create a key. Give it only the permissions you need: `sites.create`, `sites.view`, `sites.delete`, `org.create`, `reseller.view` and `reseller.provision` for WooCommerce provisioning (the package list and putting the client on a package), `reseller.manage` to sell domains through your domain product, `reseller.view` and `reseller.provision` for the panel link.
3. In WordPress, go to **Zinn Digital® → Reseller Toolkit**, paste the key on the **Account** tab, and save.
4. The status panel at the top of that screen tells you whether a key is set and which features are switched on.
5. Switch on the modules you want on the **Features** tab.

== External services ==

= AI apps you connect (MCP sign-in) =

Only when an AI app such as Claude starts connecting to the site's MCP server does the site fetch that app's public OAuth client metadata from the address the app gives, for example `https://claude.ai/oauth/mcp-oauth-client-metadata` for Claude. Another AI app is reached only at the address that app gives, under its own terms and privacy policy. No site content is sent.

* Claude: terms https://www.anthropic.com/legal/consumer-terms, privacy policy https://www.anthropic.com/legal/privacy

This plugin lets you sell Zinn Digital® hosting from your own WordPress site. It is a front end
for the Zinn® reseller API and requires a reseller account.

**What is sent, and when**

* **Domain search (when a visitor searches).** The search term is sent to
  `https://api.zinndigital.com/v1/public/domains/search` (or `/v1/domains/search` when
  authenticated) to check availability and price. **The search term is the visitor's input; no
  other visitor data, IP address or identifier is added by this plugin.**
* **Programme and plan data.** `/v1/reseller/program` is read to render your plans and prices.
* **Connection status (when an administrator opens the plugin settings).** `/v1/api-keys/current`
  is read with your reseller credential to check the key holds every permission the plugin
  uses. Nothing about your customers or visitors is sent; it runs only once an API key is saved.
* **Panel address (when a client link is shown).** `/v1/reseller/brand` is read with your reseller
  credential to learn your own branded panel address, so client links point to your panel; the
  answer is cached for 12 hours. Nothing about your customers or visitors is sent; it runs only
  once an API key is saved, and the neutral panel address is used otherwise.
* **Provisioning (when a WooCommerce order is paid).** Three requests, in order. The customer's
  name and e-mail go to `/v1/orgs` so their hosting account can be created, the product's
  package goes to `/v1/reseller/clients/<client-id>/plan` (the package list on the product screen
  is read from `/v1/reseller/prices`), and the domain name and stack then
  go to `/v1/sites` (with the product's region, when it names one) so the site itself can be
  provisioned. This is a
  transfer of your customer's personal data to Zinn Digital® as a processor, and you should
  reflect it in your own privacy policy.
* **Region moves (only when a shop manager chooses one on the order screen).** The order panel
  reads `/v1/sites/<site-id>/region-move` (the site's region, the cities that can take it and the
  fee) and the product screen reads `/v1/catalog/app/regions`; a chosen move sends the region
  code to `/v1/sites/<site-id>/region-move`. Only the site identifier and the region are sent.
* **Domain registration (only when you mark a product as the domain product, and an order for a
  domain is paid).** The domain name, the registration period and the customer's billing contact
  (name, company, e-mail, phone and postal address, as the registrant the registry requires) go to
  `/v1/reseller/domain-orders` with your reseller credential, and the name is registered from your
  Zinn® credit. Adding a domain to the cart re-checks its availability and price with the domain
  search above. This is a transfer of your customer's personal data to Zinn Digital® as a
  processor (and on to the registry), and you should reflect it in your own privacy policy.
* **Order lifecycle (only with the WooCommerce module on).** When an order is refunded,
  cancelled or fails, or a subscription goes on hold, its service is suspended through
  `/v1/reseller/services/<service-id>/suspend`, and unsuspended when it is paid again; a plan
  change sends the new package. Terminating a service sends a delete to `/v1/sites/<site-id>`
  with the site's domain typed as confirmation. Only the service identifier and that domain
  are sent.
* **Client sign-in (when a signed-in customer presses "Open hosting panel").** This site asks
  `/v1/reseller/services/<service-id>/sso`, using your reseller credential, for a one-time link
  and then redirects the browser to `https://app.zinndigital.com`. No password and no customer
  credential passes through this site — only the identifier of the service being opened.
* **AI agents (MCP), only when an administrator's AI app asks.** Each request uses your reseller
  credential: `/v1/reseller/overview`, `/v1/orgs` (list or create a client: its name and
  currency), `/v1/reseller/clients/<client-id>/plan` (read or set a client's plan),
  `/v1/catalog/plans`, `/v1/reseller/services` (list sites) and
  `/v1/reseller/services/<site-id>/suspend` / `unsuspend` (with your own note), `/v1/sites`
  (create a site: client, product line and domain name), `/v1/reseller/extra-prices` (your SEO
  and AI product prices) and `/v1/reseller/clients/<client-id>/extras` (order or stop one for a
  client: the product code, who is billed, your order reference and optionally a site). Nothing is sent unless an administrator
  connected an AI app with an application password and that app called the action; switch it off
  under Reseller Toolkit → AI agents (MCP).

Nothing is transmitted until you enter reseller API credentials.

Service terms: https://zinndigital.com/legal/terms
Privacy policy: https://zinndigital.com/legal/privacy

* **Support diagnostics (only when you press send).** If you ask us for help, the plugin can send
  a support report to `https://api.zinndigital.com/v1/connector/diagnostics`. **You are shown the
  exact payload first, already redacted, and nothing leaves your site until you press send.**
  Credentials are excluded by declaration rather than by matching key names, and render as
  `[not sent — credential]`. The plugin never sends this on its own initiative.

== Translations ==

**Every string this plugin adds to your admin is translated into 58 languages** — labels, notices,
errors and settings, not a subset. The catalogues are bundled in the plugin, so they work as soon
as you set your site language; there is no separate language pack to install.

Every user-visible string is complete in every one of the 53 languages WordPress can serve
today:

Amharic (am), Arabic (ar), Azerbaijani (az), Bulgarian (bg_BG), Bengali (Bangladesh)
(bn_BD), Czech (cs_CZ), German (de_DE), Greek (el), Spanish (Spain) (es_ES), Persian
(fa_IR), French (France) (fr_FR), Gujarati (gu), Hebrew (he_IL), Hindi (hi_IN), Croatian
(hr), Hungarian (hu_HU), Armenian (hy), Indonesian (id_ID), Italian (it_IT), Japanese
(ja), Georgian (ka_GE), Kazakh (kk), Khmer (km), Kannada (kn), Korean (ko_KR), Lao (lo),
Malayalam (ml_IN), Mongolian (mn), Marathi (mr), Malay (ms_MY), Myanmar (Burmese)
(my_MM), Nepali (ne_NP), Dutch (nl_NL), Panjabi (India) (pa_IN), Polish (pl_PL), Pashto
(ps), Portuguese (Brazil) (pt_BR), Romanian (ro_RO), Russian (ru_RU), Sinhala (si_LK),
Albanian (sq), Serbian (sr_RS), Swahili (sw), Tamil (ta_IN), Telugu (te), Thai (th),
Tagalog (tl), Turkish (tr_TR), Ukrainian (uk), Urdu (ur), Uzbek (uz_UZ), Vietnamese
(vi), Chinese (China) (zh_CN)

A further 4 ship complete in the plugin — Hausa (ha), Somali (so_SO), Tajik (tg), Yoruba (yo) — but
WordPress core does not currently provide a locale for them, so WordPress cannot load them.

= Right-to-left =

Arabic, Persian, Hebrew, Pashto and Urdu are right-to-left. Every screen this plugin adds was
rendered in a real WordPress install in each of those languages and checked, not assumed.

= For translators =

`languages/` holds the `.pot` template plus a `.po`, `.mo` and `.l10n.php` for every language, so
corrections and new languages can be contributed directly.

== Frequently Asked Questions ==

= Do I need a Zinn® reseller account? =

Yes, for live prices, the panel link, provisioning and AI agents. The domain search works before you add a reseller key, using the public catalogue and its prices.

= Can a payment retry create the hosting twice? =

No. Every provisioning call is idempotent, so a gateway retry, or an order moved from Processing to Completed, provisions once. A failure is written to the order as a note and shown on the order screen.

= Do my customers' payments go through Zinn®? =

No. WooCommerce settles the money into your own account through your own gateway. This plugin runs after the order is paid and only tells the hosting platform to provision.

= Can I restyle the domain search? =

Yes. It ships with a deliberately small stylesheet that sets layout and state colour and nothing else. Override these classes in your theme: `.zinn-domain-search`, `.zinn-domain-results`, `.zinn-domain-result`, `.zinn-domain-result--available`, `.zinn-domain-result--taken`, `.zinn-domain-result--unknown`, `.zinn-domain-name`, `.zinn-domain-state`, `.zinn-domain-buy`, `.zinn-domain-error`.

= What happens if I deactivate the plugin? =

Nothing is provisioned or cancelled. Uninstalling removes the plugin's own settings; it deliberately leaves the links between your customers and their hosting alone, because those are the only record of what a customer is paying for.

= Does it work on multisite? =

Yes. Settings are per site, and uninstalling clears them on every site in the network.

== Screenshots ==

1. The settings screen and its connection status.
2. Domain search results on a page.
3. A WooCommerce order: the Zinn® hosting panel shows what provisioning did, or why it did not.

== Changelog ==

= 1.7.64 =
* The Zinn® Deploy line in our product list says what is free: your first app.
* The AI agents (MCP) section of the settings says in plain words what its switch does, and how an assistant signs in.

= 1.7.63 =
* Region: a hosting product can name the region its sites are placed in, and a shop manager can move a site to another region from the order screen, with the charge stated first (the first move in 12 months is free; a paid move needs your tick). A completed move is noted on the order from the webhook.

= 1.7.62 =
* Free domain with annual orders: only the endings you list on the product are free (empty covers .com, .net and .org), premium names are never free, and the free name is counted when the order is placed, so two unpaid orders cannot each take one. A cancelled order gives it back.

= 1.7.61 =
* Free domain with annual orders: a per-product switch that gives the client their first domain free on an annual hosting order; you pay for it at your wholesale domain price.

= 1.7.60 =
* Translation template (POT) regenerated.

= 1.7.59 =
* Translations updated in all 58 languages for a changed string.

= 1.7.58 =
* Readme and permission list name the branded panel address read (/v1/reseller/brand).

= 1.7.57 =
* The AI visibility link in the Zinn® panel now goes straight to its page.

= 1.7.56 =
* The Zinn® panel lists our other products (SEO Autopilot, AI visibility, RankLume, Zinn® Campaigns, Zinn® Social, Zinn® Deploy, cloud servers, domains, Best Launch Directories) and the Zinn Hub® offer is named for the page it opens: buy and sell websites.

= 1.7.55 =
* Client links (domain search "Register it") now go to your own panel address, read from your account, or the neutral client panel until you have one. Leave "Control-panel address" empty to use it.

= 1.7.54 =
* The default API address is now the neutral https://api.clientsitepanel.com (the old address keeps working) and requests carry a neutral User-Agent.

= 1.7.53 =
* Translation template refreshed after the webhook endpoint realignment.

= 1.7.52 =
* The shop now hears from Zinn® when a site it sold is suspended, restricted, reactivated or deleted: add a webhook in your Zinn® dashboard with your shop's address (shown in the settings) and paste its signing secret, and each change is noted on the order that sold the site. Deliveries are checked against the secret, and an older event never overwrites a newer one.

= 1.7.51 =
* The readme now lists the domain-registration request (/v1/reseller/domain-orders) under External services: what is sent, when, and the registrant data passed on.

= 1.7.50 =
* Sell domains in your own shop: mark one WooCommerce product as the domain product and the domain search puts "Register it" into your cart at your price (the product price, or the platform price plus your mark-up). When the order is paid the name is registered from your Zinn® credit at wholesale. If your credit is short, the order goes On hold with a note saying how much is needed; top up and set it back to Processing to register it exactly once. An order is never refunded or cancelled for this.

= 1.7.49 =
* An Arabic (or any translated) shop now shows a full hosting package's refusal in its own language, and the order screen labels the hosting site's id "Hosting site ID" instead of the raw meta key.

= 1.7.48 =
* The order-received page, order e-mails and the order screen label the hosting domain "Domain", as the cart does, instead of the raw key. My hosting says "Being suspended" or "Being restored" while a suspend or unsuspend is under way, and shows the outcome on the next page load (a read taken mid-change is never cached).

= 1.7.47 =
* Hosting products ask for the customer's domain on the product page and carry it onto the order, so a shop sells hosting out of the box. Platform refusals in order notes are written in the shop's language. My hosting shows the new state at once after a suspend, unsuspend, plan change or deletion. An order with several hosting products now provisions one site for each, from each line's own domain (before, only the first was provisioned); suspend, cancel and package changes act on the right site of each line.

= 1.7.46 =
* Three new AI agent (MCP) tools: list the SEO and AI products you can resell with your prices and margins, order one for a client (billed to you by default, never twice for the same reference), and stop one you bill yourself.

= 1.7.45 =
* The marketplace offer in the Zinn® panel now opens Zinn Hub®, where the marketplace lives.

= 1.7.44 =
* The connection status now says when you have no reseller plan yet, before the first order is refused (P7-212).

= 1.7.43 =
* The key permission listing now names GET /v1/api-keys/current, which the connection status check calls.

= 1.7.42 =
* The readme's External services section now lists the connection-status check (/v1/api-keys/current, read when an administrator opens the settings); 1.7.41 was never published.

= 1.7.41 =
* The connection status now checks that the API key holds every permission the plugin uses,
  and names each missing one, and says when the reseller programme cannot sell yet.

= 1.7.40 =
* Signed webhook receiver (verify + envelope unwrap) for Zinn Digital® service events.

= 1.7.39 =
* Readme: the order lifecycle calls (suspend, unsuspend, plan change, site deletion) are named under
  the external services, and the API key needs `sites.delete` for a termination.

= 1.7.38 =
* WooCommerce: a "My hosting" tab in My Account lists every hosting service the customer has, with its status, plan, disk and bandwidth use and a sign-in link for each; a customer who ordered as a guest can add those orders to their account after confirming a link sent to their email address.

= 1.7.37 =
* WooCommerce: a refunded, failed or cancelled order, or a subscription put on hold, suspends its hosting; payment after a hold unsuspends it (a Zinn® hold is never released from the shop); a cancelled or expired subscription schedules the deletion and notes the date on the order; a subscription switch changes the hosting plan.

= 1.7.36 =
* The MCP abilities registry now lists every input argument the tools accept.

= 1.7.35 =
* AI assistants: an ability that changes settings also accepts its input as a JSON body, instead of silently ignoring it.

= 1.7.34 =
* Tested up to WordPress 7.2.

= 1.7.33 =
* The key-permission list in the readme is derived from the plugin's own calls: org.create replaces org.read and sites.view is added, so the first order no longer answers 403.

= 1.7.32 =
* The readme states 58 bundled languages (pt_PT, ANS-259; W012).

= 1.7.31 =
* European Portuguese (pt_PT) translation (ANS-259).

= 1.7.30 =
* Improved the plugin description: free 24/7 support for everyone, the Zinn® Pro Membership, and clearer English (UK) text.

= 1.7.29 =
* Note: the front-end prefix changed from zd_ / zd-rt- to zdrt_ / zdrt-. A panel link or cached page made before this update stops working: open the client panel again for a fresh link, and update any custom CSS that targeted the old .zd-rt- class names.

= 1.7.28 =
* WordPress.org review classes: no wp-config keys read (zinn-backups); 4-character zdrt front-end prefix (zinn-reseller).

= 1.7.27 =
* WordPress.org review fixes and a shared admin kit update (diagnostics and promotions panels).

= 1.7.26 =
* Shared MCP code update: the WordPress.org version no longer carries the MCP sign-in, and the Pro discount check no longer sends the site address in its user agent.

= 1.7.25 =
* WooCommerce hosting orders provision again. Each hosting product now has a stack (WordPress by default), a package and a billing interval. A paid order puts the client on the package first, then creates the site recorded against it, so it carries your wholesale statement line and the client's allowances.
* A product with no package is not provisioned: the order note says why, and no client account is created.
* The AI action create-site sends the stack and records the site against the client's plan; a client with no plan is told to set one first.

= 1.7.24 =
* The readme links the plugin's public source repository.

= 1.7.23 =
* Shows the Zinn® Pro Membership offer in the plugin's Zinn® panel.

= 1.7.22 =
* The AI agents (MCP) panel now says to add the connection address as a custom MCP server in your AI app; developer mode is no longer needed.

= 1.7.21 =
* Improved: the shared settings framework is updated (no change to this plugin's settings screen).

= 1.7.20 =
* Security: the hosting-panel link and the AI-app "Disconnect" action check the signed-in user's capability as well as the nonce.

= 1.7.19 =
* WordPress MCP adapter updated to 0.7.1 (MCP protocol 2026-07-28, session-storage security fix); no deprecation notice from the bundled copy.

= 1.7.18 =
* Plural forms in every language now follow that language's own plural rules (Russian, Polish, Czech, Croatian, Serbian, Arabic, Hebrew, French and others), re-filled by the translator with a human check on the forms it could not tell apart.

= 1.7.17 =
* AI agents (MCP): this plugin's tools now always appear to your AI app, even when another Zinn® plugin on the same site is an older version.

= 1.7.16 =
* More dependable AI app sign-in (MCP): Claude and other AI apps connect to your site the same way whether a visitor, a scheduled task or a WP-CLI command started WordPress.

= 1.7.15 =
* Faster and lighter on servers: WP-CLI commands, scheduled tasks and AI agents (MCP) on your site now start with less memory, so they keep working beside large plugins such as WooCommerce.

= 1.7.14 =
* Translation template refreshed so every language stays complete.

= 1.7.13 =
* AI agent (MCP) tools load faster and use less memory.

= 1.7.12 =
* The MCP connection's sign-in response no longer switches off JSON escaping.

= 1.7.11 =
* Lighter start for WP-CLI commands: works within a 128 MB memory limit beside WooCommerce and other large plugins.

= 1.7.10 =
* The Zinn® panel now appears only on this plugin's own screens, never on the WordPress dashboard (WordPress.org guideline 11).

= 1.7.9 =
* The readme's External services section now lists the request made when an AI app signs in to the site's MCP server (its public OAuth client metadata); no behaviour change.

= 1.7.8 =
* Security-scan annotation on the AI agents (MCP) sign-in screen (no behaviour change): every value on its Allow button is escaped.

= 1.7.7 =
* AI apps such as Claude can now sign in with OAuth on a site where this is the only Zinn® plugin with an AI-agent server; the sign-in did not start there.

= 1.7.6 =
* MCP tools for AI connector directories: tool descriptions state only what each tool does (no references to other tools); every tool that takes input declares it; list results reach MCP clients as objects.

= 1.7.5 =
* Serbian: quotation marks are now „…“ throughout, as the Serbian WordPress translation team writes them.

= 1.7.4 =
* Translations follow each language's WordPress.org translation team style guide: its quotation marks, spacing before punctuation, apostrophes and ellipsis, and the forms of address it uses.

= 1.7.3 =
* Japanese follows the WordPress.org Japanese team's style guide: a half-width space around Latin text, half-width colons and question marks.

= 1.7.2 =
* New: two wp-config.php switches for the Zinn Digital® panel. define( 'ZINN_RESELLER_PROMO', false ); removes the panel (dashboard widget, settings block and footer), and define( 'ZINN_RESELLER_PROMO_HOSTING_URL', 'https://…' ); points its hosting offer at another https address.

= 1.7.1 =
* Security: the AI-app sign-in (MCP OAuth) checks a client's metadata address more strictly before fetching it (a public web address only, a limit per address, and a refused address remembered).

= 1.7.0 =
* AI apps such as Claude can connect by signing in (OAuth 2.1) — no application password needed; every MCP tool declares whether it is read-only or destructive.

= 1.6.2 =
* Every bundled translation is redone with the current Google model: each locale in its own script (Serbian in Cyrillic), in the register its WordPress translation team uses, with the original spacing, placeholders and entities preserved.

= 1.6.1 =
* AI agents (MCP) and REST: list and create clients, put them on plans, list, create, suspend and unsuspend their sites through your reseller account — from AI apps, administrators only. On by default; switch under Reseller Toolkit → AI agents (MCP).

= 1.6.0 =
* On sites hosted by Zinn Digital®, this plugin is now installed from WordPress.org, so it updates from WordPress.org like any directory plugin. No change to what it does.

= 1.5.0 =
* White label: the domain search and the "Manage my hosting" link no longer show our name to your visitors — neutral class names, form fields and stylesheet handle, and the stylesheet is inlined instead of linked from the plugin folder. Old search links and panel links keep working.

= 1.4.0 =
* Smaller download: the editable translation sources (.po) are no longer shipped; WordPress only ever loads the compiled .mo and .l10n.php files, which are unchanged.

= 1.3.0 =
* Updates install whenever you click Update, even months later: the download link is fetched fresh at install time instead of expiring in WordPress's saved update data.

= 1.2.10 =
* Security hardening: the design-token stylesheet validates every component id and strips anything that could close the inline style.

= 1.2.9 =
* WooCommerce provisioning no longer writes "No Zinn® API key is configured" onto orders that are not hosting; the settings screen says domain search already works before a key is set; readme and screenshot captions corrected; listed on WordPress.org.

= 1.2.8 =
* A neutral plugin description. The installation steps and the missing-key message now point at the real settings screen, Zinn Digital® → Reseller Toolkit, and describe its status panel as it is. Its "Open my Zinn® dashboard" button opened a page that does not exist; it now opens API keys.

= 1.2.7 =
* Translations: a word written in the wrong alphabet (for example a Korean word inside a Malayalam sentence, or an Urdu word ending a Punjabi one) is corrected in every language that had one. Each affected string was translated again and checked.

= 1.2.6 =
* Tested up to: 7.1 — the major version only, as WordPress.org's Plugin Check requires (7.1.1 was refused as invalid_tested_upto_minor).

= 1.2.5 =
* Tested up to WordPress 7.1.1.

= 1.2.4 =
* In a right-to-left admin language, the Zinn Digital® menu entry showed its trademark symbol on the wrong side of the name. The name is now isolated so it reads correctly in Arabic, Hebrew, Persian, Pashto and Urdu.

= 1.2.3 =
* The admin screens' styles and scripts are now enqueued through WordPress rather than printed into the page, so they can be dequeued, deferred or optimised by your site like any other asset — and they still work on a site whose security policy forbids inline code.

= 1.2.2 =
* Translations: every string this plugin's admin shows is now translated in every bundled language. A few strings the machine translator refused were shipping in English; they are now translated by hand.

= 1.2.1 =
* Hardening: a settings rule can no longer be mistaken for a PHP function with the same name. The same shared settings code is what stopped Zinn® Translate saving its settings. Nothing about how this plugin behaves changes.

= 1.2.0 =
The domain-search widget can be styled — four presets and eight colours and sizes you can override — and the settings screen now tells you whether anything is actually switched on.
= 1.1.3 =
* Documented two API requests the plugin has always made and the readme did not mention: creating the site after an order is paid, and minting the one-time hosting-panel sign-in link.

= 1.1.2 =
* Added: automatic updates from the Zinn Digital® control plane — the same signed, checksum-verified update path the other Zinn® plugins use. Previously a new version could not reach an installed site.

= 1.1.0 =
* Added the Zinn® panel: links to Zinn Digital® hosting, the Zinn® marketplace, Zinn Hub® and this plugin's user guide, from inside the WordPress admin.

= 1.0.0 =
* First release: domain search, panel sign-in link, and WooCommerce provisioning.
