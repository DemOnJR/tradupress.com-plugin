=== Tradu – Visual Website Translator ===
Contributors: pbdaemon
Tags: translation, multilingual, translate, woocommerce, language switcher
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Translate your whole site from the front end. Translations survive edits, sentences keep their bold text and links, and every feature is free.

== Description ==

Tradu translates the final page your visitors see, so it works with any theme and page builder and never duplicates your posts. Translate visually on the page or in a list view, by hand, or automatically with the optional Tradu Cloud service.

* **Translations survive edits.** When you change a sentence, its old translation stays on the page (marked "Needs review") and only that sentence is translated again.
* **Whole sentences.** Bold text, links and brand names stay inside the sentence they belong to.
* **Unlimited languages, all free:** translated URLs with automatic 301 redirects (categories too), hreflang and x-default (in the page or in your sitemap), per-page control and a translator role.
* **Optional automatic translation** through Tradu Cloud, with a free monthly allowance for every site. Connect in one click from the settings.
* **Translate your whole site in the background:** every post, page, product, category and menu, at a steady pace, with progress, time left, pause and resume. Pages go live in each language as soon as they are translated, and anything you edit is translated first.
* **Usage control:**
	* hard monthly and daily caps
	* a ledger of every call
	* no duplicate calls
	* visits by known bots and crawlers never add text to translate
* **A glossary** for brand names and fixed terms, and one place to change a word in all existing translations, with a preview.
* **Know the cost first:** "Translate this page" counts the words before anything is sent.
* **WooCommerce-safe.** No markup is added to orders, PDFs or the REST API. Customer e-mails go out in the customer's language: the customer's name, address, e-mail address, phone number and order note are masked before anything is translated. Order pages, and pages viewed with a cart, are never read for text.
* **The checkout and your forms, too.** The names of your shipping and payment methods in the block checkout, and the messages of Contact Form 7, WPForms and Fluent Forms, are translated like the rest of the page. There is nothing to set.
* **Never touches page-builder editors** (Elementor, Divi, Bricks, Breakdance, Oxygen and others).
* **Fast:**
	* a per-page lookup cache
	* no database queries on a cache hit
	* works behind page caches and CDNs
* **No lock-in:**
	* XLIFF, PO and CSV export and import
	* one-button import from WPML, Polylang and TranslatePress
	* your translations stay when you delete the plugin, or one setting removes every trace
* **Search in the visitor's language:** the normal search box of your site and shop finds the translated words too.
* **Accessible:** a language switcher you can style (block, shortcode, widget, menu, floating), with flags if you want them.
* **WP-CLI** (`wp tradupress`) and a Health screen for diagnostics.

== Installation ==

1. Install Tradu from **Plugins → Add New**, or upload the `tradu` folder to `/wp-content/plugins/`.
2. Activate it.
3. The setup page opens. Choose your languages and press **Save and find my text**. (You can open it later from **Tradu** in the admin menu.)
4. Translate in the visual editor or in the list. Optional: click **Connect Tradu Cloud** to translate automatically; the monthly limit is under **Settings → Automatic translation**.
5. Open any page and click **Translate page** in the admin bar to translate visually, or use **Tradu → Translations** for the list view.

Pretty permalinks are recommended, so that each language gets its own folder (`/fr/`).

== Frequently Asked Questions ==

= Is the plugin free? =

Yes. Every feature of the plugin is free and unlocked: unlimited languages, the visual editor, translated URLs, SEO features, glossary, import and export, and WP-CLI.

= How does automatic translation work? =

Automatic translation is an optional external service, Tradu Cloud. Every connected site gets a free monthly allowance of words; larger allowances are available on cloud.tradupress.com. Translations are stored in your own database, so they stay on your site if you stop using the service.

= What if my Tradu Cloud plan doesn't cover one of my languages? =

If your current plan doesn't include automatic translation for a language, **Settings → Automatic translation** says so. You can still add that language and translate it by hand or import a file. Its text waits and is translated automatically once your plan covers it.

= Do I need Tradu Cloud? =

No. You can translate everything by hand in the visual editor or the list view, or import translations from XLIFF, PO or CSV files.

= Will it slow down my site? =

