<?php
/**
 * Plugin Name: STO App — catalogo monete (N52)
 * Description: Endpoint REST di sola lettura per l'app: GET /wp-json/sto-app/v1/catalogo, protetto dall'intestazione
 *              X-STO-App-Key (costante STO_APP_CATALOG_KEY nel wp-config). Legge l'opzione sterlinaoro_catalog_coins.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** '33,437 g' → 33.437; stringa vuota o senza numeri → null. */
function sto_app_parse_grammi( string $s ): ?float {
	$s = str_replace( ',', '.', trim( $s ) );
	if ( ! preg_match( '/-?\d+(?:\.\d+)?/', $s, $m ) ) {
		return null;
	}
	return (float) $m[0];
}

/** Titolo in millesimi: '900 (21,6 kt)' → 900.0; '916²⁄₃ (22 kt)' → 916.667; '999,9' → 999.9. */
function sto_app_parse_titolo( string $s ): ?float {
	$s = trim( preg_replace( '/\(.*$/u', '', $s ) );
	$cifre = array( '⁰' => 0, '¹' => 1, '²' => 2, '³' => 3, '⁴' => 4, '⁵' => 5, '⁶' => 6, '⁷' => 7, '⁸' => 8, '⁹' => 9,
		'₀' => 0, '₁' => 1, '₂' => 2, '₃' => 3, '₄' => 4, '₅' => 5, '₆' => 6, '₇' => 7, '₈' => 8, '₉' => 9 );
	$sup = '[⁰¹²³⁴⁵⁶⁷⁸⁹]+';
	$sub = '[₀₁₂₃₄₅₆₇₈₉]+';
	if ( preg_match( '/^(\d+)\s*(' . $sup . ')⁄(' . $sub . ')$/u', $s, $m ) ) {
		$conv = function ( $t ) use ( $cifre ) {
			$n = '';
			foreach ( preg_split( '//u', $t, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
				$n .= $cifre[ $ch ];
			}
			return (int) $n;
		};
		$den = $conv( $m[3] );
		return $den > 0 ? round( (int) $m[1] + $conv( $m[2] ) / $den, 3 ) : null;
	}
	$s = str_replace( ',', '.', $s );
	return preg_match( '/^\d+(?:\.\d+)?$/', $s ) ? (float) $s : null;
}

/**
 * Immagine di una moneta dalla sua pagina sul sito (stessa regola del tema, page-catalogo.php e functions.php):
 * get_page_by_path( url_btn senza barre ) → immagine in evidenza, misura 'medium'. Stringa vuota se non c'è.
 * url_btn nel catalogo è un percorso del sito (es. /monete-d-oro/20-dollari-oro/); se fosse un URL completo se ne usa il percorso.
 */
function sto_app_immagine_pagina( string $url_btn ): string {
	if ( preg_match( '#^https?://#i', $url_btn ) ) {
		$url_btn = (string) wp_parse_url( $url_btn, PHP_URL_PATH );
	}
	$slug = trim( $url_btn, '/' );
	if ( $slug === '' ) {
		return '';
	}
	$pagina = get_page_by_path( $slug );
	if ( ! $pagina ) {
		return '';
	}
	return (string) ( get_the_post_thumbnail_url( $pagina->ID, 'medium' ) ?: '' );
}

/**
 * Funzione pura: opzione del catalogo → ['versione' => md5 di monete, 'monete' => [...]] ordinata per sort_order.
 * Se img_url (manuale) è vuoto e url_btn no, l'immagine è quella restituita da $immagine_pagina( url_btn ) (stringa vuota se manca).
 * La versione è l'md5 delle monete già risolte: cambia anche quando cambia un'immagine.
 */
function sto_app_catalogo_payload( array $catalog, ?callable $immagine_pagina = null ): array {
	$monete = array();
	foreach ( array_values( $catalog ) as $c ) {
		$img     = (string) ( $c['img_url'] ?? '' );
		$url_btn = (string) ( $c['url_btn'] ?? '' );
		if ( trim( $img ) === '' ) {
			$img = ( $immagine_pagina !== null && trim( $url_btn ) !== '' ) ? (string) $immagine_pagina( $url_btn ) : '';
		}
		$monete[] = array(
			'pkey'             => (string) ( $c['pkey'] ?? '' ),
			'nome'             => (string) ( $c['nome'] ?? '' ),
			'peso_g'           => sto_app_parse_grammi( (string) ( $c['peso_g'] ?? '' ) ),
			'titolo_millesimi' => sto_app_parse_titolo( (string) ( $c['titolo_lega'] ?? '' ) ),
			'fino_g'           => (float) ( $c['grams_fine'] ?? 0 ),
			'img_url'          => $img,
			'ordine'           => (int) ( $c['sort_order'] ?? 0 ),
		);
	}
	usort( $monete, function ( $a, $b ) {
		return $a['ordine'] <=> $b['ordine'];
	} );
	return array( 'versione' => md5( wp_json_encode( $monete ) ), 'monete' => $monete );
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'sto-app/v1', '/catalogo', array(
		'methods'             => 'GET',
		'permission_callback' => '__return_true',
		'callback'            => function ( WP_REST_Request $rq ) {
			$data = (string) $rq->get_header( 'X-STO-App-Key' );
			$ok   = defined( 'STO_APP_CATALOG_KEY' ) && STO_APP_CATALOG_KEY !== '' && $data !== ''
				&& hash_equals( (string) STO_APP_CATALOG_KEY, $data );
			if ( ! $ok ) {
				$err = new WP_REST_Response( array( 'error' => 'chiave_non_valida' ), 401 );
				$err->header( 'Cache-Control', 'no-store' ); // nessuna cache intermedia conservi il rifiuto
				return $err;
			}
			$cat = get_option( 'sterlinaoro_catalog_coins', array() );
			$res = new WP_REST_Response( sto_app_catalogo_payload( is_array( $cat ) ? $cat : array(), 'sto_app_immagine_pagina' ), 200 );
			$res->header( 'Cache-Control', 'private, max-age=300' );
			return $res;
		},
	) );
} );
