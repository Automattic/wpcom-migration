<?php
/**
 * Drives the admin menu inside Playground, one step per runPHP call.
 *
 * The blueprint defines WP_ADMIN before wp-load so the plugin registers its
 * admin hooks; the menu globals are then built by hand and inspected. Each
 * step throws on a failed expectation.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Manual_Page;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;

// WordPress's fatal handler would swallow the message into a generic error
// page; print it where run.sh shows the log instead.
set_exception_handler(
	function ( $exception ) {
		file_put_contents( 'php://stderr', get_class( $exception ) . ': ' . $exception->getMessage() . "\n" );
		exit( 1 );
	}
);

/**
 * Runs one menu step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_menu_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	// Firing admin_enqueue_scripts here, outside of a real admin page load,
	// needs get_current_screen() defined for core's own hooked callbacks.
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	wp_set_current_user( 1 );
	if ( ! current_user_can( 'manage_options' ) ) {
		throw new RuntimeException( 'User 1 cannot manage_options.' );
	}

	// runPHP is no page load; the activation redirect only fires on a GET.
	$_SERVER['REQUEST_METHOD'] = 'GET';

	if ( 'whitelabelled' === $step ) {
		// The brand option WPCOMInfo::getBrandInfo() reads. BlogVault can
		// set it, but it no longer hides any sidebar row.
		update_option( 'wpcombrand', array( 'hide_from_menu' => true ) );
	}

	if ( 'multisite-site-admin' === $step ) {
		// A site's own administrator, not a super admin.
		$admin    = get_user_by( 'login', 'site-admin' );
		$admin_id = $admin ? $admin->ID : wp_insert_user(
			array(
				'user_login' => 'site-admin',
				'user_pass'  => wp_generate_password(),
				'user_email' => 'site-admin@example.com',
				'role'       => 'administrator',
			)
		);
		if ( is_wp_error( $admin_id ) ) {
			throw new RuntimeException( $admin_id->get_error_message() );
		}
		wp_set_current_user( $admin_id );
		if ( is_super_admin() || ! current_user_can( 'manage_options' ) ) {
			throw new RuntimeException( 'The site admin should have manage_options and not be a super admin.' );
		}
	}

	if ( 'multisite-super-admin-no-role' === $step ) {
		// A super admin who isn't a member of the site.
		remove_user_from_blog( 1, get_current_blog_id() );
		wp_set_current_user( 1 );
		if ( is_user_member_of_blog( 1 ) || ! is_super_admin() ) {
			throw new RuntimeException( 'User 1 should be a super admin with no role on the site.' );
		}
	}

	$slugs = array();

	// These steps drive admin_menu themselves, with $pagenow and
	// $plugin_page set the way admin.php sets them; the shared fire below
	// would just be redone with the wrong globals.
	if ( ! in_array( $step, array( 'screens-reachable', 'old-screen-title' ), true ) ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own menu globals; this test builds them by hand.
		$GLOBALS['menu']              = array();
		$GLOBALS['submenu']           = array();
		$GLOBALS['_registered_pages'] = array();
		$GLOBALS['_parent_pages']     = array();
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

		do_action( wpcom_migration_e2e_menu_hook( $step ), '' );

		$slugs = wpcom_migration_e2e_menu_slugs();
	}

	switch ( $step ) {
		case 'sidebar':
			// Mirrors what admin-header.php does before the sidebar and the
			// WP 6.9+ command palette read $submenu: the by-hand screen only
			// clears its flyout rows on admin_enqueue_scripts.
			do_action( 'admin_enqueue_scripts', '' );

			if ( array( Settings_Page::PAGE_SLUG ) !== $slugs ) {
				throw new RuntimeException( 'Expected one sidebar row for the Reprint screen, got: ' . wp_json_encode( $slugs ) );
			}

			wpcom_migration_e2e_assert_flyout( 'The Reprint screen' );
			break;

		case 'screens-reachable':
			wpcom_migration_e2e_assert_screens_reachable( array( Settings_Page::PAGE_SLUG, Manual_Page::PAGE_SLUG, Key_Page::PAGE_SLUG, 'wpcom-migration' ) );
			break;

		case 'old-screen-still-reachable':
			$hook = get_plugin_page_hookname( 'wpcom-migration', '' );
			if ( 'toplevel_page_wpcom-migration' !== $hook ) {
				throw new RuntimeException( "The old screen's hook suffix changed: $hook" );
			}
			if ( ! isset( $GLOBALS['_registered_pages'][ $hook ] ) ) {
				throw new RuntimeException( 'The old screen is no longer a registered page; its URL would be refused.' );
			}
			if ( ! has_action( $hook ) ) {
				throw new RuntimeException( 'The old screen has no render callback; its URL would render nothing.' );
			}
			break;

		case 'manual-screen-registered':
			$hook = get_plugin_page_hookname( Manual_Page::PAGE_SLUG, Settings_Page::PAGE_SLUG );
			if ( ! isset( $GLOBALS['_registered_pages'][ $hook ] ) ) {
				throw new RuntimeException( "The by-hand screen is not a registered page: $hook" );
			}
			if ( ! has_action( $hook ) ) {
				throw new RuntimeException( "The by-hand screen has no render callback: $hook" );
			}

			$hook = get_plugin_page_hookname( Key_Page::PAGE_SLUG, Settings_Page::PAGE_SLUG );
			if ( ! isset( $GLOBALS['_registered_pages'][ $hook ] ) || ! has_action( $hook ) ) {
				throw new RuntimeException( "The migration key screen is not a rendering registered page: $hook" );
			}
			break;

		case 'whitelabelled':
			try {
				if ( array( Settings_Page::PAGE_SLUG ) !== $slugs ) {
					throw new RuntimeException( 'A brand with hide_from_menu should still leave the Reprint row, got: ' . wp_json_encode( $slugs ) );
				}
				wpcom_migration_e2e_assert_screens_reachable( array( Settings_Page::PAGE_SLUG, Manual_Page::PAGE_SLUG, Key_Page::PAGE_SLUG, 'wpcom-migration' ) );
			} finally {
				delete_option( 'wpcombrand' );
			}
			break;

		case 'old-screen-title':
			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			wpcom_migration_e2e_assert_title( 'wpcom-migration', $admin->bvinfo->getBrandName() );
			break;

		case 'settings-link':
			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$links = $admin->settingsLink( array(), 'wpcom-migration/wpcom_migration.php' );

			if ( 1 !== count( $links ) ) {
				throw new RuntimeException( 'Expected exactly one Settings link, got: ' . wp_json_encode( $links ) );
			}
			if ( false === strpos( $links[0], 'href="' . admin_url( 'admin.php?page=' . Settings_Page::PAGE_SLUG ) . '"' ) ) {
				throw new RuntimeException( 'The Settings link does not point at the Reprint screen: ' . $links[0] );
			}
			break;

		case 'activation-redirect':
			$captured = null;
			add_filter(
				'wp_redirect',
				function ( $location ) use ( &$captured ) {
					$captured = $location;

					// An empty location makes wp_redirect() return false
					// before it sends a header.
					return '';
				}
			);

			update_option( 'wpcomredirect', 'yes' );

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$admin->initHandler();

			if ( null === $captured ) {
				throw new RuntimeException( 'Activating did not redirect at all.' );
			}
			if ( admin_url( 'admin.php?page=' . Settings_Page::PAGE_SLUG ) !== $captured ) {
				throw new RuntimeException( 'The activation redirect does not land on the Reprint screen: ' . $captured );
			}
			break;

		case 'activation-redirect-waits-for-ajax':
		case 'activation-redirect-waits-for-post':
		case 'activation-redirect-waits-for-admin-post':
		case 'activation-redirect-waits-for-iframe':
			if ( 'activation-redirect-waits-for-ajax' === $step ) {
				add_filter( 'wp_doing_ajax', '__return_true' );
			} elseif ( 'activation-redirect-waits-for-post' === $step ) {
				$_SERVER['REQUEST_METHOD'] = 'POST';
			} elseif ( 'activation-redirect-waits-for-admin-post' === $step ) {
				$GLOBALS['pagenow'] = 'admin-post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-post.php sets it so.
			} else {
				define( 'IFRAME_REQUEST', true );
			}
			$captured = null;
			add_filter(
				'wp_redirect',
				function ( $location ) use ( &$captured ) {
					$captured = $location;
					return '';
				}
			);
			update_option( 'wpcomredirect', 'yes' );

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$admin->initHandler();

			if ( null !== $captured ) {
				throw new RuntimeException( 'A request that shows no screen should not redirect, got: ' . $captured );
			}
			if ( 'yes' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'A request that shows no screen should leave the redirect for the next page load.' );
			}
			update_option( 'wpcomredirect', 'no' );
			break;

		case 'activation-redirect-runs-early':
			$early = $GLOBALS['wp_filter']['admin_init']->callbacks[1] ?? array();
			$found = false;
			foreach ( $early as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WPCOMWPAdmin && 'initHandler' === $callback['function'][1] ) {
					$found = true;
				}
			}
			if ( ! $found ) {
				throw new RuntimeException( 'The activation redirect should run on admin_init at priority 1.' );
			}
			break;

		case 'activation-redirect-script-fallback':
			// The filter blocks the redirect, as a plugin's own filter might.
			add_filter( 'wp_redirect', '__return_empty_string' );
			update_option( 'wpcomredirect', 'yes' );

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$admin->initHandler();

			if ( 'yes' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'A blocked redirect should keep the flag until the page prints the script.' );
			}
			ob_start();
			do_action( 'admin_print_scripts' );
			$output = ob_get_clean();
			if ( false === strpos( $output, 'window.location.replace' ) || false === strpos( $output, 'page=' . Settings_Page::PAGE_SLUG ) ) {
				throw new RuntimeException( 'A blocked redirect should print a script to the Reprint screen, got: ' . $output );
			}
			if ( 'no' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'Printing the script should use up the flag.' );
			}
			break;

		case 'activation-redirect-skips-own-screen':
			// The WordPress.com connection return, already on the Reprint
			// screen with an argument a redirect would drop.
			$captured = null;
			add_filter(
				'wp_redirect',
				function ( $location ) use ( &$captured ) {
					$captured = $location;
					return '';
				}
			);
			update_option( 'wpcomredirect', 'yes' );
			$_GET['page']                              = Settings_Page::PAGE_SLUG;
			$_GET[ Connect_Page::CONNECTED_QUERY_ARG ] = '1';

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$admin->initHandler();

			if ( null !== $captured ) {
				throw new RuntimeException( 'Already on the migration screen, nothing should redirect, got: ' . $captured );
			}
			if ( false !== has_action( 'admin_print_scripts', array( $admin, 'printRedirectScript' ) ) ) {
				throw new RuntimeException( 'Already on the migration screen, no script should send the browser on.' );
			}
			if ( 'no' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'Reaching the migration screen should use up the flag.' );
			}
			break;

		case 'reactivation-redirect':
			// An account makes activate() take its already-configured branch,
			// which pings the app; answer every request locally.
			update_option( 'bvAccountsList', array( 'e2e-public-key' => array( 'wpcom-migration' => 1 ) ) );
			add_filter(
				'pre_http_request',
				function () {
					return array(
						'headers'  => array(),
						'body'     => '',
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies'  => array(),
					);
				}
			);
			$plugin = 'wpcom-migration/wpcom_migration.php';
			deactivate_plugins( $plugin, true );
			update_option( 'wpcomredirect', 'no' );
			$result = activate_plugin( $plugin );
			delete_option( 'bvAccountsList' );
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( 'Reactivating failed: ' . $result->get_error_message() );
			}
			if ( 'yes' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'Reactivating should ask for the redirect again.' );
			}
			update_option( 'wpcomredirect', 'no' );
			break;

		case 'bulk-activation-stays':
			$captured = null;
			add_filter(
				'wp_redirect',
				function ( $location ) use ( &$captured ) {
					$captured = $location;
					return '';
				}
			);
			update_option( 'wpcomredirect', 'yes' );
			$_GET['activate-multi'] = 'true';

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			$admin->initHandler();

			if ( null !== $captured ) {
				throw new RuntimeException( 'A bulk activation should stay on the plugin list, got: ' . $captured );
			}
			if ( 'no' !== get_option( 'wpcomredirect' ) ) {
				throw new RuntimeException( 'A bulk activation should use up the redirect.' );
			}
			break;

		case 'multisite-subsite':
			// On the shop, a super admin who administers it gets its Reprint
			// row, as on a single site, and the plugin's entry points lead to
			// the shop's own screen, not the main site's.
			if ( is_main_site() ) {
				throw new RuntimeException( 'This step should run on a site other than the main site.' );
			}
			do_action( 'admin_enqueue_scripts', '' );

			if ( array( Settings_Page::PAGE_SLUG ) !== $slugs ) {
				throw new RuntimeException( 'A super admin should get the Reprint row on a site of a network, got: ' . wp_json_encode( $slugs ) );
			}
			wpcom_migration_e2e_assert_flyout( 'On a site of a network, the Reprint screen' );

			$expected = get_admin_url( get_current_blog_id(), 'admin.php?page=' . Settings_Page::PAGE_SLUG );
			if ( Settings_Page::page_url( get_main_site_id() ) === $expected ) {
				throw new RuntimeException( "The shop's screen should have a URL of its own, got the main site's: " . $expected );
			}
			wpcom_migration_e2e_assert_entry_points( $expected, 'On a site of a network' );

			wpcom_migration_e2e_assert_title( Settings_Page::PAGE_SLUG, __( 'Migrate to WordPress.com', 'wpcom-migration' ) );
			wpcom_migration_e2e_assert_screens_reachable( array( Settings_Page::PAGE_SLUG, Manual_Page::PAGE_SLUG, Key_Page::PAGE_SLUG ) );
			break;

		case 'multisite-site-admin':
			// A site's own administrator can't migrate it, so gets no row.
			do_action( 'admin_enqueue_scripts', '' );
			if ( array() !== $slugs ) {
				throw new RuntimeException( 'A site admin on a network should have no plugin row, got: ' . wp_json_encode( $slugs ) );
			}
			break;

		case 'multisite-super-admin-no-role':
			// They can't migrate yet, but get the row: the screen tells them
			// to add themselves as an administrator.
			do_action( 'admin_enqueue_scripts', '' );
			$has_row = array( Settings_Page::PAGE_SLUG ) === $slugs;
			add_user_to_blog( get_current_blog_id(), 1, 'administrator' );
			if ( ! $has_row ) {
				throw new RuntimeException( 'A super admin with no role on the site should still get the Reprint row, got: ' . wp_json_encode( $slugs ) );
			}
			break;

		case 'multisite-network':
			// The network admin has no row: each site is migrated from its
			// own dashboard. The old screen stays reachable at its URL.
			if ( array() !== $slugs ) {
				throw new RuntimeException( 'The network admin should have no plugin row, got: ' . wp_json_encode( $slugs ) );
			}

			// The network admin has no Reprint screen of its own, so the
			// activation redirect leads to the main site's. It shows no
			// Settings link (the plugin hooks plugin_action_links only, not
			// network_admin_plugin_action_links); settingsLink() is checked
			// anyway as a second reading of migrationScreenUrl(). Here the
			// current site is the main site, so this guards against
			// regressions without telling the old code from the new:
			// multisite-subsite is the step that covers the change.
			if ( ! is_network_admin() ) {
				throw new RuntimeException( 'This step should run in the network admin.' );
			}
			wpcom_migration_e2e_assert_entry_points( Settings_Page::page_url( get_main_site_id() ), 'In the network admin' );

			$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );
			wpcom_migration_e2e_assert_title( 'wpcom-migration', $admin->bvinfo->getBrandName(), 'network_admin_menu' );
			wpcom_migration_e2e_assert_screens_reachable( array( 'wpcom-migration' ), 'network_admin_menu' );
			break;

		case 'stored-main-screen-deleted':
			// Earlier versions cached WordPress.com's answer in this option;
			// the first admin load after an update deletes it.
			update_option(
				'wpcom_migration_main_screen',
				array(
					'main_screen' => 'blogvault',
					'expires_at'  => time() + 300,
				),
				false
			);
			do_action( 'admin_init' );
			if ( false !== get_option( 'wpcom_migration_main_screen' ) ) {
				throw new RuntimeException( 'An admin load should delete the stored main screen answer.' );
			}
			break;

		default:
			throw new RuntimeException( 'Unknown menu step: ' . $step );
	}
}

/**
 * Asserts the plugins list's Settings link and the activation redirect both
 * lead to the given screen.
 *
 * Raises the activation flag the way activating does, network-wide on a
 * network, and catches the redirect before it is sent.
 *
 * @param string $expected The screen's URL.
 * @param string $label    Where this runs, for messages.
 * @throws RuntimeException When an entry point leads elsewhere.
 */