Translated pages use a per-page lookup cache: a repeat view needs no database queries. Automatic translation never runs while a page is built for a visitor; new text is translated in the background. The one exception is an e-mail to a customer (or the reply of a form, if you switched that on) with text that has no translation yet: it is translated when the e-mail is sent, which waits a few seconds at most.

= Which text does the plugin collect? =

The text it has to translate, from these places and from nowhere else:

* **Pages of your site**, read the way a visitor who is not logged in sees them. A page view is never read when it comes from a logged-in user (customer, member, editor) or a known bot, when it shows search results, the answer to a submitted form or an order, or when the browser holds a cookie that makes the page personal (a comment waiting for moderation, the password of a protected post, a shop session with a cart). When an editor views a page, the plugin asks your site for the same address once more, without any cookie, and reads that copy. Everything the page shows is part of its text, including approved comments and product reviews with their authors' names as the page shows them.
* **Published content:** the title, excerpt and content of published posts, pages and products, when you save them or scan the site. **Translate whole site** also collects the names and descriptions of public categories and tags, and the menus your site shows. Content is rendered without a logged-in user, and the content of password-protected posts is left out. The title of a published post, or the name of a public category or tag, is also collected when the plugin translates a link to it, so that its address can be translated too.
* **What you wrote for the checkout and for your forms:** the names and descriptions of your shipping methods, pickup locations, taxes and payment methods, the texts you changed in the cart and checkout blocks, and the messages of the forms on a page (Contact Form 7, WPForms, Fluent Forms). They are read from your settings. What a visitor types into a form or the checkout is never read.
* **What you give it:** text you translate in the visual editor, the files you import, and, when you migrate from another multilingual plugin, the translations that plugin stored (WPML and Polylang: the posts, categories and tags they translated, with their addresses, and their string translations; a translation that is still a draft is left out. TranslatePress: its string tables and translated addresses). The other plugin's data is only read, never changed.
* **E-mails to customers** (WooCommerce) that go out in another language, with the customer's details masked.
* **Optional, off by default:** with **Also send password e-mails and form replies in the visitor's language** under **Settings → Advanced**, the subject and text you wrote for the reply that Contact Form 7 or WPForms sends to the visitor. It is translated before the visitor's details are filled in: a field such as `[your-name]` stays a placeholder.
* **Optional, off by default:** with **Learn new dynamic text** under **Settings → Advanced**, text that scripts add to a translated page in the browser of a logged-in translator.

Password-protected and members-only content is therefore not translated automatically; a translator can translate it by hand in the visual editor.

= Can password e-mails and the replies of my forms be translated? =

Yes. Switch on **Also send password e-mails and form replies in the visitor's language** under **Settings → Advanced**. Password and account e-mails of WordPress then use the official WordPress translation; nothing is sent to a translation service for them. For the replies of Contact Form 7 and WPForms only the text you wrote is translated, never what the visitor typed. E-mails to you stay as they are.

= Part of my checkout is still in the original language. Why? =

WooCommerce's own words, such as "Place order", come from its official translation. **Tradu → Health** tells you if it is missing for a language; save **Settings → Languages** to install it. For a language WooCommerce is not translated into, switch on **Learn new dynamic text** under **Settings → Advanced** and open the checkout once in that language.

= Where does the plugin store its data? =

Translations and settings are stored in your database. The only files the plugin writes are the lookup cache, in the `tradu` folder of your uploads folder (`wp-content/uploads/tradu/`): JSON data files under names that cannot be guessed (each written through a short-lived temporary file), plus an `.htaccess` file and empty `index.html` files that close the folder to web requests on Apache and LiteSpeed. On other web servers the names that cannot be guessed protect the files, which only hold translations of public pages. On a multisite network every site has its own cache folder. The folder can be deleted at any time: the cache is rebuilt from the database.

= What happens to my translations when I edit a page? =

Unchanged sentences keep their translation. An edited sentence keeps its previous translation, marked "Needs review", until it is reviewed or re-translated.

= Is it compatible with my SEO plugin and page cache? =

Yes. Each language has its own URL with self-referencing canonicals and hreflang, so page caches and CDNs work normally.

