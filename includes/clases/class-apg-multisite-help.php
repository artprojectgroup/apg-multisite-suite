<?php
/**
 * Contextual help of the settings page: the native Help tab of WordPress, one panel per tab of
 * the plugin, explaining every section and setting. The full documentation lives on the website
 * and is linked from the sidebar.
 *
 * @package APG_Multisite_Suite
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the help panels to the settings screen.
 */
class APG_Multisite_Help {

	/**
	 * Address of the full documentation, in Spanish.
	 */
	const DOCS_URL = 'https://artprojectgroup.es/documentacion/apg-multisite-suite';

	/**
	 * Address of the full documentation, in English.
	 */
	const DOCS_URL_EN = 'https://artprojectgroup.com/documentation/apg-multisite-suite';

	/**
	 * Address of the support centre, in Spanish.
	 */
	const SUPPORT_URL = 'https://soporte.artprojectgroup.es';

	/**
	 * Address of the support centre, in English.
	 */
	const SUPPORT_URL_EN = 'https://support.artprojectgroup.com';

	/**
	 * Support forum of the free version on WordPress.org.
	 */
	const FORUM_URL = 'https://wordpress.org/support/plugin/apg-multisite-suite/';

	/**
	 * Whether the user reads the administration in Spanish: the documentation and the support
	 * centre in Spanish, otherwise in English.
	 *
	 * @return bool
	 */
	private static function in_spanish() {
		return 0 === strpos( get_user_locale(), 'es' );
	}

