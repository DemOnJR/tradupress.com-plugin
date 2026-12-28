<?php
/**
 * Uninstall: translations and settings stay in the database, so that nobody loses their work by
 * deleting the plugin, for example to install it anew. Nothing is left behind when the site owner
 * asked for that in the settings, or when nothing has been translated yet.
 * The page cache and the scheduled tasks are removed in every case. On a network, every site
 * is cleaned; on a network of more than 10,000 sites (wp_is_large_network(), the limit
 * WordPress sets for work on all sites in one request) only the current site is.
 *
 * @package Tradu
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete a folder of the plugin's own data files with everything in it.
 *
 * @param string $dir Folder inside the uploads folder.
 */
function tradupress_uninstall_remove_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	try {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- an empty folder the plugin created with PHP while serving pages.
				@rmdir( $file->getPathname() );
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
	} catch ( Exception $e ) {
		return;
	}
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- see above.
	@rmdir( $dir );
}

/**
 * Versions before 0.1.4 kept the page cache in the "cache/tradupress" folder of the content
 * directory. Remove it if an update left it there.
 */
function tradupress_uninstall_legacy_cache() {
	global $wp_filesystem;
	if ( ! $wp_filesystem ) {
		// Not set up by the caller (WP-CLI, for example). When WordPress deletes the plugin from
		// the Plugins screen it is already connected, and is used as it is.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! WP_Filesystem() ) {
			return;
		}
	}
	if ( ! is_object( $wp_filesystem ) ) {
		return;
	}
	$content = $wp_filesystem->wp_content_dir();
	if ( $content && $wp_filesystem->is_dir( $content . 'cache/tradupress' ) ) {
		$wp_filesystem->delete( $content . 'cache/tradupress', true );
	}
}

/**
 * Is there work on this site that must not get lost: a translation, or an entry in the glossary?
 * When the database answers with an error (a damaged table), there may be.
 */
function tradupress_uninstall_has_work() {
	global $wpdb;
	if ( get_option( 'tradupress_glossary' ) ) {
		return true;
	}
	$table = $wpdb->prefix . 'tradupress_translations';
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for the plugin's own table.
	if ( $found ) {
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own table.
	}
	return $found || $wpdb->last_error;
}

/**
 * Remove what the plugin stored for the current site.
 */
function tradupress_uninstall_site() {
	global $wpdb;

	// Removed in every case: scheduled tasks, and the page cache (the plugin's folder in the
	// uploads folder of this site), which is rebuilt from the translations when needed.
	wp_clear_scheduled_hook( 'tradupress_cron' );
	wp_clear_scheduled_hook( 'tradupress_daily' );
	wp_clear_scheduled_hook( 'tradupress_kick' );
	wp_clear_scheduled_hook( 'tradupress_clear_everything' );
	wp_unschedule_hook( 'tradupress_clear_pages' );
	delete_option( 'tradupress_caches_cleared' );
	$uploads = wp_upload_dir( null, false );
	if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
		tradupress_uninstall_remove_dir( trailingslashit( $uploads['basedir'] ) . 'tradu' );
	}
	delete_option( 'tradupress_cache_n' );

	$settings = get_option( 'tradupress_settings', array() );
	if ( ( ! is_array( $settings ) || empty( $settings['delete_data'] ) ) && tradupress_uninstall_has_work() ) {
		return;
	}

	foreach ( array( 'strings', 'translations', 'history', 'usage', 'pages', 'slugs', 'queue', 'ledger' ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'tradupress_' . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own tables.
	}
	foreach ( array( 'tradupress_settings', 'tradupress_db_version', 'tradupress_db_error', 'tradupress_upgrade_lock', 'tradupress_queue_lock', 'tradupress_gen', 'tradupress_log', 'tradupress_glossary', 'tradupress_rate', 'tradupress_roles_v', 'tradupress_budget_hit', 'tradupress_flush_rewrite', 'tradupress_data_version', 'tradupress_cache_n', 'tradupress_queue_last_run', 'tradupress_cloud_speed', 'tradupress_pacing', 'tradupress_site_job', 'tradupress_site_job_token', 'tradupress_site_job_tick', 'tradupress_worker_token', 'tradupress_cloud_languages', 'tradupress_migrated', 'widget_tradupress_switcher' ) as $option ) {
		delete_option( $option );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall removes the plugin's own transients.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_tradupress_' ) . '%', $wpdb->esc_like( '_transient_timeout_tradupress_' ) . '%' ) );
	foreach ( array( '_tradupress_exclude', '_tradupress_lang', '_tradupress_main_ids', '_tradupress_cov', '_tradupress_later' ) as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall removes the plugin's own post meta (one key per language).
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $wpdb->esc_like( '_tradupress_media_' ) . '%' ) );
	foreach ( array( 'tradupress_langs', 'tradupress_lang', 'tradupress_start_dismissed' ) as $meta_key ) {
		// User options of this site, and the plain user meta that versions before 0.1.4 used.
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $meta_key, '', true );
		delete_metadata( 'user', 0, $meta_key, '', true );
	}
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wc_orders_meta' ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- looks for WooCommerce's order meta table.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall removes the plugin's own order meta (WooCommerce HPOS table).
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->prefix . 'wc_orders_meta', '_tradupress_lang' ) );
	}

	// Users of this site who were given the Translator role lose it with the role itself, so
	// their capabilities no longer name a role that does not exist.
	foreach ( get_users(
		array(
			'role'   => 'tradupress_translator',
			'fields' => 'all',
		)
	) as $tradupress_user ) {
		$tradupress_user->remove_role( 'tradupress_translator' );
	}
	remove_role( 'tradupress_translator' );
	foreach ( array( 'administrator', 'editor' ) as $role_name ) {
		$role = get_role( $role_name );
		if ( $role ) {
			$role->remove_cap( 'tradupress_translate' );
		}
	}
}

if ( is_multisite() && ! wp_is_large_network() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $tradupress_site_id ) {
		switch_to_blog( $tradupress_site_id );
		tradupress_uninstall_site();
		restore_current_blog();
	}
} else {
	tradupress_uninstall_site();
}
tradupress_uninstall_legacy_cache();