When a translation changes, Tradu clears the pages it is on, so visitors see it at once. There is nothing to set. It works with WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, Cache Enabler, SiteGround Optimizer, Breeze, Hummingbird, Super Page Cache, Nginx Helper and Cloudflare's own plugin. If your web host has a cache of its own that none of these controls, clear it there.

hreflang is added either in the page head or in the sitemaps of WordPress, Yoast or Rank Math (one method at a time, as Google recommends). The sitemap lists the addresses of your translated pages in both cases.

= Can I export my translations? =

Yes. Use **Tradu → Import / Export** for XLIFF 1.2, PO or CSV, including translated URLs, or `wp tradupress export`.

= Do I lose my translations when I delete the plugin? =

No. Your translations and settings stay in your database, and everything is back when you install Tradu again. Only the cache files are removed.

To remove everything (tables, options and roles), switch on **Also delete all translations and settings when the plugin is deleted** under **Settings → Advanced** first. If nothing has been translated yet, nothing is left behind in any case. On a multisite network every site follows its own setting (on a network of more than 10,000 sites, the limit WordPress sets for work on all sites at once, only the main site is cleaned).

== External services ==

= Tradu Cloud =

Tradu Cloud is the optional automatic-translation service for this plugin, run by the Tradu team. Using it needs a Tradu Cloud account (free to create; every site gets a free monthly allowance). The plugin only contacts it after an administrator clicks **Connect to Tradu Cloud** (or pastes a site token) under *Settings → Automatic translation*, or **Connect Tradu Cloud** on the setup page. Nothing is sent before that, and nothing is sent after you disconnect.

What is sent, and when:

* **Connecting:** you are sent to `cloud.tradupress.com/connect` with your site address, the address of the settings page to return to and a one-time check value. On return, a one-time code and your site address are sent to `api.tradupress.com` to obtain the site token. While that request runs, the service reads a one-time confirmation (a hash of that code) from `/wp-json/tradupress/v1/cloud/verify` on your site, to make sure the request really came from it.
* **Translating:** the text segments to translate (with numbered placeholders for inline markup), the source and target language codes, your glossary terms and your style instructions, whether the request comes from an editor or from the background queue, plus your site token, your site address and the plugin version. When a sentence of your site was changed after it had been translated, its earlier wording and its earlier translation are sent with the new wording, so that the parts that did not change keep their translation. Requests are made from the background queue (WP-Cron; right after content is saved, so new text does not wait for the next WP-Cron run; when an administrator opens an admin page and the queue has not run for two minutes; the "Translate whole site" job; or `wp tradupress translate`), one at a time and at the pace the service asks for, when an editor clicks **Machine translate**, when an administrator clicks **Test** (one fixed sample sentence), and when a customer e-mail, or the reply of a form if you switched that on, needs a translation that doesn't exist yet. Of a form's reply only the text you wrote is sent, with its fields as placeholders, never what the visitor typed. In customer e-mails the customer's name, address, e-mail address, phone number and order note are masked first and never sent; the rest of the e-mail, such as product names and options, is translated like other text. Page views by visitors never call the service. The text that is sent is text the plugin collected from your site: the FAQ entry "Which text does the plugin collect?" lists where it comes from.
* **Plan and usage:** the plugin asks the service for the site's plan, the words left and the languages it covers. It does so when you open the plugin's list of translations or its settings (the answer is kept for ten minutes), when you click **Refresh** there, when a whole-site translation starts and, while one runs, together with the number of words still to translate, to get an estimate of the time left. While text is waiting for a language the service does not cover yet, the background queue asks again at most once an hour. These requests carry your site token, your site address and the plugin version, and, during a whole-site translation, the number of words still to translate; nothing else from your site.
* **Disconnecting:** the service is told to revoke the site token.

Service hosts: `api.tradupress.com` (API) and `cloud.tradupress.com` (account and connect page). Terms of service: https://tradupress.com/terms – Privacy policy: https://tradupress.com/privacy

= Other services =

* **WordPress.org language packs.** When you add a language with "Use official WordPress translations" enabled, WordPress asks `api.wordpress.org` which translation files exist for that language and for your plugins and themes, and downloads them from `downloads.wordpress.org`, using WordPress's own update mechanism. Privacy: https://wordpress.org/about/privacy/