	/**
	 * Adds the panels of the current tab. Hooked to load-{settings page}.
	 */
	public static function add_tabs() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		// A website that is not a network yet only has the screen to convert it.
		// The staging of a single website has its own screen, under Tools.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which help to show.
		$tab  = ! is_multisite() ? ( APG_Multisite_Staging_Module::SINGLE_PAGE === $page ? 'staging' : 'network' ) : ( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only chooses which help to show.
		// The Plugins tab of the edition of a site.
		if ( APG_Multisite_Sites::PAGE === $page ) {
			$tab = 'sites';
		}
		// Sites → Site Groups.
		if ( APG_Multisite_Site_Groups::PAGE === $page ) {
			$tab = 'groups';
		}
		// Tools → Translations and Tools → Orders of the network: the help of their module.
		if ( APG_Multisite_Translation_Status::PAGE === $page ) {
			$tab = 'content';
		}

		foreach ( self::get_panels( $tab ) as $id => $panel ) {
			$screen->add_help_tab(
				array(
					'id'      => 'apg_multisite_help_' . $id,
					'title'   => $panel['title'],
					'content' => self::render( $panel['items'] ),
				)
			);
		}

		// The free version is supported in the forum of WordPress.org; Pro, in the support centre.
		$support = '<p><a href="' . esc_url( self::FORUM_URL ) . '" target="_blank">' . esc_html__( 'Support forum', 'apg-multisite-suite' ) . '</a></p>';
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More help', 'apg-multisite-suite' ) . '</strong></p>' .
			'<p><a href="' . esc_url( self::in_spanish() ? self::DOCS_URL : self::DOCS_URL_EN ) . '" target="_blank">' . esc_html__( 'Full documentation', 'apg-multisite-suite' ) . '</a></p>' .
			$support
		);
	}

	/**
	 * Outputs a panel: a lead paragraph and a list of term => explanation.
	 *
	 * @param array $items First item: lead text (string). Then term => explanation.
	 * @return string
	 */
	private static function render( array $items ) {
		$html = '';
		$list = '';

		// The texts only keep <code>, for the shortcodes, functions and filters they name.
		$allowed = array( 'code' => array() );
		foreach ( $items as $term => $text ) {
			if ( is_int( $term ) ) {
				$html .= '<p>' . wp_kses( $text, $allowed ) . '</p>';
			} else {
				$list .= '<li><strong>' . esc_html( $term ) . '</strong>: ' . wp_kses( $text, $allowed ) . '</li>';
			}
		}

		return $html . ( '' !== $list ? '<ul>' . $list . '</ul>' : '' );
	}

	/**
	 * Panels of a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return array Panel ID => array( title, items ).
	 */
	private static function get_panels( $tab ) {
		$relationships = array(
			__( 'Site relationships', 'apg-multisite-suite' ) => __( 'one row per site with the sites it is linked with. A link always goes both ways: marking a site in one row marks it in the other row too. Link every site and Unlink every site mark or clear every box before you save. Each module has its own relationships, so you can share media between every site and link as translations only the sites of one website.', 'apg-multisite-suite' ),
		);

		switch ( $tab ) {
			case 'sites':
				return array(
					'sites' => array(
						'title' => __( 'Plugins of the site', 'apg-multisite-suite' ),
						'items' => array(
							__( 'What the site uses, and which plugins the administrators of the site may activate. The themes it may activate are chosen in its Themes tab.', 'apg-multisite-suite' ),
							__( 'What the site uses', 'apg-multisite-suite' ) => __( 'its theme, the plugins active in the site and the ones active in the whole network.', 'apg-multisite-suite' ),
							__( 'Administrators of the site', 'apg-multisite-suite' ) => __( 'in Plugins the site may activate: May activate every installed plugin, or May only activate the plugins below, those of Allowed plugins. The others disappear from the Plugins screen of the site and cannot be activated there, one by one, in bulk or through the REST API. The plugins already active stay active and visible. Super admins and WP-CLI are not restricted. The administrators of the sites only see the Plugins menu if it is turned on in Network Settings → Menu Settings.', 'apg-multisite-suite' ),
							__( 'Allowed plugins', 'apg-multisite-suite' ) => __( 'the plugins they may activate. Those active in the whole network, or that can only be activated in the network, are not in the list.', 'apg-multisite-suite' ),
							__( 'Network Admin → Sites', 'apg-multisite-suite' ) => __( 'the list of sites shows the ID and icon of every site, its Theme and plugins, its Last access (the last time a user logged in on it) and, when it is hidden from search engines, a mark next to its name.', 'apg-multisite-suite' ),
							__( 'Network Admin → Plugins and Themes', 'apg-multisite-suite' ) => __( 'the Active in column says where each plugin or theme is active: The whole network, the sites that use it (a theme also when it is the parent theme of a site) or Unused. Plugins has an Unused view with the plugins no site uses.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'groups':
				$items = array(
					__( 'Groups gather sites under a name, such as Shops or Languages of the EU.', 'apg-multisite-suite' ),
					__( 'Add New Group', 'apg-multisite-suite' ) => __( 'a name and its sites. Edit changes both; Delete removes the group and never touches its sites.', 'apg-multisite-suite' ),
					__( 'Network Admin → Sites', 'apg-multisite-suite' ) => __( 'the Groups column shows the groups of each site, and its links or the group filter show only the sites of a group. Select sites and use the bulk actions Add to group or Remove from group. The main site has no checkbox there: add it from this screen.', 'apg-multisite-suite' ),
					__( 'Deleted sites', 'apg-multisite-suite' ) => __( 'leave every group on their own.', 'apg-multisite-suite' ),
				);
				return array(
					'groups' => array(
						'title' => __( 'Site Groups', 'apg-multisite-suite' ),
						'items' => $items,
					),
				);


			case 'media':
				return array(
					'media' => array(
						'title' => __( 'Media', 'apg-multisite-suite' ),
						'items' => array(
							0 => __( 'Every file uploaded to a site is saved once, in the shared uploads folder of the network, and appears in the media library of every linked site, each one with its own title, alternative text, caption and description, which start as those of the original.', 'apg-multisite-suite' ),
							__( 'Settings', 'apg-multisite-suite' ) => __( 'deleting a copy only removes it from that site, and the file stays on disk while another site uses it. Site that owns the media library is the only one where Media File Renamer renames files, the main site unless you choose another, and there only the files no other site shares.', 'apg-multisite-suite' ),
						) + $relationships + array(
							__( 'Troubleshoot', 'apg-multisite-suite' ) => __( 'two tools, each in its own subtab. Check and repair the links finds copies whose original is gone, copies deleted without the plugin knowing and missing files, and fixes what it can with Repair what can be repaired. Give a site its own copy of the files copies the shared files of a site to its own folder, to take it out of the sharing or before deactivating the plugin.', 'apg-multisite-suite' ),
							__( 'Shared with', 'apg-multisite-suite' ) => __( 'a column of the media library that lists the sites that share each item, the original marked, each a link to that copy.', 'apg-multisite-suite' ),
							__( 'Media uploaded before', 'apg-multisite-suite' ) => __( 'the media a site had in its own folder before you switched the module on keeps working, and so does the shared media if you switch it off.', 'apg-multisite-suite' ),
							__( 'Deleted sites', 'apg-multisite-suite' ) => __( 'before a site is deleted, its media items leave their groups: the copies of its originals on other sites keep working and one of them becomes their original, and the files of its own folder that other sites still use are kept.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'users':
				return array(
					'users' => array(
						'title' => __( 'Users', 'apg-multisite-suite' ),
						'items' => array(
							__( 'On a network every account is shared, but each site has its own members. This module spreads the membership between linked sites.', 'apg-multisite-suite' ),
							__( 'Role on the linked sites', 'apg-multisite-suite' ) => __( 'the same role the user has on the site they joined, or a fixed role for everyone.', 'apg-multisite-suite' ),
							__( 'Role on each site', 'apg-multisite-suite' ) => __( 'the role users get on a site when they arrive from a linked one, whatever they had there; for example, Customer on the stores. Sites left As set above follow the general setting.', 'apg-multisite-suite' ),
							__( 'Roles left out', 'apg-multisite-suite' ) => __( 'users with these roles do not spread. Administrator is left out by default. Super admins never spread, and a role that does not exist on the target site becomes its default role.', 'apg-multisite-suite' ),
						) + $relationships + array(
							__( 'Roles that manage the site', 'apg-multisite-suite' ) => __( 'roles able to manage options, plugins or users (like Administrator) only travel when a super administrator makes the change, so the administrator of one site never becomes one of the others.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'content':
				return array(
					'content'  => array(
						'title' => __( 'Content', 'apg-multisite-suite' ),
						'items' => array(
							__( 'Each linked site is one language. Every post, page, product or term can be linked with its translations from the Translations box of the editor and the languages column of the lists.', 'apg-multisite-suite' ),
							__( 'Translations', 'apg-multisite-suite' ) => __( 'the box of the editor of every content type chosen in Content types: every language with its translation, to edit it, view it or Unlink it. Without one, Duplicate to translate, or Link to the content found with Search existing content; Duplicate to every language creates at once the translations that are missing.', 'apg-multisite-suite' ),
							__( 'Content types', 'apg-multisite-suite' ) => __( 'every type that can be edited, from WordPress, the theme or any plugin, also those that are not seen on the website, such as the layouts and layout sections of Avada; only orders, refunds, subscriptions and other records are left out. Their categories, tags and other public taxonomies are linked too. An Avada layout is cloned with its sections and conditions pointing to their translations, and a section without one is cloned with it. Elementor pages and Elementor Pro templates keep their images, embedded templates and conditions pointing to those of the target site. The synced patterns and navigation menus a content shows are cloned with it when they have no translation yet, with the links of the menus pointing to the translated pages; the images, files, galleries, relationships, posts and terms of the fields of Advanced Custom Fields, also inside repeaters and flexible contents, point to those of the target site.', 'apg-multisite-suite' ),
							__( 'Page builders', 'apg-multisite-suite' ) => __( 'the pages of Gutenberg (with the blocks of Kadence, Spectra, GenerateBlocks, Stackable, Essential Blocks, Otter or Greenshift), Elementor, Avada, Bricks, WPBakery (and the themes built on it, such as Impreza, Total, Salient or Bridge), Beaver Builder, Divi 4 and 5, Breakdance, Oxygen, Cornerstone, Enfold, Flatsome, BeTheme, Thrive Architect, SeedProd, Brizy and SiteOrigin keep, in their duplicates, their images and the templates and global elements they use pointing to those of the target site, and their own caches are built again there. Machine translation translates their texts without touching their structure.', 'apg-multisite-suite' ),
							__( 'Status of the duplicates', 'apg-multisite-suite' ) => __( 'Draft, or The same status as the original; a user who may not publish on the target site gets it pending review. Content that is not visited on its own (Avada layouts and layout sections, forms, patterns…) always keeps the status of the original, so a published section is born published.', 'apg-multisite-suite' ),
							__( 'Default language (x-default)', 'apg-multisite-suite' ) => __( 'the site whose page search engines show to visitors whose language has no site. With None, there is no x-default tag.', 'apg-multisite-suite' ),
							__( 'Add hreflang tags', 'apg-multisite-suite' ) => __( 'tells search engines which page is the translation of which, with x-default for visitors whose language has no site, in the head of every page and in the XML sitemaps of WordPress, Rank Math and Yoast SEO. Duplicates never keep the canonical address that an SEO plugin gave the original.', 'apg-multisite-suite' ),
							__( 'Add the canonical address', 'apg-multisite-suite' ) => __( 'the home page and the archives get their canonical address, in their own language, when no known SEO plugin prints it. Uncheck it if your theme or another plugin already prints one.', 'apg-multisite-suite' ),
							__( 'Browser language redirect', 'apg-multisite-suite' ) => __( 'on their first visit to the home page, visitors go to the site in the language of their browser. It works with page caching and search engines are never redirected.', 'apg-multisite-suite' ),
							__( 'Needs an update', 'apg-multisite-suite' ) => __( 'a translation is marked like this when its original changes after it was translated, in the Translations box and in the languages column of the lists. The notice goes away when the translation is updated, or with No changes needed when the change of the original does not affect it.', 'apg-multisite-suite' ),
							__( 'Tools → Translations', 'apg-multisite-suite' ) => __( 'on every site with languages, how much of its content is translated into each one: not translated, translation not published, original changed and up to date. The content can be filtered by type, language and status.', 'apg-multisite-suite' ),
							__( 'Terms', 'apg-multisite-suite' ) => __( 'in the editor of a category, tag or other term, duplicate it to translate it, or link and unlink an existing term of another site.', 'apg-multisite-suite' ),
						) + $relationships,
					),
					'machine'  => array(
						'title' => __( 'Machine translation', 'apg-multisite-suite' ),
						'items' => array(
							0 => __( 'Translates the content duplicated to another language with the AI connectors of WordPress. The translation is done in the background and saved as the content of each site, with the status of the duplicates.', 'apg-multisite-suite' ),
							__( 'Providers', 'apg-multisite-suite' ) => __( 'the AI connectors of WordPress 7.0, with the services set up in them.', 'apg-multisite-suite' ),
							__( 'Can do', 'apg-multisite-suite' ) => __( 'under each provider, what it handles besides the text: formality, glossary and the context of the website; Get a key, when the provider has one, opens the page to get it.', 'apg-multisite-suite' ),
							__( 'Machine translation', 'apg-multisite-suite' ) => __( 'adds Duplicate and translate, and Duplicate and translate into every language, to the Translations box.', 'apg-multisite-suite' ),
							__( 'Default provider', 'apg-multisite-suite' ) => __( 'translates into every language that has no provider of its own in Languages. Only the providers set up can translate.', 'apg-multisite-suite' ),
							__( 'About the website', 'apg-multisite-suite' ) => __( 'a sentence or two about the website and its tone, sent to the language models as context.', 'apg-multisite-suite' ),
							__( 'Languages', 'apg-multisite-suite' ) => __( 'the Provider of each language (The default one, unless you choose another), its Formality and its Glossary: «term = translation», or just the term to keep it as it is.', 'apg-multisite-suite' ),
							__( 'What is translated', 'apg-multisite-suite' ) => __( 'the title, the slug, the excerpt and the content, the texts of the page builders, the SEO fields of Yoast SEO, Rank Math, SEOPress and All in One SEO, the custom fields chosen in Custom fields, the attributes of WooCommerce, and the terms and the images of the content that came with it. Shortcodes, scripts, styles and code are never sent.', 'apg-multisite-suite' ),
							__( 'Where', 'apg-multisite-suite' ) => __( 'Duplicate and translate, and Translate again by machine, in the Translations box, and wp apg-multisite translations translate.', 'apg-multisite-suite' ),
							__( 'Monthly limit of characters', 'apg-multisite-suite' ) => __( '0 means no limit; when it is reached, the queue stops until the next month, and what was sent this month is shown under it. The characters are counted as the providers bill them, the text without its HTML. Every paragraph translated is kept, so it is never paid twice and an update only sends what changed.', 'apg-multisite-suite' ),
							__( 'Queue', 'apg-multisite-suite' ) => __( 'when the provider asks to wait or does not answer, the translation is tried again later, each time a bit later, and the other translations into the same language wait with it; after 6 attempts, or with a wrong key or an account without characters, it stops and is written in the Activity tab, where it can be retried.', 'apg-multisite-suite' ),
						),
					),
					'fields'   => array(
						'title' => __( 'Custom fields', 'apg-multisite-suite' ),
						'items' => array(
							__( 'Never copy', 'apg-multisite-suite' ) => __( 'custom fields left out when content is duplicated or copied to another site. A name ending with * covers every field that starts with it.', 'apg-multisite-suite' ),
							__( 'Translate by machine', 'apg-multisite-suite' ) => __( 'custom fields with text that machine translation translates, besides those it already knows.', 'apg-multisite-suite' ),
						),
					),
					'switcher' => array(
						'title' => __( 'Languages and switcher', 'apg-multisite-suite' ),
						'items' => array(
							__( 'Languages', 'apg-multisite-suite' ) => __( 'the Language, hreflang code, Name in the switcher, Flag (or a Custom flag URL) and Order of every site. By default everything comes from the language of each site; give each site its own hreflang code when two sites share a language for different countries.', 'apg-multisite-suite' ),
							__( 'Add it to the menus', 'apg-multisite-suite' ) => __( 'the menu locations of the themes that get the switcher at the end.', 'apg-multisite-suite' ),
							__( 'Style in the menus', 'apg-multisite-suite' ) => __( 'Current language with a submenu of the others, or Every language as a menu item.', 'apg-multisite-suite' ),
							__( 'What each language shows', 'apg-multisite-suite' ) => __( 'its flag, its native name, its name in the current language (with the intl extension of PHP), its code, or several of them. Include the current language when every language is a menu item adds it to the list.', 'apg-multisite-suite' ),
							__( 'At the end of every page', 'apg-multisite-suite' ) => __( 'the switcher in the footer of the website, as a Dropdown, a Horizontal list, a Vertical list or Flags only; Do not show it leaves it out.', 'apg-multisite-suite' ),
							__( 'Style of the shortcode and the function', 'apg-multisite-suite' ) => __( 'the style of the shortcode without a style of its own and of the function. The block and the widget choose theirs: dropdown, horizontal list, vertical list or flags only.', 'apg-multisite-suite' ),
							__( 'Colours', 'apg-multisite-suite' ) => __( 'empty, the switcher takes the colours of the menu it is in, also in its submenu. Text, Text on hover, Background and Background on hover of the Current language and of the Other languages and submenu change them.', 'apg-multisite-suite' ),
							__( 'Preview', 'apg-multisite-suite' ) => __( 'the switcher with the settings above, changing as you change them; the last language plays an untranslated page.', 'apg-multisite-suite' ),
							__( 'My Sites', 'apg-multisite-suite' ) => __( 'in the toolbar, every site shows the flag of its language after its name, the one chosen above, and the Network Admin menu has a direct link to the plugin.', 'apg-multisite-suite' ),
							__( 'Languages without translation', 'apg-multisite-suite' ) => __( 'when a page has no translation, Link to the home page of that language, or Hide them.', 'apg-multisite-suite' ),
							__( 'Anywhere else', 'apg-multisite-suite' ) => __( 'the Language switcher block and widget, the <code>[apg_multisite_language_switcher]</code> shortcode or the <code>apg_multisite_language_switcher()</code> function, each code with its Copy button.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'products':
				return array(
					'products' => array(
						'title' => __( 'WooCommerce', 'apg-multisite-suite' ),
						'items' => array(
							0 => __( 'Linked products are the same product in different stores. They are linked when you duplicate them from the Translations box of the product editor, with the Content module switched on. Only simple products are duplicated, without their global attributes.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'settings':
				return array(
					'settings' => array(
						'title' => __( 'Settings copy', 'apg-multisite-suite' ),
						'items' => array(
							0 => __( 'Overwrites the menus and widgets of the target sites with those of the source site. Menu items point to the linked translation of each target site.', 'apg-multisite-suite' ),
							__( 'What to copy', 'apg-multisite-suite' ) => __( 'menus and their locations, and widgets.', 'apg-multisite-suite' ),
							__( 'Simulation', 'apg-multisite-suite' ) => __( 'ticked, Copy settings only lists in the Activity tab, for each target site, the menus that would be replaced and the widgets that would change, without changing anything.', 'apg-multisite-suite' ),
							__( 'Undo a copy', 'apg-multisite-suite' ) => __( 'the last five copies keep what the target sites had before (menus with their locations and widgets): the Undo button of a copy gives it back to them.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'staging':
				return array(
					'staging'          => array(
						'title' => __( 'Test environments', 'apg-multisite-suite' ),
						'items' => array(
							0 => __( 'A test environment is a copy of a site of the network, hidden from visitors and search engines, where changes are tried before making them in production.', 'apg-multisite-suite' ),
							__( 'New test environment', 'apg-multisite-suite' ) => __( 'choose the site in Copy of and press Create the test environment: the copy is a new hidden site, with the users and roles of production.', 'apg-multisite-suite' ),
							__( 'Personal data', 'apg-multisite-suite' ) => __( 'only with APG Backup Suite active: anonymizes the customers, orders and comments of the copy.', 'apg-multisite-suite' ),
							__( 'Temporary link', 'apg-multisite-suite' ) => __( 'shown in a notice with its Copy button, it opens the test environment for 7 days to anyone who has it, without an account: for a client or a tester.', 'apg-multisite-suite' ),
							__( 'Reset and Delete', 'apg-multisite-suite' ) => __( 'Reset makes the test environment again from production as it is now; Delete removes it. Production is never touched; what was done in the test environment is lost.', 'apg-multisite-suite' ),
							__( 'WP-CLI', 'apg-multisite-suite' ) => __( '<code>wp apg-multisite staging</code> with list, create, status, link, reset and delete.', 'apg-multisite-suite' ),
						),
					),
					'staging_settings' => array(
						'title' => __( 'Protection of the test environments', 'apg-multisite-suite' ),
						'items' => array(
							__( 'A test environment is a copy of a live site: these settings keep it out of sight and stop it from reaching your customers or other services.', 'apg-multisite-suite' ),
							__( 'Who can enter', 'apg-multisite-suite' ) => __( 'only logged-in users with the roles chosen, also through the REST API and the feeds; the rest get the login screen.', 'apg-multisite-suite' ),
							__( 'Emails', 'apg-multisite-suite' ) => __( 'Block every email, Send every email to one address (the Address for every email, with the real recipients in the subject) or Only send to the addresses and domains allowed (the Allowed recipients, one address or domain per line). Blocked emails are recorded in the Activity tab, without their recipients or content.', 'apg-multisite-suite' ),
							__( 'Allowed external services', 'apg-multisite-suite' ) => __( 'a test environment only reaches itself, WordPress.org (so updates can be tried), artprojectgroup.es, artprojectgroup.com, GitLab and GitHub, and the hosts of this list; payment gateways only work offline, webhooks are not delivered and only the scheduled tasks of WordPress run.', 'apg-multisite-suite' ),
						),
					),
				);

			case 'cloner':
				return array(
					'cloner' => array(
						'title' => __( 'Site cloning', 'apg-multisite-suite' ),
						'items' => array(
							__( 'Clone a site', 'apg-multisite-suite' ) => __( 'copies a site into a new one (inside the network or on its own domain, like example.es), all of it or part of it: content types, posts of a range of dates, tables, users, files and relationships. Pending scheduled actions, sessions, held stock, saved cards and API keys are not copied: the clone starts without them.', 'apg-multisite-suite' ),
							__( 'Uploaded files', 'apg-multisite-suite' ) => __( 'when the Media module shares the files, the target site can share them with the source site (the shared files are not duplicated, only those the source site keeps in its own folder, and its media items are copies of the originals) or get its own copy of them in its own folder, like a standard clone, with independent media. Without shared files, the target site always gets its own copy.', 'apg-multisite-suite' ),
							__( 'Content', 'apg-multisite-suite' ) => __( 'All the content, Only the content types chosen below (in Content types) or No content: only settings, theme and plugin data. Only the blog posts published between filters the posts by date; empty, every post is copied.', 'apg-multisite-suite' ),
							__( 'Tables to copy', 'apg-multisite-suite' ) => __( 'the options table is always copied. Tables left out keep what the target site had, or the WordPress defaults on a new site.', 'apg-multisite-suite' ),
							__( 'Other replacements', 'apg-multisite-suite' ) => __( 'in Clone a site (Replacements in Search and replace), each replacement is a pair of fields: the text searched and the text that replaces it. Add another replacement adds a row, up to 50, and they are applied in order. The clone applies them on top of the addresses.', 'apg-multisite-suite' ),
							__( 'Options', 'apg-multisite-suite' ) => __( 'Copy the users of the source site, with their roles, and Give the target site the same relationships as the source site in every module.', 'apg-multisite-suite' ),
							__( 'Its own domain', 'apg-multisite-suite' ) => __( 'the Domain of the new site must already point to the server and have its SSL certificate; WordPress serves it as one more site, without a domain mapping plugin.', 'apg-multisite-suite' ),
							__( 'Before starting', 'apg-multisite-suite' ) => __( 'a plan shows what is going to be copied, how much it takes and whether there is room for it. The clone runs on the server: the window can be closed and the job goes on.', 'apg-multisite-suite' ),
							__( 'Make it a test environment', 'apg-multisite-suite' ) => __( 'the clone sends no emails, takes no online payments, delivers no webhooks, runs no scheduled tasks of plugins (scheduled posts are still published) and is hidden from search engines, until the mark is removed from its dashboard, which also makes it visible to search engines.', 'apg-multisite-suite' ),
							__( 'Search engines', 'apg-multisite-suite' ) => __( 'a clone into a new site is hidden from search engines, so its content is not indexed twice, until it is made visible from the notice of its dashboard or from Settings, Reading.', 'apg-multisite-suite' ),
							__( 'Jobs', 'apg-multisite-suite' ) => __( 'every clone and search and replace, with its progress and the actions of its row: Pause, Resume, Cancel, Undo, Delete the backup (after it, the job cannot be undone), Delete the new site of a clone that failed or was cancelled, and Download the log. The list filters by status and searches by site, address or job; the bulk action Delete and the Delete finished button delete jobs with their backup, never one that is working or paused.', 'apg-multisite-suite' ),
							__( 'Search and replace', 'apg-multisite-suite' ) => __( 'replaces texts in every table of a site, serialised data included. Run it as a simulation first. The address, the active plugins and the roles of the site are never changed, and every changed table is kept to undo it from the job list.', 'apg-multisite-suite' ),
						),
					),
				);
		}

		if ( 'packages' === $tab ) {
			return array(
				'packages' => array(
					'title' => __( 'Export and import sites', 'apg-multisite-suite' ),
					'items' => array(
						0 => __( 'Moves a site between installations: a single website to another one or into a network, or a site out of a network.', 'apg-multisite-suite' ),
						__( 'Export', 'apg-multisite-suite' ) => __( 'Make the package makes a package (a .tar file) with the tables, the users and the uploaded files of the chosen Site. They are kept in wp-content/apg-multisite-paquetes, closed to the web.', 'apg-multisite-suite' ),
						__( 'Files', 'apg-multisite-suite' ) => __( 'without Include the uploaded files, the package only carries the tables and the users.', 'apg-multisite-suite' ),
						__( 'After exporting', 'apg-multisite-suite' ) => __( 'leaves the exported sites in the network, archives them or deletes them, once the package is finished and checked; never the main site.', 'apg-multisite-suite' ),
						__( 'Packages on this server', 'apg-multisite-suite' ) => __( 'the packages made here, with Download and Delete, sorted by date, name or size. They are deleted by themselves after 7 days, and an unfinished one after a day.', 'apg-multisite-suite' ),
						__( 'Prepare the package', 'apg-multisite-suite' ) => __( 'uploads it in pieces (any size), reads it from a path of the server or downloads it from a link, and unpacks it aside: nothing of the website changes yet.', 'apg-multisite-suite' ),
						__( 'Where it goes', 'apg-multisite-suite' ) => __( 'on a network, the site of the package can be a new site (hidden from search engines until you decide) or replace an existing one, never the main site; Do not import leaves it out. Discard deletes what was unpacked.', 'apg-multisite-suite' ),
						__( 'Import', 'apg-multisite-suite' ) => __( 'no backup is made before replacing anything: make one first with your hosting or with a backup plugin. Users are merged by email: nobody already here is changed or deleted. Addresses change to those of the new place, serialized data included. Code files in the uploads (.php…) are never unpacked.', 'apg-multisite-suite' ),
					),
				),
			);
		}

		if ( 'network' === $tab ) {
			return array(
				'packages' => array(
					'title' => __( 'Export and import sites', 'apg-multisite-suite' ),
					'items' => array(
						0 => __( 'Moves a site between installations: a single website to another one or into a network, or a site out of a network.', 'apg-multisite-suite' ),
						__( 'Export', 'apg-multisite-suite' ) => __( 'Make the package makes a package (a .tar file) with the tables, the users and the uploaded files of the whole website. They are kept in wp-content/apg-multisite-paquetes, closed to the web.', 'apg-multisite-suite' ),
						__( 'Files', 'apg-multisite-suite' ) => __( 'without Include the uploaded files, the package only carries the tables and the users.', 'apg-multisite-suite' ),
						__( 'Packages on this server', 'apg-multisite-suite' ) => __( 'the packages made here, with Download and Delete, sorted by date, name or size. They are deleted by themselves after 7 days, and an unfinished one after a day.', 'apg-multisite-suite' ),
						__( 'Prepare the package', 'apg-multisite-suite' ) => __( 'uploads it in pieces (any size), reads it from a path of the server or downloads it from a link, and unpacks it aside: nothing of the website changes yet.', 'apg-multisite-suite' ),
						__( 'Where it goes', 'apg-multisite-suite' ) => __( 'choose Over this website for the site of the package that replaces this website; Do not import leaves the others out. Discard deletes what was unpacked.', 'apg-multisite-suite' ),
						__( 'Import', 'apg-multisite-suite' ) => __( 'no backup is made before replacing anything: make one first with your hosting or with a backup plugin. Users are merged by email: nobody already here is changed or deleted. Addresses change to those of the new place, serialized data included. Code files in the uploads (.php…) are never unpacked.', 'apg-multisite-suite' ),
					),
				),
				'network'  => array(
					'title' => __( 'Convert into a network', 'apg-multisite-suite' ),
					'items' => array(
						__( 'APG Multisite Suite works on a WordPress network: this screen turns this website into one, in one click, with every address as it is now.', 'apg-multisite-suite' ),
						__( 'Convert this website into a network', 'apg-multisite-suite' ) => __( 'the table of this section shows what the conversion needs: an address without a port, WordPress in the folder of the website, pretty permalinks, the line that loads WordPress in wp-config.php, permission to write wp-config.php and .htaccess, and Apache or LiteSpeed. On nginx your hosting has to add the rules of the network; on IIS the conversion is not available. Convert into a network stays disabled until what is marked is solved.', 'apg-multisite-suite' ),
						__( 'I have a recent backup of the files and the database of this website', 'apg-multisite-suite' ) => __( 'it has to be ticked: the conversion makes no backup of its own.', 'apg-multisite-suite' ),
						__( 'If it goes wrong', 'apg-multisite-suite' ) => __( 'if the website does not answer as a network, wp-config.php, .htaccess, the plugins and the permalinks are put back as they were, and the conversion can be tried again. When it goes well, WordPress asks you to log in again.', 'apg-multisite-suite' ),
					),
				),
			);
		}


		if ( 'activity' === $tab ) {
			return array(
				'activity' => array(
					'title' => __( 'Activity', 'apg-multisite-suite' ),
					'items' => array(
						0 => __( 'Everything the plugin did on other sites, kept 90 days: members added, clones, machine translations, checks.', 'apg-multisite-suite' ),
						__( 'Retry', 'apg-multisite-suite' ) => __( 'an operation that failed (a membership, a file of a clone, a machine translation) can be applied again, one by one with Retry or all at once with Retry the failed operations.', 'apg-multisite-suite' ),
						__( 'Filter', 'apg-multisite-suite' ) => __( 'shows only the entries of a module, a status or a site, as origin or target (All modules, All statuses, All sites). Download as CSV takes the same filters.', 'apg-multisite-suite' ),
						__( 'Download as CSV', 'apg-multisite-suite' ) => __( 'the rows of the current filter, to open them in a spreadsheet.', 'apg-multisite-suite' ),
						__( 'Download the support report', 'apg-multisite-suite' ) => __( 'versions, settings, jobs and the latest activity, to send to support. It has no names, emails or content.', 'apg-multisite-suite' ),
						__( 'Delete the log', 'apg-multisite-suite' ) => __( 'deletes every entry now. The entries older than 90 days are deleted by themselves every day.', 'apg-multisite-suite' ),
					),
				),
			);
		}

		return array(
			'general' => array(
				'title' => __( 'General', 'apg-multisite-suite' ),
				'items' => array(
					__( 'First steps', 'apg-multisite-suite' ) => __( 'what is still to do to set the plugin up, while something is missing.', 'apg-multisite-suite' ),
					__( 'Modules', 'apg-multisite-suite' ) => __( 'switch on the features you need, one by one or with Switch on every module and Switch off every module; each module gets its own tab.', 'apg-multisite-suite' ),
					__( 'Remove all data', 'apg-multisite-suite' ) => __( 'when the plugin is deleted, also delete the links between translations and between media items. Its settings, work tables, packages and log always go. Content, users and uploads are never deleted.', 'apg-multisite-suite' ),
					__( 'Network check', 'apg-multisite-suite' ) => __( 'what the plugin needs to work, checked every time: PHP and WordPress, tables, database locks, scheduled tasks, the shared uploads folder, the hreflang codes of the languages, failed operations and machine translation. It is in Tools → Site Health of the main site too.', 'apg-multisite-suite' ),
					__( 'Export and import the configuration', 'apg-multisite-suite' ) => __( 'Download the configuration saves it as a file, to set another network up the same way. Import the configuration replaces the settings of the plugin with those of a Configuration file; with Also the relationships between sites and their languages ticked, those relationships and languages are imported as well, only for the sites with the same ID.', 'apg-multisite-suite' ),
					__( 'WP-CLI', 'apg-multisite-suite' )  => __( 'wp apg-multisite check, clone, jobs, log, config, package, staging and translations (status, duplicate, link, translate by machine and its queue).', 'apg-multisite-suite' ),
				),
			),
		);
	}
}