function wpcom_migration_e2e_assert_entry_points( $expected, $label ) {
	$admin = new WPCOMWPAdmin( new WPCOMWPSettings(), new WPCOMWPSiteInfo() );

	$links = $admin->settingsLink( array(), 'wpcom-migration/wpcom_migration.php' );
	if ( array( '<a href="' . $expected . '">' . __( 'Settings' ) . '</a>' ) !== $links ) { // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- Core's own string, as the plugin uses it.
		throw new RuntimeException( "$label the Settings link should lead to $expected, got: " . wp_json_encode( $links ) );
	}

	$captured = null;
	$capture  = function ( $location ) use ( &$captured ) {
		$captured = $location;

		// An empty location makes wp_redirect() return false before it
		// sends a header.
		return '';
	};
	add_filter( 'wp_redirect', $capture );
	update_site_option( 'wpcomredirect', 'yes' );
	try {
		$admin->initHandler();
	} finally {
		remove_filter( 'wp_redirect', $capture );
		remove_action( 'admin_print_scripts', array( $admin, 'printRedirectScript' ) );
		update_site_option( 'wpcomredirect', 'no' );
	}

	if ( $expected !== $captured ) {
		throw new RuntimeException( "$label activating should lead to $expected, got: " . wp_json_encode( $captured ) );
	}
}