== Screenshots ==

1. The visual editor: click any text on the page and translate it in place; links and bold text stay in the sentence.
2. The list view: every string of the site with its translation and status, for each language.
3. A translated page with the accessible language switcher open.
4. Languages: your site's language and any number of translation languages, each in its own folder.
5. Automatic translation: connect Tradu Cloud in one click; every site gets a free monthly allowance.
6. Import / Export: XLIFF, PO and CSV for translation agencies, and migration from another multilingual plugin.

== Credits ==

The optional flags of the language switcher are from circle-flags (https://github.com/HatScripts/circle-flags), MIT licence; the licence is in `assets/flags/LICENSE.txt`.

== Changelog ==

= 0.2.2 =
* New: moving from WPML, Polylang or TranslatePress. Tradu → Import / Export shows what the other plugin has for each language, and one button brings it over. It also works after you deactivated or deleted that plugin.
* New: categories, tags and product categories come over from WPML and Polylang, with their descriptions and addresses, and so do the texts of WPML String Translation and of Polylang's "Translations" screen.
* New: translated addresses come over from TranslatePress. Sentences with a link or a bold word, which TranslatePress keeps in pieces, are put together again.
* New: when a page has other blocks in its translation, the blocks that are the same on both still come over, and Tradu lists the pages to check.
* New: the first setup ticks the languages you had in the other plugin.
* Changed: an import never replaces a translation you approved in Tradu, and a translation that is still a draft in the other plugin is left out.
* Changed: large sites are imported in short steps, so the server's time limit no longer stops it.
* New: WPML and Polylang leave a page behind for every translation. After the move, one button turns those old copies into drafts. Nothing is deleted.
* Fixed: an imported page got another address ("about-2") than it had in the other plugin.
* Fixed: with WPML, a post first written in another language was taken for one in the language of the site.

= 0.2.1 =
* New: search in the visitor's language. A visitor who types the words of the translation finds the post, page or product. There is nothing to set.
* New: the sitemap (WordPress, Yoast, Rank Math) lists the address of every translated page, so search engines find them sooner. There is nothing to set.
* New: the address of a category, tag or product category can be changed for each language, on the screen where you edit the category. The old address keeps working.
* New: "Show flags" for the language switcher, off by default.
* Improved: the language switcher has a name for screen readers in every style, larger targets on phones, stays on the screen when it opens near an edge, and takes the colours of your theme in a list.
* Fixed: a category that got another address lost its translated one.

= 0.2.0 =
* New: the block checkout and cart of WooCommerce show your shipping methods, payment methods and changed headings in the visitor's language. There is nothing to set.
* New: the messages of Contact Form 7, WPForms and Fluent Forms are translated: "Thank you", "This field is required" and the others.
* New: password e-mails, and the reply a form sends to the visitor, in the visitor's language. Off by default, one checkbox under Settings → Advanced. What a visitor typed is never saved by Tradu or sent to be translated.
* New: Tradu → Health tells you when the official WordPress translation of a language is missing.
* Fixed: an order e-mail that WooCommerce had already written in the customer's language was sent to be translated once more. Now only your own words in it are.
* Fixed: the number and date of an order made the sentence around them a new text in every order. They are left out now.
* Fixed: text that a script changed again after it had been translated stayed in the original language.

= 0.1.9 =
* New: "Translate this page" in the Translations box of a post or page. It counts the words for each language first, and shows how many your plan has left. Nothing is sent before you press Start.
* New: the visual editor says how many words of the page are not translated yet, next to the button that translates them.
* New: change a word in all existing translations, under Tradu → Glossary. You see every change first and untick what should stay. It works without Tradu Cloud, and the earlier wording stays under "Earlier versions".
* New: after you change the glossary, Tradu tells you which existing translations do not follow it yet.
* Fixed: on a page nobody had opened yet, the visual editor took text without a translation for text of a WordPress language pack.
* Changed: words are counted the way Tradu Cloud counts them, so "don't" and "e-mail" are one word each.

= 0.1.8 =
* New: visitors see a changed translation at once, also with a cache plugin. Tradu clears the pages it is on in WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, WP-Optimize, Cache Enabler, SiteGround Optimizer, Breeze, Hummingbird, Super Page Cache, Nginx Helper and Cloudflare. There is nothing to set.
* New: "Earlier versions" under every translation, in the visual editor and in the list. Tradu keeps the last ten, with who wrote them and when, and one click on "Restore" brings one back.
* New: "Machine translate" also works on a translation a person approved. It asks first, and the approved one stays under "Earlier versions".
* Changed: deleting the plugin keeps your translations and settings, so everything is back when you install it again. To remove everything, switch that on under Settings → Advanced before you delete it.
* Fixed: with WP Fastest Cache, Hummingbird or Super Page Cache, visitors could get a page in another language than the one they asked for.
* Fixed: with "Translate URLs" switched off after it had been in use, pages with a translated address did not open in the other languages.
* Fixed: Tradu did not start on servers that keep table names in small letters (often Windows) when the table prefix of the site has capital letters.

= 0.1.7 =
* Fixed: with "Publish machine translations only after a person approves them" on, new machine translations stay hidden until they are approved. Before, one that needed review could still appear on pages, in e-mails, in web addresses and in the data for search engines. If you use this setting, look through "Needs review" once: what earlier versions carried over to edited sentences stays visible.
* Fixed: with the same setting on, an approved translation stays on the page when its sentence is edited.
* Fixed: a page left out of one language is translated into the others by "Translate whole site", and its text is not sent for the language it is left out of. Before, such a page was skipped in every language.
* Fixed: an order no longer hangs on new translations. Its e-mails wait a few seconds at most, all together; text that is not ready is sent in the original language and is translated for the next e-mail.
* Fixed: a very long text, or one that comes back without a translation, no longer stops or loses other text. It is listed under "Could not be translated", with the reason, and is not sent over and over.
* Fixed: the visual editor keeps what you typed when you open another text, marks it "Not saved yet" and asks before you leave the page.
* Fixed: importing a file no longer replaces an approved translation with one the file marks as needing work.
* Fixed: `wp tradupress translate --dry-run` only counts. Before, it also put the text in the queue.

= 0.1.6 =
* New: a setup page opens the first time you activate the plugin. Choose your languages, press one button, and Tradu finds all your text.
* Improved: the Tradu Cloud screen explains how connecting works and what is sent before you connect.
* Improved: the list of translations works on phones, shows which edits are not saved yet, and says why a list is empty.
* Improved: the language picker shows how many languages you have ticked and can clear them all.
* Improved: the admin screens and the visual editor are easier to use with a keyboard or a screen reader.

= 0.1.5 =
* Fixed: "Machine translate" in the visual editor keeps the current translation when the new one fails or comes back incomplete. Before, the text was left untranslated.
* Fixed: clicking "Machine translate" again on the same day translates the text again. Before, its translation was removed.
* Fixed: "Translate whole site" no longer sends requests to your own server without a pause while it waits for a limit, for its turn or for the service.
* Fixed: the daily clean-up keeps the text of pages that have not changed for more than 180 days.

= 0.1.4 =
* First public release.

== Upgrade Notice ==

= 0.2.2 =
Move from WPML, Polylang or TranslatePress with one button: pages, categories, texts and addresses.

= 0.2.1 =
Search in the visitor's language, translated addresses in the sitemap, editable category addresses and optional flags. No action needed.

= 0.2.0 =
The WooCommerce block checkout and the messages of your forms are translated too. Order e-mails use fewer words of your plan.

= 0.1.9 =
"Translate this page" shows how many words it sends before you press Start, and you can change a word in all existing translations at once, with a preview.

= 0.1.8 =
Recommended with a cache plugin: visitors see new translations at once, and always in the right language. Every translation keeps its earlier versions, and deleting the plugin no longer deletes your work.

= 0.1.7 =
Recommended if a person approves translations on your site: new machine translations stay hidden until they are approved. Orders no longer hang on new translations, and the visual editor keeps what you type.

= 0.1.6 =
A setup page for new sites, clearer admin screens, a list of translations that works on phones, and better keyboard and screen reader support.

= 0.1.5 =
Keeps your translations when "Machine translate" fails, and stops needless server load during "Translate whole site".

= 0.1.4 =
First public release.
