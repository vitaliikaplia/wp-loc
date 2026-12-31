# WP-LOC

WP-LOC is a lightweight multilingual plugin for WordPress, built by Vitalii Kaplia for client and personal projects. It replaces WPML on typical custom-built sites — posts, pages, custom post types, categories and tags, menus, media and settings in several languages — without WPML's weight.

It keeps translation links in the same `icl_translations` table and provides the same `icl_*` / `wpml_*` functions and filters as WPML, so an existing WPML site can switch over without converting its data, and most themes and plugins written for WPML keep working.

## What it does

- The default language lives at the site root; every other language gets its own prefix, like `/en/`.
- Each translation is a separate post, term or menu linked into a translation group. The front end gets a language switcher, `hreflang` tags and the right `<html lang>` and `dir`; right-to-left languages such as Arabic or Hebrew also switch the text direction of the post, term and options editors when the admin itself is left-to-right, and the other way round.
- Posts created by code, imports or WP-CLI get the language of the request (switch it with `do_action( 'wpml_switch_language', $code )`), and terms of any language can be assigned to them by ID.
- Shared things stay in sync inside a group: status, featured image, categories and tags. Menus can be synced from the default language in one click.
- Works with Advanced Custom Fields, Yoast SEO, Timber and Yoast Duplicate Post.
- Optional AI translation of titles, term names and menu links through the WordPress 7 AI connectors, or of titles and term names with Chrome's built-in translator. New translation copies can be translated in the background.
- WP-CLI commands: `wp wp-loc create-translations` creates missing translation copies, `wp wp-loc translate` translates posts with AI.
- Tools for AI agents: three WordPress Abilities — `wp-loc/get-translations`, `wp-loc/link-translation` and `wp-loc/create-translation` — that MCP servers offer to agents. [Simple MCP](https://github.com/vitaliikaplia/simple-mcp) 2.7+ shows them as `wp-loc-get-translations` and so on once **Plugin and theme tools** is on for the role in its **Role permissions**; until then agents keep its built-in `wploc_*` tools. They can be switched off under **Multilingual → Settings → Integrations**.
- Languages are added under **Multilingual → Languages**, which also downloads WordPress's translation files for them. The default language is the WordPress site language: making another language the default there (or picking it under **Settings → General**) moves the site title, homepage, ACF options and Yoast settings saved for it into place.
- When another multilingual plugin has left its data behind, a one-time wizard offers to adopt it; on a site without such data it does not appear.

## Requirements

WordPress 6.0 or newer (6.9 for the AI-agent tools, 7.0 for the AI features) and PHP 8.1 or newer.

## Installation

Upload the `wp-loc` folder to `wp-content/plugins/` and activate it. The site language becomes the default language; add the others under **Multilingual → Languages**. Updates come through the normal WordPress updater, straight from this repository.

## Development

The admin CSS and JavaScript in `assets/` are plain files, loaded as they are: there is nothing to build.

## Contributors

Thanks to [Oleg Valko](https://github.com/valko-pro) and [Pavlo Bondarchuk](https://github.com/pavlo-bondarchuk) for their pull requests: fixes for routing, hreflang, ACF, options and translation sync, the list language tools, the backfill command and the AI translation features of 1.13.0.

## License

GPLv2 or later. Author: Vitalii Kaplia — [kaplia.pro](https://kaplia.pro/). Plugin site: [wp-loc.com](https://wp-loc.com/).
