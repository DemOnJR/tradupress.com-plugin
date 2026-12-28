<?php
/**
 * Visual front-end editor: open any page in a language with ?tradupress_editor=1.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Editor {

	/**
	 * Inject editor data + assets into the translated page.
	 */
	public static function inject( $html, TraduPress_Html $doc, array $found, array $tr, $lang ) {
		$units = array();
		$seen  = array();
		foreach ( $doc->units as $u ) {
			if ( isset( $seen[ $u['hash'] ] ) ) {
				continue;
			}
			$seen[ $u['hash'] ] = true;
			$row                = array(
				'h'      => $u['hash'],
				'id'     => isset( $found[ $u['hash'] ] ) ? $found[ $u['hash'] ]['id'] : 0,
				'kind'   => 'attr' === $u['kind'] ? $u['attr'] : 'text',
				'source' => $u['source'],
				'w'      => TraduPress_Html::words( $u['source'] ),
				't'      => isset( $found[ $u['hash'] ] ) && null !== $found[ $u['hash'] ]['translation'] ? $found[ $u['hash'] ]['translation'] : '',
				'st'     => isset( $found[ $u['hash'] ] ) ? (int) $found[ $u['hash'] ]['status'] : 0,
				'fz'     => ! isset( $found[ $u['hash'] ]['translation'] ) && isset( $tr[ $u['hash'] ] ) ? $tr[ $u['hash'] ] : '',
				// Never seen on the original-language site: almost always text WordPress already
				// translated via its language packs (theme/plugin strings).
				'nat'    => ! isset( $found[ $u['hash'] ] ) && ! isset( $tr[ $u['hash'] ] ),
			);
			if ( 'text' === $u['kind'] ) {
				$ph = array();
				foreach ( $u['ph'] as $n => $p ) {
					if ( isset( $p['v'] ) ) {
						$ph[ $n ] = array( 'v' => $doc->tokens[ $p['v'] ]['s'] );
					} else {
						$ph[ $n ] = array(
							'o' => $doc->tokens[ $p['o'] ]['s'],
							'c' => $doc->tokens[ $p['c'] ]['s'],
						);
					}
				}
				$row['ph'] = $ph;
			}
			$units[] = $row;
		}
		$old = TraduPress_History::versions( wp_list_pluck( $units, 'id' ), $lang );
		foreach ( $units as $i => $row ) {
			$units[ $i ]['old'] = isset( $old[ $row['id'] ] ) ? $old[ $row['id'] ] : array();
		}
		$router = tradupress()->router;
		$langs  = array();
		foreach ( TraduPress_Roles::allowed_langs() as $l ) {
			$langs[] = array(
				'code' => $l,
				'name' => TraduPress_Languages::name( $l, true ),
				'url'  => add_query_arg( 'tradupress_editor', '1', $router->url_for( $l ) ),
			);
		}
		$engine = TraduPress_Engines::get();
		$post   = is_singular() ? (int) get_queried_object_id() : 0;
		$data   = array(
			// A post that was never read: the editor asks for that first (see TraduPress_Rest::page_read()).
			'unread'   => $post && tradupress()->store->page_needs_refresh( TraduPress_Translator::page_key_for( $post, '' ) ) ? $post : 0,
			'lang'     => $lang,
			'langName' => TraduPress_Languages::name( $lang, true ),
			'langs'    => $langs,
			'units'    => $units,
			'rest'     => esc_url_raw( rest_url( TraduPress_Rest::NS ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'engine'   => $engine && $engine->ready() ? $engine->label() : '',
			'exitUrl'  => remove_query_arg( 'tradupress_editor', $router->url_for( $lang ) ),
			'listUrl'  => admin_url( 'admin.php?page=tradupress&lang=' . rawurlencode( $lang ) ),
			'i18n'     => self::strings( $lang ),
		);
		// The page's segments are only known after the page has rendered, so the data block is added
		// to the output here; the CSS/JS themselves are enqueued normally (see assets()).
		$inject = wp_get_inline_script_tag(
			wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ),
			array(
				'type' => 'application/json',
				'id'   => 'tradupress-editor-data',
			)
		);
		$pos    = strripos( $html, '</body>' );
		return false === $pos ? $html . $inject : substr( $html, 0, $pos ) . $inject . substr( $html, $pos );
	}

	public static function hooks() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 30 );
	}

	/** The visual editor's interface text, translatable like the rest of the plugin. */
	private static function strings( $lang ) {
		return array(
			'kindText'        => __( 'Text', 'tradu' ),
			'kindAlt'         => __( 'Image alt text', 'tradu' ),
			'kindTitle'       => __( 'Tooltip (title)', 'tradu' ),
			'kindPlaceholder' => __( 'Placeholder', 'tradu' ),
			'kindAria'        => __( 'Screen-reader label', 'tradu' ),
			'kindValue'       => __( 'Button', 'tradu' ),
			'kindContent'     => __( 'Meta / SEO', 'tradu' ),
			'kindLabel'       => __( 'Label', 'tradu' ),
			'stUntranslated'  => __( 'Untranslated', 'tradu' ),
			'stMachine'       => __( 'Machine', 'tradu' ),
			'stReview'        => __( 'Needs review', 'tradu' ),
			'stReviewed'      => __( 'Reviewed', 'tradu' ),
			'stNative'        => __( 'Language pack', 'tradu' ),
			'all'             => __( 'All', 'tradu' ),
			'editor'          => __( 'Translation editor', 'tradu' ),
			'language'        => __( 'Language', 'tradu' ),
			'close'           => __( 'Close', 'tradu' ),
			'search'          => __( 'Search text on this page…', 'tradu' ),
			'searchLabel'     => __( 'Search', 'tradu' ),
			'filterLabel'     => __( 'Filter', 'tradu' ),
			'translateAll'    => __( 'Translate this page', 'tradu' ),
			/* translators: 1: number of words 2: name of the automatic translation service */
			'toTranslate'     => __( 'About %1$s words are not translated yet. They are sent to %2$s.', 'tradu' ),
			/* translators: 1: texts done 2: all texts */
			'pageProgress'    => __( 'Translating: %1$s of %2$s texts…', 'tradu' ),
			/* translators: %s: number of texts */
			'notAll'          => __( '%s texts could not be translated. Try again, or translate them by hand.', 'tradu' ),
			'tipConnect'      => __( 'Tip: connect Tradu Cloud in Settings to translate automatically.', 'tradu' ),
			'listView'        => __( 'All strings (list view)', 'tradu' ),
			'clickHint'       => __( 'Click any text on the page to edit it. Alt+click follows links.', 'tradu' ),
			/* translators: 1: translated count 2: total count */
			'progress'        => __( '%1$s / %2$s translated on this page', 'tradu' ),
			/* translators: %s: count */
			'progressNative'  => __( '%s already translated by WordPress language packs', 'tradu' ),
			'markup'          => __( 'Inline markup — keep it around the matching words', 'tradu' ),
			'original'        => __( 'Original', 'tradu' ),
			'hint'            => __( 'Numbers like <1>…</1> are bold text, links etc. Keep them around the words they belong to — you can move them.', 'tradu' ),
			'save'            => __( 'Save', 'tradu' ),
			'machine'         => __( 'Machine translate', 'tradu' ),
			'markReviewed'    => __( 'Mark reviewed', 'tradu' ),
			/* translators: %s: list of missing placeholders, e.g. "<1> </1>" */
			'missing'         => __( 'Missing markup: %s (that formatting or link will be dropped).', 'tradu' ),
			'saved'           => __( 'Saved', 'tradu' ),
			'unsaved'         => __( 'Not saved yet', 'tradu' ),
			/* translators: %s: number of texts */
			'unsavedCount'    => __( '%s not saved yet', 'tradu' ),
			'replaceTyped'    => __( 'Replace the text you typed with a machine translation?', 'tradu' ),
			'replaceReviewed' => TraduPress_History::replace_question( $lang ),
			'replaceWithOld'  => __( 'Replace the text you typed with this earlier version?', 'tradu' ),
			/* translators: %1$s: number of earlier versions */
			'earlier'         => __( 'Earlier versions (%1$s)', 'tradu' ),
			'restore'         => __( 'Restore', 'tradu' ),
			'restored'        => __( 'Restored', 'tradu' ),
			'noMatch'         => __( 'Nothing matches. Clear the search or choose “All”.', 'tradu' ),
			'noText'          => __( 'No translatable text found on this page.', 'tradu' ),
			'removed'         => __( 'Translation removed', 'tradu' ),
			'translating'     => __( 'Translating…', 'tradu' ),
			'machined'        => __( 'Machine translated', 'tradu' ),
			'nothing'         => __( 'No new translation came back. Nothing was changed.', 'tradu' ),
			'allDone'         => __( 'Everything on this page is translated', 'tradu' ),
			'done'            => __( 'Done', 'tradu' ),
		);
	}

	/** Enqueue the visual editor only when it is open (?tradupress_editor=1) for a translator. */
	public static function assets() {
		$t = tradupress()->translator;
		if ( ! $t || ! $t->editor_mode() || tradupress()->router->is_default() ) {
			return;
		}
		wp_enqueue_style( 'tradupress-editor', TRADUPRESS_URL . 'assets/editor.css', array(), TRADUPRESS_VERSION );
		wp_enqueue_script( 'tradupress-editor', TRADUPRESS_URL . 'assets/editor.js', array(), TRADUPRESS_VERSION, true );
	}

	/** Admin-bar entry. */
	public static function admin_bar( WP_Admin_Bar $bar ) {
		if ( is_admin() || ! TraduPress_Roles::can_translate() || ! tradupress()->settings->extra_langs() ) {
			return;
		}
		$router = tradupress()->router;
		$langs  = TraduPress_Roles::allowed_langs();
		if ( ! $langs ) {
			return;
		}
		$lang = $router->is_default() ? $langs[0] : $router->current();
		$bar->add_node(
			array(
				'id'    => 'tradupress-translate',
				'title' => '<span class="ab-icon dashicons dashicons-translation" style="margin-top:2px"></span>' . esc_html__( 'Translate page', 'tradu' ),
				'href'  => add_query_arg( 'tradupress_editor', '1', $router->url_for( $lang ) ),
			)
		);
		foreach ( $langs as $l ) {
			$bar->add_node(
				array(
					'parent' => 'tradupress-translate',
					'id'     => 'tradupress-translate-' . $l,
					'title'  => esc_html( TraduPress_Languages::name( $l, true ) ),
					'href'   => add_query_arg( 'tradupress_editor', '1', $router->url_for( $l ) ),
				)
			);
		}
	}
}
