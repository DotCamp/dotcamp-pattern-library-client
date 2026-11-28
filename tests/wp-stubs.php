<?php
/**
 * The few WordPress functions the loader and the registry use, enough to run
 * them without WordPress. Hooks run in priority order, like WordPress.
 */

$GLOBALS['wp_stub_actions']         = array();
$GLOBALS['wp_stub_done']            = array();
$GLOBALS['wp_stub_doing_it_wrong']  = 0;

function add_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['wp_stub_actions'][ $hook ][ $priority ][] = $callback;
}

function do_action( $hook, ...$args ) {
	$GLOBALS['wp_stub_done'][ $hook ] = isset( $GLOBALS['wp_stub_done'][ $hook ] ) ? $GLOBALS['wp_stub_done'][ $hook ] + 1 : 1;

	if ( empty( $GLOBALS['wp_stub_actions'][ $hook ] ) ) {
		return;
	}
	ksort( $GLOBALS['wp_stub_actions'][ $hook ] );
	foreach ( $GLOBALS['wp_stub_actions'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback, $args );
		}
	}
}

function did_action( $hook ) {
	return isset( $GLOBALS['wp_stub_done'][ $hook ] ) ? $GLOBALS['wp_stub_done'][ $hook ] : 0;
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function _doing_it_wrong( $function, $message, $version ) {
	++$GLOBALS['wp_stub_doing_it_wrong'];
}
