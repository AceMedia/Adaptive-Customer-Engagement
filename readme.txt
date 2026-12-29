=== Adaptive Customer Engagement ===
Contributors: shanerounce
Tags: lead tracking, analytics, attribution, phone tracking, b2b
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adaptive Customer Engagement provides a privacy-conscious, first-party way to track lead signals, session journeys, and phone number routing inside WordPress.

== Description ==

On PHP 8.6 with a capable ZIP extension, small Lambda template packages are built in memory. Inputs above one mebibyte and older runtimes retain the disk path. This only changes local packaging in the optional setup workflow, not tracking or AWS configuration.

This first release includes:

* custom database tables for sessions, events, companies, phone numbers, calls, enrichment cache, and saved reporting segments
* a public tracking endpoint for pageviews, click-to-call, download, and optional native form-submission events
* a public number-resolution endpoint for frontend placeholders
* a React-powered wp-admin app with dashboard, sessions, companies, WooCommerce interest, calls, phone numbers, tracking, privacy, enrichment, Amazon Connect, and AI screens
* rich single-record drilldowns for sessions, companies, calls, and numbers, with linked related data and charts
* a built-in lookup of the kind of network a visit came through (it names no organisation), a hook for add-on lookup providers, cached lookups, company linking, and an admin test lookup tool
* form-submission capture from the Adaptive Content Enhancer form plugin, linking declared contact details to tracked sessions and companies
* saved reporting segments and CSV exports across sessions, companies, calls, and WooCommerce reporting
* WooCommerce repeat-interest reporting for products, categories, sessions, and companies
* setup-focused admin pages for tracking, privacy, enrichment, Amazon Connect, AI, and phone-number management
* Amazon Connect setup fields for instance details, S3 export location, flow log group, credentials mode, and default contact flow
* OpenAI-backed website assistant controls for API key, model, prompts, frontend launcher copy, live site context, and visibility rules
* live Amazon Connect phone-number visibility in the setup UI, plus search and claim actions for available numbers
* Amazon Connect call import from S3 exports, plus stored-call matching and import status reporting
* sample/demo numbers kept visible for admin preview work without taking over live number resolution
* sample-data seeding for realistic recent local demo activity
* privacy-aware defaults with hashed IP support, raw IP expiry, admin exclusion, and bot/private-IP filtering

This release is already geared around live first-party tracking, WooCommerce interest reporting, and Amazon Connect operations. Broader CRM export workflows, deeper outbound automation, and fuller order-level revenue attribution remain later phases.

= Sales territories and leads =

* Draw sales areas by postcode on a map and say who covers each one, by product type and brand. Product types and brands are your own; nothing is built in for one trade.
* Enquiries, large orders and repeat visits become hot or warm leads, routed to the salesperson who covers that postcode and product.
* Leads can be collected before any salespeople are set up, and handed out later.
* Every company match shows what it rests on. Mark it right or wrong, and see how accurate each source of matches is.
* A leads inbox with search, filters, notes and won or lost outcomes. Salespeople get their own screen and map, limited to their leads and areas, that works on a phone.
* WordPress dashboard widgets for leads needing a reply, organisations visiting, and product and service interest.
* A list and map of businesses worth contacting, when an add-on supplies them. You choose the reasons and how much each matters, and add the good ones to your leads.
* Product and service insight: what is gaining or losing interest, who looks at it, and what is viewed without anyone getting in touch.
* Company accounts: one page per company with its salesperson, next step, people and full history. Possible duplicates are suggested, and any two accounts you join can be separated again.
* Reminders when a lead has had no reply, then a note to the manager. A salesperson who is away can name a colleague to cover.
* A report of leads, reply times and outcomes by salesperson and area, with an optional weekly email.
* An open API, signed webhooks and CSV download for sending leads to other systems. See `docs/API.md`.

== Installation ==

1. Upload the plugin to the `/wp-content/plugins/` directory, or install it from source.
2. Run `npm install` and `npm run build` if you are installing directly from the repository source.
3. Activate the plugin through the 'Plugins' menu in WordPress.

== Frequently Asked Questions ==

= Does this plugin send data to third-party marketing platforms? =

No. The current release is built around first-party tracking and internal data storage.

= Does this plugin already include Amazon Connect integration? =

Yes. The plugin already includes Amazon Connect setup, number visibility and claiming, contact flow visibility and creation, S3 call import, stored call matching, and telephony-focused setup controls. Website chat is now handled separately through the OpenAI-backed AI screen.

= Does the frontend chat widget use OpenAI now? =

Yes. The frontend website assistant is now plugin-managed and uses the saved OpenAI key, model, prompts, and live site context instead of the hosted Amazon Connect widget path.

= Does this support WooCommerce reporting already? =

Yes. It tracks product and category interest and surfaces repeat-interest reporting across products, categories, sessions, and companies.

= Can it send leads to my CRM? =

Yes. Set an address under Sales territories, Leads, Lead settings and each new lead and each change is posted there as signed JSON. Other systems can also read and add leads through the API with a WordPress application password. Nothing is sent anywhere until you set an address.

== Changelog ==

