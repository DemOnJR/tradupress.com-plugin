<?php
/**
 * Accessible, styleable language switcher.
 *
 *  - Real links (crawlable), lang + hreflang attributes, aria-current on the active language.
 *  - Dropdown is a disclosure button (aria-expanded/aria-controls), keyboard: Enter/Space, arrows, Esc.
 *  - Every link has a name a screen reader can say, also when only codes or flags are shown.
 *  - Flags are optional (off by default) and only decoration: the language is always written too.
 *  - Styled with CSS custom properties: --tdp-bg, --tdp-fg, --tdp-accent, --tdp-radius, --tdp-border, --tdp-font-size.
 *  - Shortcode [tradupress_switcher style="dropdown|list|inline" names="native|english|code|both" flags="yes|no"],
 *    template tag tradupress_switcher(), widget, menu location, floating switcher.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Switcher {

	private static $n = 0;

	public static function hooks() {
		add_shortcode( 'tradupress_switcher', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_footer', array( __CLASS__, 'floating' ) );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'menu' ), 10, 2 );
		add_action(
			'widgets_init',
			static function () {
				register_widget( 'TraduPress_Switcher_Widget' );
			}
		);
	}

	public static function assets() {
		if ( ! tradupress()->settings->extra_langs() ) {
			return;
		}
		wp_enqueue_style( 'tradupress-switcher', TRADUPRESS_URL . 'assets/switcher.css', array(), TRADUPRESS_VERSION );
		wp_enqueue_script( 'tradupress-switcher', TRADUPRESS_URL . 'assets/switcher.js', array(), TRADUPRESS_VERSION, true );
		if ( tradupress()->settings->get( 'detect_banner' ) ) {
			$router = tradupress()->router;
			$langs  = array();
			foreach ( tradupress()->settings->all_langs() as $l ) {
				$langs[] = array(
					'code'  => $l,
					'tag'   => TraduPress_Languages::tag( $l ),
					'name'  => TraduPress_Languages::name( $l, true ),
					'url'   => $router->url_for( $l ),
				);
			}
			wp_localize_script(
				'tradupress-switcher',
				'tradupressDetect',
				array(
					'current' => $router->current(),
					'langs'   => $langs,
					'label'   => __( 'Language', 'tradu' ),
					'dismiss' => __( 'Dismiss', 'tradu' ),
				)
			);
		}
	}

	public static function shortcode( $atts ) {
		return self::render( shortcode_atts( array(), (array) $atts ) + (array) $atts );
	}

	/**
	 * The elements and attributes render() produces, for wp_kses() where the switcher is printed.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		return array(
			'nav'    => array(
				'class'               => true,
				'aria-label'          => true,
				'translate'           => true,
				'data-no-translation' => true,
			),
			'button' => array(
				'type'          => true,
				'class'         => true,
				'aria-expanded' => true,
				'aria-controls' => true,
			),
			'ul'     => array(
				'id'     => true,
				'class'  => true,
				'hidden' => true,
			),
			'li'     => array(
				'class' => true,
			),
			'a'      => array(
				'href'          => true,
				'lang'          => true,
				'hreflang'      => true,
				'data-tdp-keep' => true,
				'aria-current'  => true,
			),
			'span'   => array(
				'class'       => true,
				'lang'        => true,
				'aria-hidden' => true,
			),
			'img'    => array(
				'class'    => true,
				'src'      => true,
				'alt'      => true,
				'width'    => true,
				'height'   => true,
				'decoding' => true,
			),
		);
	}

	public static function label( $lang, $names ) {
		$native  = TraduPress_Languages::name( $lang, true );
		$english = TraduPress_Languages::name( $lang, false );
		switch ( $names ) {
			case 'english':
				return $english;
			case 'code':
				return strtoupper( $lang );
			case 'both':
				return $native === $english ? $native : $native . ' (' . $english . ')';
		}
		return $native;
	}

	/**
	 * What stands inside a link or the button for one language: flag or code, and the name.
	 *
	 * @param string $lang  Language code.
	 * @param string $names Which names to show (see label()).
	 * @param string $style dropdown, list or inline.
	 * @param bool   $flags Show the flag?
	 * @return string HTML.
	 */
	private static function face( $lang, $names, $style, $flags ) {
		$flag = $flags ? TraduPress_Languages::flag( $lang ) : '';
		$code = strtoupper( TraduPress_Languages::base( $lang ) );
		$html = $flag ? '<img class="tdp-flag" src="' . esc_url( $flag ) . '" alt="" width="20" height="20" decoding="async">' : '';
		if ( 'inline' === $style ) {
			// Codes only. The name follows for screen readers: "FR" alone says little when read aloud.
			return $html . '<span class="tdp-code">' . esc_html( $code ) . '</span><span class="tdp-name tdp-sr">' . esc_html( TraduPress_Languages::name( $lang, true ) ) . '</span>';
		}
		if ( 'code' === $names ) {
			return $html . '<span class="tdp-name">' . esc_html( self::label( $lang, $names ) ) . '</span><span class="tdp-sr">' . esc_html( TraduPress_Languages::name( $lang, true ) ) . '</span>';
		}
		if ( ! $flag ) {
			$html = '<span class="tdp-code" aria-hidden="true">' . esc_html( $code ) . '</span>';
		}
		return $html . '<span class="tdp-name">' . esc_html( self::label( $lang, $names ) ) . '</span>';
	}

	public static function render( $args = array() ) {
		$s     = tradupress()->settings;
		$langs = $s->all_langs();
		if ( count( $langs ) < 2 ) {
			return '';
		}
		$args    = wp_parse_args(
			$args,
			array(
				'style' => $s->get( 'switcher_style' ),
				'names' => $s->get( 'switcher_names' ),
				'flags' => $s->get( 'switcher_flags' ),
				'class' => '',
			)
		);
		$flags   = wp_validate_boolean( 'no' === $args['flags'] ? false : $args['flags'] );
		$router  = tradupress()->router;
		$current = $router->current();
		$id      = 'tdp-sw-' . ( ++self::$n );
		$style   = in_array( $args['style'], array( 'dropdown', 'list', 'inline' ), true ) ? $args['style'] : 'dropdown';
		$items   = '';
		foreach ( $langs as $l ) {
			$is     = $l === $current;
			$items .= sprintf(
				'<li class="tdp-item%s"><a href="%s" lang="%s" hreflang="%s" data-tdp-keep%s>%s</a></li>',
				$is ? ' tdp-active' : '',
				esc_url( $router->url_for( $l ) ),
				esc_attr( TraduPress_Languages::tag( $l ) ),
				esc_attr( TraduPress_Languages::tag( $l ) ),
				$is ? ' aria-current="true"' : '',
				self::face( $l, $args['names'], $style, $flags )
			);
		}
		$label = esc_attr__( 'Language', 'tradu' );
		$cls   = 'tdp-switcher tdp-style-' . $style . ( $args['class'] ? ' ' . sanitize_html_class( $args['class'] ) : '' );
		if ( 'dropdown' === $style ) {
			return sprintf(
				'<nav class="%1$s" aria-label="%2$s" translate="no" data-no-translation><button type="button" class="tdp-toggle" aria-expanded="false" aria-controls="%3$s"><span class="tdp-face" lang="%4$s">%5$s</span><span class="tdp-caret" aria-hidden="true"></span><span class="screen-reader-text tdp-sr"> — %6$s</span></button><ul id="%3$s" class="tdp-list" hidden>%7$s</ul></nav>',
				esc_attr( $cls ),
				$label,
				esc_attr( $id ),
				esc_attr( TraduPress_Languages::tag( $current ) ),
				self::face( $current, $args['names'], $style, $flags ),
				esc_html__( 'change language', 'tradu' ),
				$items
			);
		}
		return sprintf( '<nav class="%s" aria-label="%s" translate="no" data-no-translation><ul class="tdp-list">%s</ul></nav>', esc_attr( $cls ), $label, $items );
	}

	public static function floating() {
		$s = tradupress()->settings;
		if ( ! $s->get( 'switcher_floating' ) || is_admin() || TraduPress_Compat::is_builder_request() ) {
			return;
		}
		$pos = in_array( $s->get( 'switcher_position' ), array( 'bottom-right', 'bottom-left', 'top-right', 'top-left' ), true ) ? $s->get( 'switcher_position' ) : 'bottom-right';
		echo '<div class="tdp-floating tdp-pos-' . esc_attr( $pos ) . '">' . wp_kses( self::render( array( 'style' => 'dropdown' ) ), self::allowed_html() ) . '</div>';
	}

	public static function menu( $items, $args ) {
		$loc = tradupress()->settings->get( 'switcher_menu' );
		if ( ! $loc || empty( $args->theme_location ) || $args->theme_location !== $loc ) {
			return $items;
		}
		return $items . '<li class="menu-item tdp-menu-item">' . wp_kses( self::render( array( 'style' => 'dropdown' ) ), self::allowed_html() ) . '</li>';
	}
}
