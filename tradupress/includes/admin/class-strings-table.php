<?php
/**
 * Back-end list of every string: search, filter by status, bulk actions, inline editing.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class TraduPress_Strings_Table extends WP_List_Table {

	/** @var string */
	public $lang;

	/** @var array Earlier translations of the listed strings, see TraduPress_History::versions(). */
	private $earlier = array();

	public function __construct( $lang ) {
		$this->lang = $lang;
		parent::__construct(
			array(
				'singular' => 'string',
				'plural'   => 'strings',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'cb'          => '<input type="checkbox" />',
			'source'      => __( 'Original', 'tradu' ),
			'translation' => TraduPress_Languages::name( $this->lang ),
			'status'      => __( 'Status', 'tradu' ),
			'words'       => __( 'Words', 'tradu' ),
		);
	}

	protected function get_views() {
		$cur   = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the filter of this list; nothing is changed.
		$views = array(
			'all'          => __( 'All', 'tradu' ),
			'untranslated' => __( 'Untranslated', 'tradu' ),
			'fuzzy'        => __( 'Needs review', 'tradu' ),
			'machine'      => __( 'Machine', 'tradu' ),
			'reviewed'     => __( 'Reviewed', 'tradu' ),
		);
		$out    = array();
		$failed = tradupress()->store->queue_count( 'failed', $this->lang );
		if ( $failed || 'failed' === $cur ) {
			$views['failed'] = __( 'Could not be translated', 'tradu' ) . ' (' . number_format_i18n( $failed ) . ')';
		}
		if ( ! isset( $views[ $cur ] ) ) {
			$cur = 'all';
		}
		foreach ( $views as $k => $label ) {
			$url       = add_query_arg(
				array(
					'status' => $k,
					'paged'  => false,
				)
			);
			$out[ $k ] = '<a href="' . esc_url( $url ) . '"' . ( $cur === $k ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		return $out;
	}

	protected function get_bulk_actions() {
		$a = array(
			'machine'            => __( 'Machine translate now', 'tradu' ),
			'queue'              => __( 'Add to background queue', 'tradu' ),
			'review'             => __( 'Mark as reviewed', 'tradu' ),
			'delete_translation' => __( 'Delete translation', 'tradu' ),
		);
		if ( current_user_can( 'manage_options' ) ) {
			$a['delete_string'] = __( 'Delete string completely', 'tradu' );
		}
		return $a;
	}

	public function prepare_items() {
		$per = 30;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filter, search and paging of this list; nothing is changed.
		list( $rows, $total ) = tradupress()->store->query(
			array(
				'lang'     => $this->lang,
				'status'   => isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all',
				'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'kind'     => isset( $_GET['kind'] ) ? sanitize_key( $_GET['kind'] ) : '',
				'page'     => $this->get_pagenum(),
				'per_page' => $per,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->items   = $rows;
		$this->earlier = TraduPress_History::versions( wp_list_pluck( $rows, 'id' ), $this->lang );
		$this->_column_headers = array( $this->get_columns(), array(), array() );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per,
			)
		);
	}

	protected function column_cb( $item ) {
		return '<input type="checkbox" name="ids[]" value="' . (int) $item['id'] . '" />';
	}

	private static function chips( $s ) {
		return preg_replace( '/&lt;(\/?)(\d+)(\/?)&gt;/', '<span class="tdp-ph">$1$2$3</span>', esc_html( $s ) );
	}

	protected function column_source( $item ) {
		$kind = 'text' !== $item['kind'] ? '<span class="tdp-kind">' . esc_html( $item['kind'] ) . '</span> ' : '';
		return $kind . '<div class="tdp-src">' . self::chips( $item['source'] ) . '</div>';
	}

	protected function column_translation( $item ) {
		$val = null === $item['translation'] ? '' : $item['translation'];
		$old = isset( $this->earlier[ (int) $item['id'] ] ) ? ' data-earlier="' . esc_attr( wp_json_encode( $this->earlier[ (int) $item['id'] ], JSON_HEX_AMP ) ) . '"' : '';
		return '<div class="tdp-inline" data-id="' . (int) $item['id'] . '"' . $old . '>'
			. '<textarea rows="2" class="tdp-ta" dir="auto" aria-label="' . esc_attr( sprintf( /* translators: %s: the original text, shortened */ __( 'Translation of: %s', 'tradu' ), wp_html_excerpt( wp_strip_all_tags( $item['source'] ), 60, '…' ) ) ) . '">' . esc_textarea( $val ) . '</textarea>'
			. '<div class="tdp-inline-actions"><button type="button" class="button button-small tdp-save">' . esc_html__( 'Save', 'tradu' ) . '</button> '
			. '<button type="button" class="button button-small tdp-mt">' . esc_html__( 'Machine', 'tradu' ) . '</button> <span class="tdp-msg" aria-live="polite"></span></div>'
			. ( empty( $item['last_error'] ) ? '' : '<p class="description tdp-why">' . esc_html( $item['last_error'] ) . '</p>' ) . '</div>';
	}

	protected function column_status( $item ) {
		$st  = null === $item['translation'] ? 0 : (int) $item['status'];
		$cls = array( 'none', 'machine', 'fuzzy', 'reviewed' );
		$out = '<span class="tdp-badge ' . $cls[ $st ] . '">' . esc_html( TraduPress_Store::status_label( $st ) ) . '</span>';
		return $out . '<br><small class="tdp-origin">' . ( $st ? esc_html( TraduPress_History::origin( $item ) ) : '' ) . '</small>';
	}

	protected function column_words( $item ) {
		return esc_html( number_format_i18n( TraduPress_Html::words( $item['source'] ) ) );
	}

	public function no_items() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only tells a filtered, empty list from an empty site.
		$filtered = ! empty( $_GET['s'] ) || ( isset( $_GET['status'] ) && 'all' !== sanitize_key( wp_unslash( $_GET['status'] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $filtered ) {
			esc_html_e( 'Nothing matches. Clear the search or choose “All” above.', 'tradu' );
			return;
		}
		esc_html_e( 'No text found yet. Press “Scan site content” above, or visit a few pages of your site, and the text appears here ready to translate.', 'tradu' );
	}
}
