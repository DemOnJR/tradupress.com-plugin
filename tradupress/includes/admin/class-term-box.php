<?php
/**
 * The web address of a category, tag or product category in the other languages: one row on
 * the screen where the category is edited.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Term_Box {

	public static function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'edited_term', array( __CLASS__, 'save' ), 20, 3 );
	}

	/** Add the row to every kind of category or tag that has pages of its own. */
	public static function register() {
		if ( ! self::available() ) {
			return;
		}
		foreach ( get_taxonomies(
			array(
				'public'  => true,
				'show_ui' => true,
			)
		) as $tax ) {
			if ( is_taxonomy_viewable( $tax ) ) {
				add_action( $tax . '_edit_form_fields', array( __CLASS__, 'render' ), 20, 1 );
			}
		}
	}

	private static function available() {
		$s = tradupress()->settings;
		return $s->extra_langs() && $s->get( 'slug_translation' ) && ! TraduPress_Router::plain_permalinks() && TraduPress_Roles::can_translate();
	}

	/**
	 * The row with one field per language.
	 *
	 * @param WP_Term $term The category.
	 */
	public static function render( $term ) {
		$link = $term instanceof WP_Term ? get_term_link( $term ) : '';
		if ( ! is_string( $link ) || '' === $link ) {
			return;
		}
		$langs = array_filter( tradupress()->settings->extra_langs(), array( 'TraduPress_Roles', 'can_translate' ) );
		if ( ! $langs ) {
			return;
		}
		echo '<tr class="form-field tdp-term-slugs"><th scope="row">' . esc_html__( 'Address in other languages', 'tradu' ) . '</th><td>';
		wp_nonce_field( 'tradupress_term_' . $term->term_id, 'tradupress_term_nonce' );
		foreach ( $langs as $l ) {
			$url  = tradupress()->router->localize_url( $link, $l );
			$path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			$dir  = urldecode( substr( $path, 0, (int) strrpos( $path, '/' ) + 1 ) );
			$slug = TraduPress_Slugs::current( $term->slug, $l );
			$id   = 'tdp-term-' . $l;
			echo '<p><label for="' . esc_attr( $id ) . '"><strong>' . esc_html( TraduPress_Languages::name( $l, true ) ) . '</strong></label><br>';
			echo '<code dir="ltr">' . esc_html( $dir ) . '</code> <input type="text" dir="ltr" class="tdp-term-slug" style="width:auto;max-width:100%" size="30" id="' . esc_attr( $id ) . '" name="tradupress_term_slug[' . esc_attr( $l ) . ']" value="' . esc_attr( urldecode( $slug ) ) . '" placeholder="' . esc_attr( urldecode( $term->slug ) ) . '"></p>';
		}
		echo '<p class="description">' . esc_html__( 'Tradu makes these from the translated name. Change one if you like; the old address keeps working. Empty a field to go back to the automatic one.', 'tradu' ) . '</p></td></tr>';
	}

	/**
	 * Save the row, and follow a change of the category's own address.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Not used.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function save( $term_id, $tt_id, $taxonomy ) {
		if ( ! isset( $_POST['tradupress_term_nonce'], $_POST['tradupress_term_slug'] ) || ! is_array( $_POST['tradupress_term_slug'] ) || ! wp_verify_nonce( sanitize_key( $_POST['tradupress_term_nonce'] ), 'tradupress_term_' . $term_id ) ) {
			return;
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term_id ) || ! self::available() ) {
			return;
		}
		foreach ( map_deep( wp_unslash( $_POST['tradupress_term_slug'] ), 'sanitize_title' ) as $l => $slug ) {
			$l = sanitize_key( $l );
			if ( ! is_string( $slug ) || ! TraduPress_Roles::can_translate( $l ) || TraduPress_Slugs::current( $term->slug, $l ) === $slug ) {
				continue;
			}
			// A category and a tag can have the same address word; they then share the translated one too.
			$owner = TraduPress_Slugs::owner( $term->slug, $l );
			$owner = $owner ? $owner : array(
				'type' => 'term',
				'id'   => $term_id,
			);
			if ( '' === $slug ) {
				TraduPress_Slugs::reset( $owner['type'], $owner['id'], $l );
			} else {
				TraduPress_Slugs::set( $owner['type'], $owner['id'], $term->slug, $l, $slug, 'manual' );
			}
		}
	}
}
