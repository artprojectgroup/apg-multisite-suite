=== APG Multisite Suite ===
Contributors: artprojectgroup
Tags: multisite, multilingual, translation, media, network
Requires at least: 6.6
Tested up to: 7.2
Stable tag: 2.1.2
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

= Media =
* Share every upload with the linked sites without duplicating the file: each site gets its own media item, linked to one single file on disk.
* A column of the media library shows the sites that share each item.

= Users =
* Users who join a site join every linked site too, with the role you choose and the roles you leave out.

= Content =
* One language per site: link every post, page, product or term with its translations, or duplicate it to translate it.
* Machine translation of the duplicates with the AI connectors of WordPress 7.0.
* Simple WooCommerce products duplicated as translations.
* Language switcher in the menus, as a block, a widget or a shortcode, and hreflang tags.

= Settings, cloning and staging =
* Copy menus and widgets from one site to others.
* Clone a site into a new one, and search and replace texts in any site.
* A staging copy of a site of the network, to test changes before making them by hand in production.
* Export a site in a package and import it as a new site or over an existing one.

= Leaving the plugin =
* Give a site its own copy of the shared files, and the translations and users stay where they are: switching the plugin off loses nothing.

= Pro version =
[APG Multisite Suite Pro](https://artprojectgroup.com/shop/apg-multisite-suite) adds bulk work and two-way synchronisation: media replication, shared deletion, bulk user synchronisation, machine translation with DeepL, Google, OpenAI, Claude and other providers, the WPML and Polylang converter, linked WooCommerce stores with a shared stock, staging with push to production, cloning over existing sites, network packages and backups.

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
= 2.1.2 =
* Fixed: the Scheduled tasks check was always green; with WP-Cron off it now warns only when tasks are more than 15 minutes late.

= 2.1.1 =
* First public version.