/**
 * The slugs of every top-level row currently in the menu.
 *
 * @return array
 */
function wpcom_migration_e2e_menu_slugs() {
	$slugs = array();
	foreach ( (array) $GLOBALS['menu'] as $item ) {
		$slugs[] = $item[2];
	}
	sort( $slugs );

	return $slugs;
}

/**
 * Asserts the Reprint row's flyout: Connection, then Migration Key.
 *
 * @param string $label What is checked, for messages.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_assert_flyout( $label ) {
	$rows = array();
	foreach ( (array) ( $GLOBALS['submenu'][ Settings_Page::PAGE_SLUG ] ?? array() ) as $item ) {
		$rows[ $item[2] ] = $item[0];
	}

	$expected = array(
		Settings_Page::PAGE_SLUG => 'Connection',
		Key_Page::PAGE_SLUG      => 'Migration Key',
	);
	if ( $expected !== $rows ) {
		throw new RuntimeException( "$label should draw Connection and Migration Key, got: " . wp_json_encode( $rows ) );
	}
}

/**
 * Asserts each admin.php?page=<slug> would render: authorized and hooked,
 * as admin.php checks before it lets the request in.
 *
 * Drives admin_menu itself, once per slug, with $pagenow and $plugin_page
 * set the way admin.php sets them. This is the path the
 * 'manual-screen-registered' step doesn't cover, because that looks the
 * parent up by passing it in directly instead of letting core discover it
 * from $submenu the way admin.php does.
 *
 * @param array  $page_slugs Page slugs.
 * @param string $menu_hook  admin_menu, or network_admin_menu for the network admin.
 * @throws RuntimeException When a page would be refused or render nothing.
 */
