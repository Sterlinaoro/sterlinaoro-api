<?php
/**
 * STO-N52 D2 — prova dell'endpoint del catalogo per l'app (sto-app/v1/catalogo).
 * Uso: ssh … 'cd ~/www/staging27.sterlinaoro.it/public_html && wp eval-file -' < wordpress/test/test-d2-catalogo-endpoint.php
 * Sola lettura: la chiave si legge dalla costante e non viene mai stampata; "versione" si prova su una copia in memoria.
 */
require getenv( 'HOME' ) . '/sto-n52-payload/test/_lib.php';

t( 'parse_grammi 33,437 g', sto_app_parse_grammi( '33,437 g' ) === 33.437 );
t( 'parse_grammi 33,93', sto_app_parse_grammi( '33,93' ) === 33.93 );
t( 'parse_grammi vuoto', sto_app_parse_grammi( '' ) === null );
t( 'parse_titolo 900 (21,6 kt)', sto_app_parse_titolo( '900 (21,6 kt)' ) === 900.0 );
$v = sto_app_parse_titolo( '916²⁄₃ (22 kt)' );
t( 'parse_titolo 916²⁄₃', $v !== null && abs( $v - 916.667 ) <= 0.001 );
t( 'parse_titolo 999,9', sto_app_parse_titolo( '999,9' ) === 999.9 );
t( 'parse_titolo 916,66', sto_app_parse_titolo( '916,66' ) === 916.66 );

$chiamata = function ( $chiave ) {
	$rq = new WP_REST_Request( 'GET', '/sto-app/v1/catalogo' );
	if ( null !== $chiave ) {
		$rq->set_header( 'X-STO-App-Key', $chiave );
	}
	return rest_do_request( $rq );
};

$r = $chiamata( null );
t( 'senza chiave: 401', $r->get_status() === 401 );
$d = $r->get_data();
t( 'senza chiave: chiave_non_valida', is_array( $d ) && ( $d['error'] ?? '' ) === 'chiave_non_valida' );
t( 'senza chiave: Cache-Control no-store', ( $r->get_headers()['Cache-Control'] ?? '' ) === 'no-store' );
$r = $chiamata( 'sbagliata' );
t( 'chiave sbagliata: 401', $r->get_status() === 401 );
t( 'chiave sbagliata: Cache-Control no-store', ( $r->get_headers()['Cache-Control'] ?? '' ) === 'no-store' );

t( 'costante definita', defined( 'STO_APP_CATALOG_KEY' ) && STO_APP_CATALOG_KEY !== '' );
$r = $chiamata( defined( 'STO_APP_CATALOG_KEY' ) ? STO_APP_CATALOG_KEY : 'x' );
t( 'con chiave: 200', $r->get_status() === 200 );
$d = $r->get_data();
$m = is_array( $d ) ? ( $d['monete'] ?? array() ) : array();
t( 'con chiave: 24 voci', count( $m ) === 24 );
$tutte = count( $m ) > 0;
$ord   = true;
$prev  = null;
foreach ( $m as $c ) {
	if ( ! isset( $c['fino_g'] ) || ! ( $c['fino_g'] > 0 ) ) {
		$tutte = false;
	}
	if ( null !== $prev && $c['ordine'] < $prev ) {
		$ord = false;
	}
	$prev = $c['ordine'] ?? null;
}
t( 'ogni voce ha fino_g > 0', $tutte );
t( 'ordinate per ordine', $ord );
t( 'versione presente', ! empty( $d['versione'] ) );

$cat  = get_option( 'sterlinaoro_catalog_coins', array() );
$p1   = sto_app_catalogo_payload( $cat, 'sto_app_immagine_pagina' ); // come l'endpoint (D4: fallback immagine dalla pagina)
$cat2 = $cat;
$k    = array_key_first( $cat2 );
$cat2[ $k ]['nome'] = ( $cat2[ $k ]['nome'] ?? '' ) . ' X';
$p2   = sto_app_catalogo_payload( $cat2, 'sto_app_immagine_pagina' );
t( 'versione stabile a parità di dati', $p1['versione'] === sto_app_catalogo_payload( $cat, 'sto_app_immagine_pagina' )['versione'] );
t( 'versione cambia se cambia una voce', $p1['versione'] !== $p2['versione'] );
t( 'versione = md5 delle monete', ! empty( $d['versione'] ) && $d['versione'] === $p1['versione'] );

sto_t_end();
