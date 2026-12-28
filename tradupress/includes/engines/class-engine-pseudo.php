<?php
/**
 * Test engine: no network, no cost. Marks text as "[FR] …" so you can check the whole
 * pipeline (placeholders, caching, URLs) before plugging in a real key.
 *
 * @package Tradu
 */

defined( 'ABSPATH' ) || exit;

class TraduPress_Engine_Pseudo extends TraduPress_Engine {

	public function id() {
		return 'pseudo';
	}

	public function label() {
		return __( 'Test engine (no key, marks text as [FR] …)', 'tradu' );
	}

	public function ready() {
		return true;
	}

	public function translate( array $items, $from, $to ) {
		$out = array();
		foreach ( $items as $it ) {
			list( $t, $map ) = TraduPress_Glossary::protect( $it['text'], $to );
			$out[]           = '[' . strtoupper( $to ) . '] ' . TraduPress_Glossary::restore( $t, $map );
		}
		return $out;
	}
}
