<?php
/**
 * STO-N52 D1 — verifica la correzione dei dati del catalogo monete (opzione sterlinaoro_catalog_coins).
 * Dopo l'apply: ogni valore «nuovo» è nell'opzione e le altre voci (e gli altri campi delle 3 corrette)
 * sono identiche allo stato salvato dal dry-run in ~/sto-n52-payload/catalogo-prima-<host>.json.
 * Uso: ssh … 'cd ~/www/staging27.sterlinaoro.it/public_html && wp eval-file -' < wordpress/test/test-d1-catalogo.php
 * Sola lettura.
 */
require getenv( 'HOME' ) . '/sto-n52-payload/test/_lib.php';

$host = wp_parse_url( home_url(), PHP_URL_HOST );
$snap = getenv( 'HOME' ) . '/sto-n52-payload/catalogo-prima-' . $host . '.json';
$nuovi = array(
	'marengo_austriaco' => array( 'peso_g' => '6,452 g', 'peso_ozt' => '0,2074 ozt', 'oro_g' => '5,806 g', 'oro_ozt' => '0,1867 ozt' ),
	'britannia_100'     => array( 'grams_fine' => 31.1035 ),
	'usd_50_eagle'      => array( 'grams_fine' => 31.1035, 'peso_g' => '33,931 g', 'peso_ozt' => '1,0909 ozt',
		'titolo_lega' => '916²⁄₃ (22 kt)', 'oro_g' => '31,103 g', 'oro_ozt' => '1,0000 ozt' ),
);
$uguali = function ( $a, $b ) {
	if ( is_float( $a ) || is_float( $b ) ) {
		return is_numeric( $a ) && is_numeric( $b ) && abs( (float) $a - (float) $b ) < 1e-9;
	}
	return $a === $b;
};

$opt = get_option( 'sterlinaoro_catalog_coins' );
t( 'opzione presente (array)', is_array( $opt ) );
$opt = is_array( $opt ) ? $opt : array();

foreach ( $nuovi as $pkey => $campi ) {
	foreach ( $campi as $campo => $v ) {
		t( "$pkey.$campo = " . $v, isset( $opt[ $pkey ][ $campo ] ) && $uguali( $opt[ $pkey ][ $campo ], $v ) );
	}
}

$prima = is_readable( $snap ) ? json_decode( (string) file_get_contents( $snap ), true ) : null;
t( 'snapshot «prima» presente per ' . $host, is_array( $prima ) );
if ( is_array( $prima ) ) {
	t( 'stesso numero di voci del prima (' . count( $prima ) . ')', count( $opt ) === count( $prima ) );
	$altre = 0;
	foreach ( $prima as $pkey => $voce ) {
		if ( isset( $nuovi[ $pkey ] ) ) {
			foreach ( $voce as $campo => $v ) {
				if ( ! array_key_exists( $campo, $nuovi[ $pkey ] ) ) {
					t( "$pkey.$campo invariato", isset( $opt[ $pkey ] ) && array_key_exists( $campo, $opt[ $pkey ] ) && $uguali( $opt[ $pkey ][ $campo ], $v ) );
				}
			}
			t( "$pkey: nessun campo nuovo", isset( $opt[ $pkey ] ) && ! array_diff( array_keys( $opt[ $pkey ] ), array_keys( $voce ) ) );
		} else {
			$altre++;
			$ok = isset( $opt[ $pkey ] ) && array_keys( $opt[ $pkey ] ) === array_keys( $voce );
			foreach ( $voce as $campo => $v ) {
				$ok = $ok && $uguali( $opt[ $pkey ][ $campo ] ?? null, $v );
			}
			t( "$pkey identica al prima", $ok ); // JSON: 15.0 torna come 15, quindi confronto numerico
		}
	}
	t( 'altre voci controllate: 21', $altre === 21 );
}

sto_t_end();
