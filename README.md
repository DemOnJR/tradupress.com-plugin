# Tradu – Visual Website Translator for WordPress

**A free, open source WordPress translation plugin.** Make your site multilingual by clicking the text on the page and typing the translation. It works with any theme and page builder, gives every language its own SEO-friendly URLs, and is safe for WooCommerce.

[![Checks](https://github.com/DemOnJR/tradupress.com-plugin/actions/workflows/checks.yml/badge.svg)](https://github.com/DemOnJR/tradupress.com-plugin/actions/workflows/checks.yml)
[![Latest release](https://img.shields.io/github/v/release/DemOnJR/tradupress.com-plugin)](https://github.com/DemOnJR/tradupress.com-plugin/releases/latest)
[![Licence: GPL v2 or later](https://img.shields.io/badge/licence-GPL--2.0--or--later-blue)](LICENSE)

[**Download the latest version**](https://github.com/DemOnJR/tradupress.com-plugin/releases/latest/download/tradu.zip) · [WordPress.org](https://wordpress.org/plugins/tradu/) · [Live demo](https://demo.tradupress.com/) · [Documentation](https://tradupress.com/docs) · [Website](https://tradupress.com/)

![Translating a WordPress page in the Tradu visual editor](wporg-assets/screenshot-1.png)

## Features

Every feature of the plugin is free, with any number of languages.

- **Visual translation editor:** click any text on the page and translate it in place, or work in a searchable list.
- **Translations survive edits:** change a sentence and only that sentence needs a new translation. The old one stays on the page until then.
- **Whole sentences:** bold text and links stay inside the sentence they belong to.
- **Multilingual SEO:** translated URLs with 301 redirects, hreflang and x-default, translated titles, descriptions and structured data, and sitemaps for WordPress, Yoast SEO and Rank Math.
- **WooCommerce translation:** products, categories, cart, checkout and customer e-mails in the customer's language.
- **Any theme or page builder:** Elementor, Divi, Bricks, Breakdance, Oxygen and the block editor. Posts are never duplicated.
- **Accessible language switcher:** block, shortcode, widget, menu item or floating button, with optional flags.
- **Fast:** no database queries on a cached page, and it works with the common cache plugins and CDNs.
- **No lock-in:** XLIFF, PO and CSV import and export, and WP-CLI commands.
- **Optional automatic translation** through Tradu Cloud, with a free monthly allowance for every site. Nothing is sent until you connect it.

## Install

**From WordPress:** go to **Plugins → Add New**, search for **Tradu** and install it. Updates arrive like those of any other plugin.

**From GitHub:** download [tradu.zip](https://github.com/DemOnJR/tradupress.com-plugin/releases/latest/download/tradu.zip), then upload it under **Plugins → Add New → Upload Plugin**. Older versions are on the [releases page](https://github.com/DemOnJR/tradupress.com-plugin/releases). Use a zip from there, not **Code → Download ZIP**, which is the source repository and does not install as a plugin.

Requires WordPress 6.2 and PHP 7.4 or newer. After activating it, choose your languages on the setup page.

## Moving from another translation plugin

Tradu imports your translations with one button, and only reads the other plugin's data: [WPML](https://tradupress.com/switch/wpml), [Polylang](https://tradupress.com/switch/polylang), [TranslatePress](https://tradupress.com/switch/translatepress). There is also a [guide for Weglot](https://tradupress.com/switch/weglot).

## Screenshots

| Every text in one list | The language switcher |
|---|---|
| ![List of translations with their status for each language](wporg-assets/screenshot-2.png) | ![Translated WordPress page with the language switcher open](wporg-assets/screenshot-3.png) |

## Help and contributing

- Questions about using the plugin: [support forum](https://wordpress.org/support/plugin/tradu/)
- Bugs and ideas: [open an issue](https://github.com/DemOnJR/tradupress.com-plugin/issues/new/choose)
- Code: see [CONTRIBUTING.md](CONTRIBUTING.md)
- Security problems: report them privately, see [SECURITY.md](SECURITY.md)

What changed in each version is on the [releases page](https://github.com/DemOnJR/tradupress.com-plugin/releases).

## Licence

[GPL-2.0-or-later](LICENSE). The flags are from [circle-flags](https://github.com/HatScripts/circle-flags) ([MIT](tradupress/assets/flags/LICENSE.txt)).

WPML, Polylang, TranslatePress, Weglot, WooCommerce and the other names above belong to their owners. Tradu is not affiliated with them.
