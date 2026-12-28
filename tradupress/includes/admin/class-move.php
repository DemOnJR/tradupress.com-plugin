<?php
/**
 * "Move from WPML / Polylang / TranslatePress": what the other plugin has, one button to bring it
 * over, and afterwards what came and what to do next.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Move {

	/** The cards at the top of the Import / Export screen, one for each plugin that still has something to bring over or to finish. */
	public static function cards() {
		$reports = TraduPress_Migrate::reports();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which result to show; nothing is changed.
		$new = isset( $_GET['moved'] ) ? sanitize_key( $_GET['moved'] ) : '';
		foreach ( TraduPress_Migrate::available() as $from => $plugin ) {
			$mine = isset( $reports[ $from ] );
			if ( $mine && $new !== $from && self::is_finished( $from, $reports[ $from ] ) ) {
				continue;
			}
			echo '<section class="tdp-move" id="tdp-move-' . esc_attr( $from ) . '" aria-labelledby="tdp-move-h-' . esc_attr( $from ) . '">';
			if ( $mine ) {
				self::result( $from, $plugin, $reports[ $from ] );
			} else {
				self::offer( $from, $plugin );
			}
			echo '</section>';
		}
	}

	/** A plugin whose move is complete needs no more than a line. */
	public static function finished() {
		$reports = TraduPress_Migrate::reports();
		foreach ( TraduPress_Migrate::available() as $from => $plugin ) {
			if ( isset( $reports[ $from ] ) && self::is_finished( $from, $reports[ $from ] ) ) {
				/* translators: %s: plugin name */
				echo '<div class="card"><h2>' . esc_html( sprintf( __( 'Moved from %s', 'tradu' ), $plugin ) ) . '</h2><p>' . esc_html__( 'Its translations are in Tradu. Nothing is left to do.', 'tradu' ) . '</p>';
				self::form( $from, __( 'Import again', 'tradu' ), 'button' );
				echo '</div>';
			}
		}
	}

	/** Are the languages on, the other plugin off, and its old copies hidden? */
	private static function is_finished( $from, array $report ) {
		return ! self::switched_off( $report ) && ! TraduPress_Migrate::is_active( $from ) && ! TraduPress_Migrate::copies( $from, 1 );
	}

	/** One line on the setup page that leads to the import. */
	public static function hint() {
		$found = TraduPress_Migrate::available();
		if ( ! $found ) {
			return;
		}
		$names = implode( ', ', $found );
		$from  = key( $found );
		echo '<div class="tdp-move-hint"><p><strong>' . esc_html( sprintf( /* translators: %s: plugin name */ __( 'You have translations from %s', 'tradu' ), $names ) ) . '</strong><br>' . esc_html__( 'Bring them over first, so that nothing has to be translated twice.', 'tradu' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( $from ) ) . '">' . esc_html__( 'See what is there', 'tradu' ) . '</a></p></div>';
	}

	public static function url( $from = '' ) {
		return admin_url( 'admin.php?page=tradupress-io' ) . ( $from ? '#tdp-move-' . $from : '' );
	}

	private static function head( $from, $text ) {
		echo '<h2 id="tdp-move-h-' . esc_attr( $from ) . '">' . esc_html( $text ) . '</h2>';
	}

	private static function offer( $from, $plugin ) {
		$p = TraduPress_Migrate::preview( $from );
		/* translators: %s: plugin name */
		self::head( $from, sprintf( __( 'Move from %s to Tradu', 'tradu' ), $plugin ) );
		if ( ! $p['right_default'] ) {
			echo '<p>' . esc_html( TraduPress_Migrate::default_text( $plugin, $p['default'] ) ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=tradupress-settings&tab=languages' ) ) . '">' . esc_html__( 'Open the language settings', 'tradu' ) . '</a></p>';
			return;
		}
		if ( ! $p['langs'] ) {
			/* translators: %s: plugin name */
			echo '<p>' . esc_html( sprintf( __( '%s has been used on this site, but it has no translations.', 'tradu' ), $plugin ) ) . '</p>';
			return;
		}
		/* translators: %s: plugin name */
		echo '<p>' . esc_html( sprintf( __( 'This is what %s has on this site:', 'tradu' ), $plugin ) ) . '</p>';
		self::table( $p['langs'] );
		if ( $p['unknown'] ) {
			/* translators: %s: list of language codes */
			echo '<p class="description">' . esc_html( sprintf( __( 'Left out, because Tradu has no separate language for it: %s', 'tradu' ), implode( ', ', $p['unknown'] ) ) ) . '</p>';
		}
		/* translators: %s: plugin name */
		self::form( $from, sprintf( __( 'Import from %s', 'tradu' ), $plugin ), 'button button-primary button-hero' );
		/* translators: %s: plugin name */
		echo '<p class="description">' . esc_html( sprintf( __( 'Nothing in %s is changed, and nothing you translated in Tradu is replaced.', 'tradu' ), $plugin ) ) . '</p>';
	}

	/** Numbers per language; a column only when there is something in it. */
	private static function table( array $langs ) {
		$cols = array_filter(
			array(
				'posts' => __( 'Pages and posts', 'tradu' ),
				'terms' => __( 'Categories and tags', 'tradu' ),
				'texts' => __( 'Texts', 'tradu' ),
				'slugs' => __( 'Addresses', 'tradu' ),
			),
			static function ( $k ) use ( $langs ) {
				return array_sum( wp_list_pluck( $langs, $k ) ) > 0;
			},
			ARRAY_FILTER_USE_KEY
		);
		echo '<table class="tdp-move-table"><thead><tr><th scope="col">' . esc_html__( 'Language', 'tradu' ) . '</th>';
		foreach ( $cols as $c ) {
			echo '<th scope="col">' . esc_html( $c ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $langs as $lang => $n ) {
			echo '<tr><th scope="row">' . esc_html( TraduPress_Languages::name( $lang ) ) . '</th>';
			foreach ( array_keys( $cols ) as $k ) {
				echo '<td>' . esc_html( number_format_i18n( $n[ $k ] ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function result( $from, $plugin, array $r ) {
		$on    = tradupress()->settings->extra_langs();
		$off   = self::switched_off( $r );
		$texts = array_sum( wp_list_pluck( $r['langs'], 'texts' ) );
		if ( $texts || array_sum( wp_list_pluck( $r['langs'], 'slugs' ) ) ) {
			/* translators: %s: plugin name */
			self::head( $from, sprintf( __( 'Your translations from %s are in Tradu', 'tradu' ), $plugin ) );
			self::table( $r['langs'] );
		} else {
			/* translators: %s: plugin name */
			self::head( $from, sprintf( __( 'Nothing new in %s: Tradu already has it all', 'tradu' ), $plugin ) );
		}
		if ( $r['kept'] ) {
			/* translators: %s: number of texts */
			echo '<p>' . esc_html( sprintf( _n( '%s text keeps the other translation it already had in Tradu.', '%s texts keep the other translation they already had in Tradu.', $r['kept'], 'tradu' ), number_format_i18n( $r['kept'] ) ) ) . '</p>';
		}
		self::parts( $r['parts'], $on );
		if ( $off ) {
			$names = implode( ', ', array_map( array( 'TraduPress_Languages', 'name' ), $off ) );
			/* translators: %s: list of languages */
			echo '<p>' . esc_html( sprintf( __( 'Next step: visitors do not see these languages yet: %s.', 'tradu' ), $names ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tradupress_migrate_langs' );
			/* translators: %s: list of languages */
			echo '<input type="hidden" name="action" value="tradupress_migrate_langs"><input type="hidden" name="from" value="' . esc_attr( $from ) . '"><p><button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Switch on %s', 'tradu' ), $names ) ) . '</button></p></form>';
		} elseif ( TraduPress_Migrate::is_active( $from ) ) {
			/* translators: %s: plugin name */
			echo '<p>' . esc_html( sprintf( __( 'Next step: deactivate %s. Two translation plugins at once get in each other\'s way. Its data stays on your site. Then come back to this page.', 'tradu' ), $plugin ) ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Open Plugins', 'tradu' ) . '</a></p>';
		} elseif ( TraduPress_Migrate::copies( $from, 1 ) ) {
			$n = count( TraduPress_Migrate::copies( $from, 1000 ) );
			/* translators: 1: number of pages 2: plugin name */
			echo '<p>' . esc_html( sprintf( _n( 'Last step: %1$s page that %2$s made for a translation is still on your site as a page of its own, next to the one Tradu shows now. Look at your translated site first, then hide it.', 'Last step: %1$s pages that %2$s made for translations are still on your site as pages of their own, next to the ones Tradu shows now. Look at your translated site first, then hide them.', $n, 'tradu' ), $n < 1000 ? number_format_i18n( $n ) : number_format_i18n( 1000 ) . '+', $plugin ) ) . '</p>';
			self::site_link( $on, 'button' );
			self::form( $from, __( 'Hide the old copies', 'tradu' ), 'button button-primary', 'hide' );
			echo '<p class="description">' . esc_html__( 'They become drafts. Nothing is deleted, and you can publish them again at any time.', 'tradu' ) . '</p>';
		} elseif ( $on ) {
			self::site_link( $on, 'button button-primary' );
		}
		self::form( $from, __( 'Import again', 'tradu' ), 'button-link' );
	}

	/** One button that works through its job in short steps (assets/admin.js), or in one go without JavaScript. */
	private static function form( $from, $label, $class, $action = 'import' ) {
		echo '<form method="post" class="tdp-move-form" data-from="' . esc_attr( $from ) . '" data-do="' . esc_attr( $action ) . '" data-next="' . esc_url( admin_url( 'admin.php?page=tradupress-io&moved=' . $from . '&t=' . time() . '#tdp-move-' . $from ) ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tradupress_migrate' );
		echo '<input type="hidden" name="action" value="tradupress_migrate"><input type="hidden" name="from" value="' . esc_attr( $from ) . '"><input type="hidden" name="do" value="' . esc_attr( $action ) . '">';
		echo '<p class="tdp-move-go"><button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button> <span class="spinner"></span> <span class="tdp-move-msg" role="status" aria-live="polite"></span></p></form>';
	}

	private static function site_link( array $on, $class ) {
		if ( $on ) {
			echo '<p><a class="' . esc_attr( $class ) . '" href="' . esc_url( tradupress()->router->localize_url( home_url( '/' ), $on[0] ) ) . '">' . esc_html__( 'Look at your site', 'tradu' ) . '</a></p>';
		}
	}

	/** Pages that are built differently in the translation: what to look at. */
	private static function parts( array $parts, array $on ) {
		if ( ! $parts ) {
			return;
		}
		/* translators: %s: number of pages */
		echo '<details class="tdp-move-parts"><summary>' . esc_html( sprintf( _n( '%s page came over only in part: check it', '%s pages came over only in part: check them', count( $parts ), 'tradu' ), number_format_i18n( count( $parts ) ) ) ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'These pages have other blocks or paragraphs in the translation. The title and the parts that are the same on both came over.', 'tradu' ) . '</p><ul>';
		foreach ( $parts as $p ) {
			$url = (string) get_permalink( $p[0] );
			if ( in_array( $p[1], $on, true ) ) {
				$url = add_query_arg( 'tradupress_editor', '1', tradupress()->router->localize_url( $url, $p[1] ) );
			}
			$title = get_the_title( $p[0] );
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( '' !== $title ? $title : '#' . $p[0] ) . '</a> (' . esc_html( TraduPress_Languages::name( $p[1] ) ) . ')</li>';
		}
		echo '</ul></details>';
	}

	/** Imported languages that are not switched on. */
	public static function switched_off( array $report ) {
		return array_values( array_diff( array_keys( $report['langs'] ), tradupress()->settings->extra_langs(), array( tradupress()->settings->default_lang() ) ) );
	}
}
