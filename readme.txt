=== Queryra AI Search for WooCommerce – Semantic Search ===
Contributors: queryra, aisearch
Tags: ai search, semantic search, woocommerce search, product search, live search
Requires at least: 5.8
Tested up to: 7.2
Stable tag: 1.5.9
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce search that finds products despite typos, by SKU or by description. Live search plus AI semantic search. Free forever, no OpenAI key.

== Description ==

Queryra is an AI search plugin for WooCommerce and WordPress — a semantic search
engine that understands what customers mean, not just what they type.

**Two ways to search, one box.** When a shopper knows what they want, suggestions
appear as they type — name, picture, price, straight from your own catalogue. When
they only know how to describe it, the last row hands the question to AI search,
which finds the product anyway. Fast where speed is what matters, clever where it
is not.

**Your customer types "present for my girlfriend". Your WooCommerce store returns:
0 results.**

You sell gift boxes, perfumes, skincare sets — exactly what she'd love. But default
WooCommerce search can't connect "present for girlfriend" to "Gift Box".

Your customer leaves. Sale lost. This happens every day.

👉 **[See Queryra running →](https://queryra.com/showcase?utm_source=b9f1ce71)** — technology demos
on WordPress and WooCommerce, plus real customer stores using it in production.
One demo carries 220+ products across 10 brands. Your store could be on this page.

= AI Assistants Can Search Your Store Too =

WooCommerce can now let AI assistants search your catalogue. On its own, that search only
checks product titles and SKUs. Ask it for "something to keep my head warm" and it finds
nothing, even with a beanie in stock.

Switch on **AI shopping results** and assistants get the same results as your own search box,
matched by meaning.

* We tried 12 everyday searches on WooCommerce's sample products. WooCommerce alone found
nothing for 10 of them. With Queryra, every one returned products.
* Search History marks these searches as "AI assistant", so you can see what they ask for.
* A fifth of your monthly searches is always kept for your own shoppers.
* Off by default. Turn it on in Queryra → WooCommerce. Needs WooCommerce 11.4 or newer with its
own AI shopping option switched on.

= What is AI Search for WooCommerce? =

AI Search replaces WooCommerce's default product search with semantic search that
understands meaning. Your products stay the same. Your store stays the same.
Search just works.

**Trusted compatibility:**
Oxygen Builder, Breakdance, Elementor, Beaver Builder, ACF, Meta Box, TranslatePress, Weglot, MemberPress, B2BKing, and more.

**Default WooCommerce search → 0 results:**
❌ "my skin looks tired"
❌ "gift for mom who loves candles"
❌ "looking older than my age"

**Same store with AI Search → products found:**
✅ "my skin looks tired" → Night creams, recovery oils, eye patches
✅ "gift for mom who loves candles" → Scented candles, home fragrance sets
✅ "looking older than my age" → Anti-aging serums, firming creams

= Why Semantic Search =

WordPress and WooCommerce search match keywords, not meaning — that is how
keyword search works, and no amount of configuration changes it. Semantic search
is a different class of tool, and today it is the best kind of search for a
website: it matches what the visitor meant. Queryra is the first result in that
category in the WordPress plugin directory.

* [#1 for "semantic search" in the WordPress plugin directory](https://wordpress.org/plugins/search/semantic+search/) — September 2026
* [Independent video review — 4.8/5](https://www.youtube.com/watch?v=G3_euIYEZyA&t=968)

= Beyond Semantic Search =

AI Search goes further than vector search alone. A natural language query like
"wireless headphones under $80, not Beats" applies the price filter AND excludes
the brand automatically.
AI Search works as an AI product search engine for WooCommerce — handling
intent-aware queries, ChatGPT-style natural language, and B2B wholesale
bulk search. Powered by vector embeddings and LLM intent parsing.

= AI Search Compatible Plugins =

Queryra has confirmed integrations and tested compatibility with leading WordPress plugins:

**Page Builders:**
* [Oxygen Builder](https://queryra.com/docs/oxygen-integration?utm_source=b9f1ce71) — full Oxygen 4.x and 6.0 support, automatic content extraction
* [Breakdance](https://queryra.com/docs/breakdance-integration?utm_source=b9f1ce71) — native Breakdance content indexing

**Custom Fields:**
* [Meta Box](https://docs.metabox.io/integrations/) — text and group fields indexed automatically
* ACF (Free + Pro) — text, textarea, WYSIWYG, repeaters, groups

**B2B:**
* [B2BKing](https://queryra.com/docs/b2bking-integration?utm_source=b9f1ce71) — semantic AI search in bulk order forms (new in 1.4.1)

Queryra also runs alongside the plugins below. It does not hook into them — it
indexes the text saved in the post, and each plugin keeps doing its own job.

**Multilingual:**
* [TranslatePress](https://queryra.com/docs/translatepress-integration?utm_source=b9f1ce71) — posts are indexed in the language stored in the post; translations the plugin keeps in its own tables are not
* [Weglot](https://queryra.com/docs/weglot-integration?utm_source=b9f1ce71) — posts are indexed as stored; translations served at render time are not

**Membership & Affiliate:**
* [MemberPress](https://queryra.com/docs/memberpress-integration?utm_source=b9f1ce71) — member-only posts are indexed, and MemberPress keeps gating the content itself at render time
* [Easy Affiliate Pro](https://queryra.com/docs/easy-affiliate-pro-integration?utm_source=b9f1ce71) — posts are indexed, including the text in custom fields

More integrations and developer docs → [queryra.com/docs](https://queryra.com/docs?utm_source=b9f1ce71)

= AI Search for Page Builders & Custom Fields =

Page builder content used to be invisible to WordPress search. Queryra fixes this
— AI search reads the text those layouts hold:

* **Elementor AI search** — indexes content stored in `_elementor_data`, including
text widgets, headings, and product descriptions built with Elementor
* **Beaver Builder & Breakdance** — full content extraction from saved layouts
* **Oxygen Builder** — both legacy shortcode mode and modern JSON v2 supported
* **Gutenberg / WPBakery / Divi** — native support (content already in post_content)

= AI Search for Custom Fields & Taxonomies =

Most product data lives in custom fields, not the post content. Queryra reads it
automatically:

* **ACF (Free + Pro)** — text, textarea, WYSIWYG, repeaters, and groups indexed
without configuration
* **Meta Box** — text fields and group fields via the official registry
* **Custom taxonomies** — `book_genre`, `material`, `property_type`, or any public
custom taxonomy is sent to the AI search index, keyed by slug
* **Pods, JetEngine, Bricks Builder** — add their content yourself with the
developer filter `queryra_indexable_meta_content`

Smart filtering automatically excludes CSS values, hex colors, URLs, dates, and
bare numbers from the semantic search index — keeping AI relevance high.

= Make Your Store Discoverable by AI =

AI Search doesn't just help your customers — it helps AI assistants find your store.
Queryra automatically generates structured data and AI-readable files so ChatGPT,
Perplexity, Google AI Overviews, and Claude can recommend your products.

* Dynamic /llms.txt and /llms-full.txt for AI crawlers
* JSON-LD structured data: a Service block on your pages and a search-results block on searches Queryra answered (switchable in Queryra → Settings)
* X-Search-Engine header for AI attribution

Want extra visibility?

* **Site promotion** — your site gets featured on queryra.com and promoted across AI search platforms

= WordPress 7.0 Connectors API & Abilities API =

Queryra is a native WordPress 7.0 AI search connector. After activation, Queryra
appears in **Settings → Connectors** alongside OpenAI, Anthropic, and Google —
giving site owners a unified place to manage AI search configuration.

* **Connectors API** — Queryra registers as an AI search connector. Manage your
  Queryra API key from the standard WordPress 7.0 Connectors screen.
* **Abilities API** — Queryra exposes `queryra/semantic-search` as a discoverable
  ability. AI agents, chatbots, and assistants running on WordPress 7.0 can call
  Queryra natively for semantic product search.
* **Backward compatible** — Queryra works on WordPress 5.8+. Connector and ability
  features activate automatically on WordPress 7.0 and newer.

Queryra is one of the early AI semantic search plugins to register as a
WordPress 7.0 connector — making API key management consistent with other
AI providers in Settings → Connectors.

= AI Search Setup in 5 Minutes =

✅ Free demo — no credit card required
✅ No OpenAI account needed
✅ WooCommerce AI search ready in 5 minutes

[Start your free demo →](https://queryra.com/signup?utm_source=b9f1ce71)

1. Install and activate
2. Follow the Setup Wizard
3. Get your free API key at [queryra.com/signup](https://queryra.com/signup?utm_source=b9f1ce71)
4. One-click WooCommerce product import
5. Turn on AI search: one button at the end of the Setup Wizard, or **Enable Queryra AI Search** in Queryra → Settings
6. Done — AI search now understands your customers

No coding. No configuration headaches.
[WooCommerce AI Search Setup Guide →](https://queryra.com/docs/wordpress-integration?utm_source=b9f1ce71)

= WooCommerce Product Search Features =

* **Finds products despite typos** – AI search still gives a shopper who
misspells a product name the product they meant. The instant suggestions match
letter for letter, and a very short name with one wrong letter can still be missed
* **Natural Language Search** – Customers type like they think, AI search finds
what they need
* **Search by SKU** – When a shopper types a product's exact SKU, that product
comes first. AI search also covers titles, descriptions, categories, tags and
attributes
* **Semantic Search Ranking** – AI ranks results by meaning, not alphabetical order
* **Live Product Search** – Instant suggestions as customers type, matched in
your own shop. Off by default; switch it on in Queryra → Live Search
* **Automatic Import** – New products are sent to Queryra when you publish
them. Shoppers can find them after the next sync
* **Search Analytics** – See what customers search for, including zero-result
queries
* **Page Builder Support** – Indexes content from Elementor, Beaver Builder, Breakdance, Oxygen automatically
* **Custom Field Indexing** – Reads ACF and Meta Box custom fields out of the box

= WooCommerce Product Search Works With Any Store =

* **Beauty & Skincare** – "my skin looks tired" finds night creams
* **Fashion** – "something for a summer wedding" finds dresses
* **Electronics** – "good laptop for video editing" finds the right specs
* **Home & Garden** – "cozy living room" finds rugs, lamps, pillows
* **Food & Beverage** – "healthy snacks for kids" finds the right products

= Semantic Search for WordPress Content =

Queryra's semantic search also works with regular WordPress content — posts, pages,
and custom post types. Well-suited for knowledge bases, blogs, and FAQ sections.

= AI Search for B2B and Wholesale Stores =

AI Search includes native B2BKing integration starting from version 1.4.1.
The bulk order form's keyword search is replaced with semantic AI product
search — your B2B buyers find products by intent, not just exact SKUs or
names. Wholesale-specific use cases supported:

* "warm jackets for winter — bulk order"
* "shirts in cotton, breathable, wholesale pricing"
* "keychains and accessories — high quantity"

B2BKing's own visibility rules (group restrictions, per-product permissions,
category-level access) are fully respected. This integration requires the
B2BKing plugin.

= Why Replace Default WooCommerce Search? =

Default WooCommerce product search matches exact words. If your product is "Velora
Overnight Recovery Oil" and someone types "my skin looks tired", they get nothing.
AI search fixes that — customers find products even with vague or natural language
queries.

= Why Queryra vs Other WooCommerce Product Search Plugins? =

**No OpenAI Account Required** — Queryra includes its own search backend, so
you don't need to create a separate OpenAI account or manage external API keys.

**Indexed on YOUR WooCommerce Store** — Queryra indexes YOUR products,
descriptions, and categories — not generic global data.

**Intent-Aware AI Search** — Most semantic search plugins only match meaning.
Queryra goes further: "wireless headphones under $80, not Beats" applies the price
filter AND excludes the brand. Vector-only plugins ignore both.
[Why vector search isn't enough →](https://queryra.com/blog/beyond-vector-search-woocommerce?utm_source=b9f1ce71)

== Installation ==

= How to Install AI Search for WooCommerce =

1. **Install**: Plugins → Add New → Search "AI Search Queryra" → Install → Activate
2. **Setup Wizard**: Follow the guided AI search wizard that appears automatically
3. **Get API Key**: Create free account at [queryra.com/signup](https://queryra.com/signup?utm_source=b9f1ce71)
4. **Import Products**: One-click import sends your WooCommerce products to the AI search index
5. **Enable**: Turn on AI search with the button at the end of the wizard, and semantic search is ready

[WooCommerce AI Search Setup Guide →](https://queryra.com/docs/wordpress-integration?utm_source=b9f1ce71)

= WooCommerce Compatibility =

* WooCommerce simple, variable, and virtual products
* WooCommerce product SKUs, categories, tags, and custom attributes
* Regular WordPress posts, pages, and custom post types
* Any WordPress theme — AI search works without template changes
* Page builders: Elementor, Breakdance, Beaver Builder, Oxygen, Gutenberg, WPBakery, Divi
* Custom fields: ACF (Free + Pro), Meta Box
* Custom taxonomies: any public taxonomy registered with `public => true`

= Minimum Requirements =

* WordPress 5.8 or higher
* WooCommerce 5.0 or higher recommended
* PHP 7.4 or higher
* Free API key at queryra.com — no OpenAI account required

== Frequently Asked Questions ==

= Does it find products when customers misspell the name? =
Yes, once AI Search is switched on. Default WooCommerce search looks for each word
you type, so one wrong letter often ends in an empty results page. With Queryra, a
shopper who misspells a product name still gets the product they meant. Two things
are worth knowing: the suggestions in the Live Search dropdown match the letters as
typed, so the correction happens when the search itself runs, and a very short name
with one wrong letter can still be missed.


= Can shoppers find a product by its SKU? =
Yes. When a shopper types a product's exact SKU, that product comes first in the
results.


= Do shoppers find products if they type without accents? =
For product names, yes: a shopper who types "klicenky" finds key rings named
"Klíčenka …", and "minidiar" finds products named "Minidiář …". A word that appears
only in a category or tag name may not match when it is typed without accents, so
keep the important word in the product name or description as well.


= How do I find and install Queryra? =
In your WordPress admin, go to Plugins → Add New Plugin, search for "Queryra" and
install it. The plugin's page on WordPress.org is
wordpress.org/plugins/queryra-ai-search/. Activate it and follow the setup wizard.
A free Queryra account is enough to start.


= Is Queryra a WordPress AI search plugin, or only for WooCommerce? =
Yes. Queryra indexes posts, pages, custom post types, and WooCommerce products. The plugin name mentions WooCommerce because that is the most common use case, but Queryra is a full WordPress AI search connector — well-suited for blogs, knowledge bases, documentation sites, news sites, and any WordPress content type.


= Does Queryra have live search? =
Yes. Live Search shows product suggestions while a customer types — name, picture
and price — and it is matched inside your own WordPress, so it is instant, costs
nothing and does not count against your monthly search allowance. It works without
a Queryra API key, because the suggestions come from your own catalogue.

It is off by default: switch it on in Queryra → Live Search. The dropdown's last
row says "Search with AI" and hands the query to Queryra when a product name is not
what the customer typed — that search is the one that counts. If your theme renders
no search field of its own, place one with the `[queryra_search]` shortcode.


= Can AI assistants search my WooCommerce store with Queryra? =

Yes, from version 1.5.8. First allow it in WooCommerce → Settings → AI tools → AI shopping
(WooCommerce 11.4 or newer), then switch on "AI shopping results" in Queryra → WooCommerce.
Assistants that search your store this way then get Queryra's results, matched by meaning. These
searches count toward your plan. If Queryra cannot answer, for example when your searches are used
up, they get the standard WooCommerce results. Which assistants use WooCommerce AI shopping is up
to the companies behind them, so we cannot promise a particular one.


= Does AI Search work for B2B and wholesale stores? =
Yes. AI Search includes a native B2BKing integration starting in version 1.4.1.
The bulk order form's keyword search is replaced with semantic AI product search
— B2B buyers can search "warm winter jackets bulk", "cotton shirts wholesale
under bulk pricing", or "high-volume keyrings" and find relevant products by
meaning, not just exact keywords. All B2BKing visibility rules (B2B groups,
category restrictions, per-product permissions) are fully respected. AI Search
works equally well for B2C and B2B WooCommerce stores.

= Can AI Search understand price filters and brand exclusions? =
Yes — this is one of AI Search's signature capabilities. Customer queries
like "wireless headphones under $80, not Beats" automatically apply the price
filter AND exclude the brand. Most semantic search plugins only match meaning
by vector similarity; AI Search adds LLM-based intent parsing on top. It
understands price ranges ("under $50", "between $100 and $200"), brand
exclusions ("not Apple", "without Beats"), attribute requirements ("blue
cotton breathable"), and use-case contexts ("for hiking", "gift for mom").
This makes AI Search closer to ChatGPT-style search than to traditional
keyword or vector-only search plugins.
[Learn more →](https://queryra.com/blog/beyond-vector-search-woocommerce?utm_source=b9f1ce71)

= How is AI Search different from vector search plugins? =
Vector search alone matches concepts by mathematical similarity, but it
ignores customer intent — it can find products related to "wireless
headphones", but doesn't understand "under $80" or "not Beats" as filters.
AI Search combines vector search with LLM-based intent extraction. It knows
that "under $80" is a price filter, "not Beats" is a brand exclusion, and
"for working out" is a use-case context. The result: AI Search returns
products customers actually wanted, not just lexically related ones.
Pure vector search plugins (Pinecone-based, ChromaDB-only) miss these intent
signals — AI Search parses them automatically.

= Can I migrate from Relevanssi, FiboSearch, or SearchWP to AI Search? =
Yes. AI Search runs alongside existing search plugins during testing —
switch between them via Queryra → Settings → Enable AI Search. There's no
data migration needed; AI Search builds its own semantic index from your
WooCommerce products and WordPress content directly. Most stores migrate in
under 10 minutes: install, one-click product import, enable AI Search. If
the results aren't right for you, switch back instantly. Many stores keep
their old search plugin as fallback while testing.

= Can I customize AI Search results to match my theme? =
Yes. AI Search uses your theme's existing search results template — no HTML
or CSS changes needed. AI search results render through your theme's
standard search.php / archive-product.php template, so they automatically
match your store's design. For deeper customization, use developer filters
documented at queryra.com/blog/queryra-developer-filters — including result
ordering, indexable meta content, and indexable taxonomies. Most
themes work out of the box; advanced themes can override individual
template parts.

= Does Queryra work as a WordPress 7.0 connector? =
Yes. Queryra registers as a native WordPress 7.0 AI search connector. After activation on WordPress 7.0 or newer, Queryra appears in Settings → Connectors alongside the default AI providers (OpenAI, Anthropic, Google). You can manage your Queryra API key from the standard Connectors screen instead of (or in addition to) the Queryra settings page.

= Does Queryra support the WordPress 7.0 Abilities API? =
Yes. Queryra registers the `queryra/semantic-search` ability via the Abilities API. AI agents, chatbots, and other plugins running on WordPress 7.0 can discover and invoke Queryra's semantic search programmatically — natural-language search results are returned as a discoverable WordPress ability with input and output schemas.

= Does Queryra work on older WordPress versions? =
Yes. Queryra fully supports WordPress 5.8 through 7.0+. The Connectors API and Abilities API integration activates automatically on WordPress 7.0 sites; on older versions, Queryra continues to work through its own settings page (Queryra → Settings) with no feature loss for end users.

= How is Queryra different from OpenAI, Anthropic, and Google connectors? =
OpenAI, Anthropic, and Google are LLM providers — they generate text and images from prompts. Queryra is a search engine connector. Where LLM connectors create new content, Queryra finds existing content in your site by semantic meaning. They complement each other: an LLM connector can write a product description, then Queryra makes it findable. You can use Queryra alongside LLM connectors in WordPress 7.0 Settings → Connectors.

= What is AI Search for WooCommerce? =
AI Search is a semantic search plugin that replaces the default WooCommerce product search with AI-powered search. Instead of matching exact keywords, AI Search understands what customers mean — so "gift for mom who loves candles" finds candles, not zero results.

= How is this different from default WooCommerce search? =
Default WooCommerce search matches exact words only. AI Search uses semantic search to understand customer intent. A query like "my skin looks tired" returns night creams and recovery oils — products that match the meaning, not the words.

= Does AI Search work with WooCommerce products? =
Yes. AI Search indexes WooCommerce product titles, descriptions, SKUs, categories, tags, and attributes. It supports simple, variable, and virtual products, and any WooCommerce-compatible theme.

= Can AI Search handle natural language queries? =
Yes. Customers can search using natural language — "something warm for winter", "gift for dad who likes coffee", "wireless headphones not Beats under $80". AI Search extracts intent, price filters, and brand exclusions automatically.

= What is semantic search and how does it work? =
Semantic search understands the meaning behind a query, not just keywords. AI Search converts your products into AI embeddings and matches them against the customer's query using vector similarity — this is how it finds relevant products even when no keywords match.

= Is an OpenAI account or API key required? =
No. AI Search is powered by Queryra's backend — no OpenAI account, no API key management, nothing to pay per request. One free API key at queryra.com is all the plugin needs. Each plan has a monthly search allowance; when it runs out, visitors get WordPress keyword search until it resets, and the plugin says so in Queryra → Settings.

= Can a customer search in a different language than my products? =
Cross-language search. A shopper types in one language and finds products described
in another, with no synonym list to maintain. On our public demo an English
skincare catalogue answers the same query typed in Polish and in French, and on a
Finnish parts catalogue an English query for a kill switch returned the Finnish
part.

This is not the same as supporting many languages. Many search tools index several
languages and still keep each query inside its own language. Cross-language search
is the half we have measured; searching in the same language as a non-English
catalogue works on some shops and not on others.

= Will AI Search slow down my WooCommerce store? =
Searching does not touch your hosting at all: it runs on Queryra's servers, and results are cached, so a repeated search costs nothing. Indexing does use your site briefly — saving a post sends that one record to the API as part of the save, and the one-click import runs from the Queryra screen while you have it open. Neither touches a visitor-facing page.

= How do I set up WooCommerce product search? =
Install and activate the plugin, follow the Setup Wizard, get a free API key at queryra.com/signup, run a one-click product import, and turn on AI search with the button at the end of the wizard (or in Queryra → Settings). The plugin ships with AI search off, so that last step is the one that puts it in front of your visitors. Under 5 minutes, no coding required.

= What happens when AI Search finds no results? =
If your store search shows "no products found" for things you sell, that is the
problem Queryra is built to fix. AI Search falls back automatically to WordPress
default search so customers always see something. You can also use Search
Analytics to identify zero-result queries and fix gaps in your product catalog.

= Does it support WooCommerce product variations? =
A variable product is indexed as one record: the product itself, carrying its lowest price, its own SKU, and the full list of its attribute values. Individual variations are not indexed separately, so a variation-specific SKU is not searchable on its own. AI Search handles simple, variable, and virtual products.

= Can I control which products appear first in search results? =
Not today. Results are ordered by how well they match what the shopper typed, and there is no setting that puts chosen products first. Marking a product as Featured in WooCommerce does not move it up either.

= Does AI Search work with Elementor / Beaver Builder / Oxygen page builders? =
Yes. AI Search automatically extracts content from Elementor (`_elementor_data`),
Breakdance, Beaver Builder, and Oxygen (both legacy shortcodes and JSON v2). No
configuration needed — page builder content is indexed the same way as standard
post content.

= Does AI Search index ACF and Meta Box custom fields? =
Yes, and it decides by field type. From ACF (Free + Pro) it reads every field
whose value is text — text, textarea, WYSIWYG, select, checkbox, radio, and any
other type that is not skipped below — and it walks repeaters, groups, and
flexible content, so a nested field is read exactly like a field on its own.
Skipped by type: password, email, user, file, image, gallery, link, url,
page_link, post_object, and relationship — values that are credentials,
identities, or references rather than content. From Meta Box it reads text,
textarea, WYSIWYG, and heading fields, walks group and clone fields, and reads
select, radio, and checkbox list fields as the labels a shopper would type
rather than the keys they are stored as. For Pods, JetEngine, and Bricks
Builder, the developer filter `queryra_indexable_meta_content` hands you the
text Queryra already extracted, for you to append your own fields to.

= Can I search by custom taxonomies (not just categories and tags)? =
Yes. Queryra sends all public custom taxonomies (e.g. `book_genre`, `material`,
`property_type`) to the AI search index in a `taxonomies` field, keyed by slug.
Categories, tags, and the WooCommerce brand taxonomy continue to work as before.

= What Queryra sends to the API =

**Content indexing (posts, pages, products):**
For every published, searchable item of the post types you enable (default:
posts and pages; optionally products), Queryra sends:

* Title, content, excerpt (HTML stripped)
* Post type, permalink, featured image URL
* Categories and tags (names only)
* Text held in custom fields and page-builder layouts (ACF, Meta Box, Elementor, Beaver Builder, Breakdance, Oxygen) and in extra product tabs
* Custom taxonomies: term names, keyed by taxonomy slug
* For WooCommerce products: price, stock quantity, SKU, brand, short description, product attributes (e.g. Color, Size)
* Featured/sticky flag (stored with the record; it does not change the order of results)

That's it. Queryra does not read private posts, drafts, password-protected
posts, or products whose catalogue visibility keeps them out of search.
Published content that another plugin gates when the page is rendered — a
members-only page, for example — is indexed like any other published item, and
that plugin still decides what a visitor is shown.

**Search queries:**
When a visitor types in your search box, Queryra sends the query text, the
number of results to return, and any `filter_*` scope values present in the
search URL (for example a category a visitor narrowed to). Nothing else about
the visitor goes with it. If the visitor arrived at the results page from the
last row of the Live Search dropdown, the request also carries `source=live`,
which tells us that the row was used and nothing whatsoever about the visitor.
A search that arrives from an AI assistant through WooCommerce AI shopping
carries `source=assistant`, and the hostname the assistant publishes for itself
when it sends one - unverified, and never anything about a shopper.
Live Search itself sends nothing to us: it asks your own shop for matching
products. The API returns matching post IDs, which WordPress
then renders normally from your own database.

**Account status:**
When you open a Queryra screen in wp-admin, the plugin asks the API for your
plan and index status and sends your API key, the anonymous install id, and the
word `wp` to say which plugin is asking. This needs a key, so before you enter
one there is no such request; the first one of all — the check that validates
the key you just pasted — is made before any install id exists and carries
none. A key issued through a partner referral also sends your site URL, because
that is what the referral is for. Links from the plugin's screens to queryra.com
carry the install id once there is one, so we can tell which installs our
documentation serves.

**Anonymous usage analytics:**
Once an API key has been accepted, plugin lifecycle events (activation,
deactivation, setup milestones and error reports) send: a randomly generated
instance UUID (stored locally, no link to any user, and created by the first
report allowed out — so a site that never connects never has one), WordPress
version, PHP version, plugin
version, WooCommerce active flag, whether AI search is switched on, which
content types you enabled for indexing, counts of posts, pages, products and
public custom post types, how many of them are indexable, the time of the
event, and whether the site looks like a local, staging or production install
(worked out from your site address, which is not itself sent). Events that
report a problem also carry what went wrong — an HTTP status, which batch
failed, the error text with hostnames, IP addresses, ports and file paths
removed — capped so a large payload can never slow your site down. A problem is
recorded in the plugin's own "Recent issues" list on your site whether or not
anything is sent, so you can always see what broke even when we cannot. This
helps us prioritize compatibility fixes. You can switch off everything
described in this section, the two things you submit yourself included, by
adding the following line to your wp-config.php:

`define('QUERYRA_DISABLE_ANALYTICS', true);`

**How you found Queryra (noted once, when you activate):**
When you activate Queryra from the Add Plugins screen, the plugin notes which
tab you came from, the words you typed into that screen's search box (if you
used it) and your admin language. It keeps this on your site and sends it only
with the activation report (after you connect your API key) or with your answer
to the setup survey. This tells us which searches lead people to Queryra.
Nothing about your shop's visitors is included, and no web address is stored.
Installing from a ZIP file or activating later from the Plugins list leaves no
search words to note: the plugin records only which of the two it was, and your
admin language.

**Site profile (optional, user-declared):**
When the setup wizard opens you may optionally answer what kind of site you
run and what you expect from search. Because you submit it yourself, your
answer is sent once even if no key has been accepted yet, together with the
same anonymous install facts the analytics paragraph lists. It is not stored on
your site; only a small flag stays locally so the question is not asked twice.
Skipping sends no answer. That you skipped is reported as an ordinary automatic
event, so before a key has been accepted it is not sent at all. You can answer
or update it at any time in Queryra → Settings.

Your answer also carries the three fields described just above: which Add
Plugins tab you activated from, the search words if there were any, and your
admin language.

**Deactivation feedback (optional):**
If you choose to submit the feedback form when deactivating, your selected
reason and comments are sent to Queryra together with your site URL, the
plugin version and — only if you enter one — your email address for a reply.
The same details are also e-mailed to our support address. Skipping the form
sends no feedback content. The deactivation event that records whether the form
was submitted, skipped or never shown is automatic, so on a site that never had
a working key it is not sent.

= What Queryra NEVER sends =

* No visitor IP addresses
* No user agents or browser fingerprints
* No cookies or session identifiers
* No customer accounts, emails, or order data
* No browsing history or behavior tracking
* No personally identifiable information (PII) about searchers or customers
* No private, draft, password-protected or unpublished content
* No products you have hidden from search (WooCommerce catalogue visibility "Hidden" or "Shop only")
* Nothing at all, on its own, before you have connected a working API key

= Your control as a store owner =

* Choose which post types are indexed (Queryra → Settings)
* Disable AI search anytime — WordPress falls back to native search
* Deactivate the plugin — nothing further is sent, apart from the feedback form if you choose to fill it in
* Delete indexed records from the Queryra dashboard

= Security =

Two places where you can check Queryra yourself:

* [WPScan vulnerability database](https://wpscan.com/plugin/queryra-ai-search)
* [Source code on GitHub](https://github.com/GronRafal/queryra-wordpress-plugin)

**No third-party frontend scripts:** on public pages Queryra loads its own
minimal stylesheet, prints a `generator` meta tag, and prints the JSON-LD
described above, which you can switch off. No external JavaScript, no tracking
pixels, no third-party CDN requests. Two scripts of its own can appear, both
served from the plugin folder on your own site: a small inline snippet on
B2BKing's bulk order form, which relabels B2BKing's own loading text, and —
only if you switch on Live Search — the suggestions script, which loads the
first time a visitor uses a search field and asks only your own WooCommerce
store for matching products.

**Responsible disclosure:** Found a security issue? Email
contact@queryra.com. We will investigate on a best-effort basis and credit
reporters in the changelog.

**Full privacy policy:** [queryra.com/privacy](https://queryra.com/privacy?utm_source=b9f1ce71)


== Screenshots ==

1. Live search — instant product suggestions as the customer types, with a "Search with AI" row for the questions a product name cannot answer
2. AI search on a WooCommerce store: shoppers describe what they want in their own words, across 220+ products
3. Default WooCommerce search vs AI search — same query, 0 results vs relevant products found with semantic search
4. WooCommerce AI search results — natural language queries return meaningful, ranked products
5. AI search Setup Wizard — guided WooCommerce setup with one-click product import
6. AI search dashboard — real-time semantic search statistics and query analytics
7. AI search settings — simple configuration, one API key, no OpenAI account needed

== Changelog ==

= 1.5.9 =
* Added: the setup wizard starts with live suggestions you can turn on and try on your own products,
before creating an account.
* Added: without an account, the settings page shows only what works, and the dashboard shows the
next step.
* Added: WooCommerce → Settings → AI tools and Queryra → WooCommerce show what is left to do before
AI assistants can search your store.
* Changed: recent issues are written in plain sentences.
* Changed: an AI assistant's price limit now reaches the ranking.
* Changed: simpler wording in the settings and the setup wizard.
* Fixed: version 1.5.8 loaded WooCommerce translations too early. On some multilingual stores,
WooCommerce texts such as "Add to cart" could appear in the wrong language.
* Fixed: on sites that display PHP errors, the same problem showed a "translation loading" notice,
which could block login, saving settings and live search suggestions.
* Fixed: AI search starts by itself after an import run from the Queryra panel.
* Fixed: Relevanssi and ACF: Better Search no longer filter results that came from Queryra.

= 1.5.8 =
* Added: **AI shopping results**. AI assistants that search your store through WooCommerce AI
shopping can now find products by meaning, not only by title and SKU. Off by default; switch it on
in Queryra → WooCommerce. Needs WooCommerce 11.4 or newer. Search History marks these searches as
"AI assistant" and shows the domain the assistant gives for itself, which nobody verifies.
* Added: the settings page now shows when your searches renew.
* Fixed: an out-of-date renewal date is no longer shown.

= 1.5.7 =
* Added: Queryra notes where the plugin was installed from: the tab on the Add Plugins screen, the
words typed into its search box and your admin language. Nothing about your shop's visitors. The FAQ
"What Queryra sends to the API" has the details, including how to switch it off.

= 1.5.6 =
* Added: the Setup Wizard now ends with a **Turn on AI search** button, instead of saying setup
was complete while search was still switched off. And when your content is imported and indexed
with AI search off, the dashboard, the Plugins page and Queryra's own screen say so and turn it on
in one click. Dismiss that message and it stays away for a month.
* Added: the Queryra widget on your dashboard now says when search is not really running: nothing
imported yet, records waiting to be indexed, part of the catalogue missing from the index, or a
month with no searches at all. The Sync tab no longer shows a full green "0 / 0 (100%)" bar on an
empty index, Search History no longer says all searches returned results on a shop where nothing
was searched, and the Queryra screen keeps your last known figures on screen when the API does not
answer.
* Added: **Live Search** — instant product suggestions as customers type, matched inside your own
shop. Off by default; switch it on in Queryra → Live Search. It needs no Queryra API key: the
suggestions come from your own WooCommerce catalogue, cost nothing and count against no allowance.
With a key, the last row of the dropdown hands the query to AI search for the questions a product
name cannot answer. Products you hide from search, and products behind a password, stay out of the
suggestions. For themes that render no search field of their own, the `[queryra_search]` shortcode
places one.
* Fixed: Queryra's `queryra/semantic-search` ability was never registered with the WordPress
Abilities API, so AI agents and MCP clients could not discover it. The category it belonged to used
a slug WordPress rejects, and WordPress reported both refusals through a debug-only notice, so the
feature looked absent rather than broken. It now registers as documented. The ability name is
unchanged, so anything written against `queryra/semantic-search` works as published. Thanks to
Enkhbat for the report and for the environment details that made it reproducible.
* Fixed: a month with the search allowance used up was treated as an outage. Queryra reported it as
an error and then stopped asking the API for up to six hours, so search stayed on WordPress longer
than it had to. A spent allowance is now recognised for what it is: a plan state, not a fault.
* Fixed: the API key is no longer part of the request address. It travels in a request header, so
it stops being written into web-server access logs, monitoring tools and anything else that records
URLs. Nothing changes for your site.
* Fixed: the key field can no longer be left holding anything that is not a key. A credential
screen that writes its own masked display back into storage — WordPress 7.0's Connectors screen
does this — used to leave a row of bullets where the key had been, which was then sent on every
call and refused every time.
* Fixed: Queryra's own API-key message now appears on the WordPress 7.0 Connectors screen. It never
did, on any released version, because the screen was looked for under names WordPress does not use —
so a key the service had refused could still look accepted there.
* Changed: nothing at all leaves your site on its own before you have connected a working API key.
Plugin activation, deactivation and setup milestones used to be reported from an install that had
never connected. The deactivation form and the setup questions are unchanged: you send those
yourself, and only if you choose to.
* Changed: `/llms.txt` and `/llms-full.txt` no longer tell AI crawlers that this site has AI search
unless it really does — a key is connected and the switch is on. Before, a fresh install advertised
semantic search from the moment it was activated.
* Changed: the dashboard widget says when your search allowance renews, when Queryra knows the
date, instead of saying "this month" — the period runs from your registration date, not from the
first of the month.
* Changed: importing and searching now stop early on a site with no API key instead of building a
request that cannot succeed.
* Changed: the description AI agents read for the search ability now explains when to use Queryra
and when the built-in WordPress search is the better choice, and states that only indexed content
is searchable — so an agent reports what it could not find instead of concluding the content does
not exist.

For the full changelog history, see changelog.txt.

== Upgrade Notice ==

= 1.5.9 =
Recommended for everyone on 1.5.8. Fixes WooCommerce texts showing in the wrong language on some
multilingual stores, and a notice that could block login, saving settings and live search on sites
that display PHP errors.

= 1.5.8 =
AI assistants that search your store through WooCommerce AI shopping can now get Queryra results,
matched by meaning instead of only titles and SKUs. Off by default: switch it on in Queryra →
WooCommerce. Needs WooCommerce 11.4 or newer.

= 1.5.6 =
Adds Live Search: product suggestions as customers type, matched in your own shop, off by default.
Tells you if AI search is switched off, and turns it on in one click. Also: a spent allowance is
no longer an outage, nothing is sent before you connect a key, and Abilities API registration is
fixed.

== Privacy ==

Queryra is built with privacy in mind. This section explains exactly what
data leaves your WordPress site, what stays local, and how you stay in
control as the store owner.

**Before you connect an API key, nothing leaves your site on its own.**
Automatic reports — activation, deactivation, setup milestones, error reports
— wait until a key has been accepted at least once, and until then no install
id is created either. The exceptions are the two things you fill in and submit
yourself, both described in the FAQ: the site profile answer and the deactivation
feedback form. Once a key has worked, reporting continues even if that key
later expires or you remove it — that is when an error report is worth most.

The full breakdown — what is sent, what is never sent, how to switch reporting
off, and where to check the plugin yourself — is in the FAQ section of this
page, under "What Queryra sends to the API". Full policy:
[queryra.com/privacy](https://queryra.com/privacy?utm_source=b9f1ce71)

== Additional Information ==

= Support =

* [AI Search Documentation](https://queryra.com/docs?utm_source=b9f1ce71)
* [FAQ](https://queryra.com/faq?utm_source=b9f1ce71)
* [WooCommerce Product Search Setup](https://queryra.com/docs/wordpress-integration?utm_source=b9f1ce71)
* Email: support@queryra.com

= Links =

* [Showcase — demos and live customer stores](https://queryra.com/showcase?utm_source=b9f1ce71)
* [WooCommerce Search & AI Product Discovery Blog](https://queryra.com/blog?utm_source=b9f1ce71)
* [GitHub](https://github.com/GronRafal/queryra-wordpress-plugin)