function wpcom_migration_e2e_assert_screens_reachable( array $page_slugs, $menu_hook = 'admin_menu' ) {
	foreach ( $page_slugs as $slug ) {
		wpcom_migration_e2e_fire_admin_menu_for( $slug, $menu_hook );

		// wp-admin/includes/menu.php refuses with a 403 when this is false.
		if ( ! user_can_access_admin_page() ) {
			throw new RuntimeException( "admin.php?page=$slug would be refused with a 403." );
		}
		// admin.php renders the page through this hook.
		if ( ! get_plugin_page_hook( $slug, 'admin.php' ) ) {
			throw new RuntimeException( "admin.php?page=$slug has no render hook." );
		}
	}
}

/**
 * Asserts the <title> admin-header.php would print for admin.php?page=<slug>:
 * admin.php fires load-<hook> and then admin-header.php asks
 * get_admin_page_title().
 *
 * @param string $slug      Page slug.
 * @param string $expected  Expected title.
 * @param string $menu_hook admin_menu, or network_admin_menu for the network admin.
 * @throws RuntimeException When the title differs.
 */
function wpcom_migration_e2e_assert_title( $slug, $expected, $menu_hook = 'admin_menu' ) {
	wpcom_migration_e2e_fire_admin_menu_for( $slug, $menu_hook );

	$hook = get_plugin_page_hook( $slug, 'admin.php' );
	if ( ! $hook ) {
		throw new RuntimeException( "admin.php?page=$slug has no render hook." );
	}
	do_action( "load-{$hook}" ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's own dynamic hook.

	$title = get_admin_page_title();
	if ( $expected !== $title ) {
		throw new RuntimeException( "admin.php?page=$slug would have the title " . wp_json_encode( $title ) . ', expected ' . wp_json_encode( $expected ) . '.' );
	}
}

/**
 * Resets core's menu globals and fires the menu hook as admin.php does for
 * admin.php?page=<slug>.
 *
 * @param string $slug      Page slug.
 * @param string $menu_hook admin_menu, or network_admin_menu for the network admin.
 */
function wpcom_migration_e2e_fire_admin_menu_for( $slug, $menu_hook = 'admin_menu' ) {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's own globals; this test sets them the way admin.php does.
	$GLOBALS['pagenow']            = 'admin.php';
	$GLOBALS['plugin_page']        = $slug;
	$GLOBALS['parent_file']        = null;
	$GLOBALS['title']              = null;
	$GLOBALS['menu']               = array();
	$GLOBALS['submenu']            = array();
	$GLOBALS['_registered_pages']  = array();
	$GLOBALS['_parent_pages']      = array();
	$GLOBALS['_wp_menu_nopriv']    = array();
	$GLOBALS['_wp_submenu_nopriv'] = array();
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

	do_action( $menu_hook, '' );
}

/**
 * The menu hook a step's admin screen fires.
 *
 * @param string $step Step name.
 * @return string
 */
function wpcom_migration_e2e_menu_hook( $step ) {
	return 'multisite-network' === $step ? 'network_admin_menu' : 'admin_menu';
}