= Unreleased =
* New, off by default: when a visitor does not accept cookies, look up only which business the connection belongs to, with no cookie, page history or stored address, and an opt-out button for the privacy page. It works only where the banner's regional rules allow it, and never in the EU.
* Visitor tracking and business lookups now wait for the site's cookie banner (Adaptive Consent Engine, CookieYes or any WP Consent API banner) and stop when consent is withdrawn. The server refuses visits sent without it. A site with no banner records no visits until it has one, or says it handles consent itself.
* What the plugin stores is listed for the cookie banner and the WP Consent API, with suggested privacy policy wording in the WordPress policy guide.
* Provider keys: a site's own Companies House key now confirms UK companies on the register, and its own Google Places key still comes first. Without a key, an add-on can search instead (`ace_places_search`), and learns what the site confirms (`ace_companies_confirmed`). Keys are never passed on.
* Suggested businesses can be switched off for a site: `wp option update ace_sales_prospects_switch off`. A public dev. site can opt in to lookups: `wp option update ace_dev_site_lookups yes`.
* People on each company account: who they are, their role, where they came from and when. Add someone by hand or set a role. Covered by the personal data export and erase tools.
* Company accounts can show ownership, filing dates, warnings, public contracts and other sites, when an add-on supplies them.
* Leads inbox with search, filters, notes and won or lost outcomes.
* Leads, Prospects and Business Data have their own menu items. Dashboard widgets start at the top of the third column.
* Past enquiries and unpaid orders can be added as leads, with their own dates and no emails: `wp ace-engagement import-history` (add `--apply` to save).
* Fixed: a new enquiry could be left out of Leads when an imported one had the same number.
* Customers and past enquiries on the map, and company details from add-ons on each account.
* Leads are covered by the WordPress personal data export and erase tools.
* Open leads API, signed webhooks with retries, and CSV download.
* Reminders for unanswered leads with escalation to the manager, and holiday cover.
* Report by salesperson and area, with an optional weekly email.
* Prospects list and map, with a dashboard widget, for add-ons that suggest businesses.
* Product and service insight screen.
* Company accounts with a named salesperson, next steps, duplicate suggestions and undoable joins. New leads go to the account's own salesperson first.
* Time off can be booked ahead, and salespeople can search and filter their own leads.
* What each lead did before getting in touch, on the lead and on the salesperson's own screen.
* Admin screens keep clear of the edges on phones and tablets, and wide tables scroll inside their own frame.
* Overdue leads and salespeople who are away are marked on the map. The salesperson's screen works on a phone.

= 0.1.8 =
* Fix the due follow-up chat count, which compared the follow-up date with an empty string and made MySQL log "Incorrect DATETIME value". Counts are unchanged; a regression test now checks that no SQL compares a date column with an empty string.

= 0.1.7 =
* Bundle the shared Ace AI library 1.5.1, identical to the copy in Ace Crawl Enhancer and checked by `tests/shared-ai-manifest-test.php`. It now registers only under `acemedia_ai_bundles`, so the newest copy is elected in either plugin load order.
* Claude Code joins Codex CLI as a text connection through a runner set up on your own server; the connection screen explains how. The library never runs programs itself, and the old in-library Codex bridge is gone (runners use `acemedia_ai_cli_runner`, or `acemedia_ai_codex_runner` for Codex).
* Every AI provider stops when WordPress's own AI switch (`wp_supports_ai()`) is off, the connection screen recommends WordPress AI when a provider is set up under Settings > Connectors, and a read-only Abilities API ability reports the connection without any keys.

= 0.1.6 =
* Build small Lambda packages in memory on PHP 8.6, and add PHP 8.6 JSON and stream contract checks.

= 0.1.5 =
* Bundle the shared Ace AI connection library 1.4.0 under its new acemedia_ai_ names, matching Ace Crawl Enhancer 1.0.98, and call it by those names. A stored connection moves across with `wp acecrawl convert-names`.

= 0.1.4 =
* Add an optional abandoned-basket quote email for WooCommerce sites. Off by default and switched on per site under Privacy. One email per basket, 14-day quote, restore and sign-up links, opt-out and a retention purge.
* Show guests a small "save your basket" notice on the cart and checkout, and capture the checkout email as it is typed.
* Record each step (saved, emailed, opened, clicked, restored, converted, opted out) as anonymous first-party events, with a stats panel, `wp ace basket-recovery stats`, and GA4 dataLayer events for restore and conversion.

= 0.1.2 =
* Sign in with ChatGPT from Ace AI connection settings through a second, isolated Codex instance on the server (device-code login, no helper download or credential file).
* Route subscription text requests through the Codex bridge, with the account's model catalogue and a per-scope Codex home.

= 0.1.1 =
* Share one AI connection across Ace plugins, with multisite inheritance, site overrides and an off switch.
* Add the self-hosted ChatGPT sign-in helper, protected import, account model selection and streaming text requests.
* Keep token refreshes separate from paid API keys and report connection failures without changing billing.

= 0.1.0 =

* Initial public release with tracking, enrichment, calls, numbers, WooCommerce interest reporting, saved segments, exports, setup screens, sample data, and privacy foundations.
