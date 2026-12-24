=== APG Multisite Suite ===
Contributors: artprojectgroup
Tags: multisite, multilingual, translation, media, network
Requires at least: 6.6
Tested up to: 7.2
Stable tag: 2.3.1
Requires PHP: 7.4
License: GNU General Public License v3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Link the sites of your Multisite network: shared media, synced users, one language per site with a language switcher, cloning and staging.

== Description ==
**APG Multisite Suite** turns the sites of a WordPress Multisite network into one linked project. Every feature is a module you switch on when you need it, and every module decides which sites are linked.

= From one website to a network =
* Turn a website into the main site of a network from *Tools → APG Multisite Suite*, with every address as it was.
* Sites list with the ID and icon of each site, its theme and active plugins, its last access and a mark on the sites hidden from search engines.
* Choose, site by site, which plugins its administrators may activate.
* Site groups: named groups of sites to filter the sites list, with bulk actions to add or remove sites.
* Active in column in Plugins and Themes of the network, and an Unused view of plugins.

= Media =
* Share every upload with the linked sites without duplicating the file: each site gets its own media item, linked to one single file on disk.
* A column of the media library shows the sites that share each item.

= Users =
* Users who join a site join every linked site too, with the role you choose and the roles you leave out.

= Content =
* One language per site: link every post, page, product or term with its translations, or duplicate it to translate it.
* Machine translation of the duplicates with the AI connectors of WordPress 7.0.
* Simple WooCommerce products duplicated as translations.
* Language switcher in the menus, also inside the Navigation block of block themes, as a block, a widget or a shortcode, and hreflang tags, also in the XML sitemaps of WordPress, Rank Math, Yoast SEO, SEOPress, All in One SEO and Slim SEO.

= Settings, cloning and staging =
* Copy menus, widgets and the navigation menus of block themes from one site to others.
* Clone a site into a new one, and search and replace texts in any site.
* A staging copy of a site of the network, to test changes before making them by hand in production.
* Export a site in a package and import it as a new site or over an existing one.

= Leaving the plugin =
* Give a site its own copy of the shared files, and the translations and users stay where they are: switching the plugin off loses nothing.

= Pro version =
[APG Multisite Suite Pro](https://artprojectgroup.com/shop/apg-multisite-suite) adds bulk work and two-way synchronisation: media replication, shared deletion, bulk user synchronisation, machine translation with DeepL, Google, OpenAI, Claude and other providers, the WPML and Polylang converter, linked WooCommerce stores with a shared stock, staging with push to production, cloning over existing sites, network packages, backups, bulk plugin activation in sites and groups, plugins and theme of new sites, and delegated network managers.

== Installation ==
1. Upload the plugin to `/wp-content/plugins/` or install it from *Plugins → Add New*.
2. Activate it on the whole network from *Network Admin → Plugins*. On a single website, activate it and use *Tools → APG Multisite Suite* to turn it into a network.
3. Switch on the modules you need in *Network Admin → Settings → APG Multisite Suite* and choose the sites each one links.

== Frequently Asked Questions ==
= Where is the documentation? =
In [our documentation](https://artprojectgroup.es/documentacion/apg-multisite-suite) (in Spanish) and [in English](https://artprojectgroup.com/documentation/apg-multisite-suite). The features of the Pro version are marked there.

= What happens to my data if I deactivate the plugin? =
Nothing is deleted. Give each site its own copy of the shared files first, from the Media tab, so every site keeps its uploads without the plugin.

== Changelog ==
= 2.3.1 =
* Fixed: works on SQLite, as in WordPress Playground: jobs no longer wait for one that does not exist, and cloning and the test environment copy the tables.
= 2.3.0 =
* Fixed: the key of the machine translator is no longer lost when the security keys of WordPress change, is never saved unencrypted, and if it cannot be read the screen says so.
* Fixed: saving the settings while a plugin is deactivated or the theme is changed no longer removes the roles, post types, menu locations or stores they offered; they are shown as «(not available now)».

= 2.2.1 =
* Fixed: on a single website with WooCommerce, saving a product or changing its stock gave a fatal error.

= 2.2.0 =
* New: language switcher block inside the Navigation block of block themes.
* New: the settings copy also copies the navigation menus of block themes, and a clone without content keeps the templates, global styles, fonts and menus of the source.
* New: publishing or linking a translation and copying settings purge the page cache of the affected sites.
* New: hreflang in the sitemaps of SEOPress, All in One SEO and Slim SEO; All in One SEO titles and descriptions are duplicated with the translation.
* New: the [Test] mark of test sites is translated into the language of the site.
* New: site groups: create named groups in Sites → Site Groups, filter the sites list by group and add or remove sites in bulk.
* New: Plugins and Themes of the network show in which sites each one is active, and Plugins has an Unused view.
* Fixed: automatic translation now translates the menus, buttons and labels of core blocks, and keeps the slugs of templates, menus, patterns and product attributes.
* Fixed: duplicating or translating makes menu categories, Query and WooCommerce product blocks, Avada forms and global elements, Divi global modules and the primary category and social images of Yoast SEO, Rank Math and SEOPress point to the target site.
* Fixed: content written by a super admin keeps its iframes and forms when a site administrator duplicates it; when HTML is lost, the Activity tab says what.
* Fixed: the role table of each site, in Users, no longer sticks the text to the borders.
* Fixed: copying templates, template parts and block navigation menus points their images, covers, galleries, files, videos and backgrounds to the media of the target site, as do the background images of global styles and of duplicated content.
* Fixed: copied fonts renamed on the target are renamed in its global styles too, and undoing the copy deletes the font files it added.

= 2.1.2 =
* Fixed: the Scheduled tasks check was always green; with WP-Cron off it now warns only when tasks are more than 15 minutes late.

= 2.1.1 =
* First public version.
