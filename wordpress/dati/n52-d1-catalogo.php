<?php
/**
 * STO-N52 D1 — corregge i dati sbagliati di 3 monete nell'opzione sterlinaoro_catalog_coins.
 * Senza argomenti: dry-run (stampa «ora → nuovo», salva lo stato «prima» se non esiste ancora).
 * Con `apply`: update_option solo sui campi della tabella, poi rilettura.
 * Uso: ssh … 'cd ~/www/<sito>/public_html && wp eval-file - [apply]' < wordpress/dati/n52-d1-catalogo.php
 * Non tocca sterlinaoro_custom_spreads. Rifiuta di girare su host diversi da staging27 e www.sterlinaoro.it.
 */
$host = wp_parse_url( home_url(), PHP_URL_HOST );
if ( ! in_array( $host, array( 'www.staging27.sterlinaoro.it', 'www.sterlinaoro.it' ), true ) ) {
	echo "RIFIUTATO: host non ammesso ($host)\n";
	return;
}
$apply = isset( $args ) && in_array( 'apply', (array) $args, true );
echo "Sito: $host — modo: " . ( $apply ? 'APPLY' : 'dry-run' ) . "\n";

$nuovi = array(
	'marengo_austriaco' => array( 'peso_g' => '6,452 g', 'peso_ozt' => '0,2074 ozt', 'oro_g' => '5,806 g', 'oro_ozt' => '0,1867 ozt' ),
	'britannia_100'     => array( 'grams_fine' => 31.1035 ),
	'usd_50_eagle'      => array( 'grams_fine' => 31.1035, 'peso_g' => '33,931 g', 'peso_ozt' => '1,0909 ozt',
		'titolo_lega' => '916²⁄₃ (22 kt)', 'oro_g' => '31,103 g', 'oro_ozt' => '1,0000 ozt' ),
);

$opt = get_option( 'sterlinaoro_catalog_coins' );
if ( ! is_array( $opt ) ) {
	echo "ERRORE: opzione sterlinaoro_catalog_coins assente o non valida\n";
	return;
}
foreach ( array_keys( $nuovi ) as $pkey ) {
	if ( ! isset( $opt[ $pkey ] ) ) {
		echo "ERRORE: voce $pkey non trovata, nessuna modifica\n";
		return;
	}
}

$dir  = getenv( 'HOME' ) . '/sto-n52-payload';
$snap = "$dir/catalogo-prima-$host.json";
if ( file_exists( $snap ) ) {
	echo "Snapshot «prima» già presente, non sovrascritto: $snap\n";
} else {
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0700, true );
	}
	$ok = file_put_contents( $snap, wp_json_encode( $opt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	if ( false === $ok ) {
		echo "ERRORE: impossibile salvare lo snapshot $snap, nessuna modifica\n";
		return;
	}
	echo "Snapshot «prima» salvato: $snap\n";
}

$fmt   = function ( $v ) { return is_float( $v ) ? rtrim( rtrim( number_format( $v, 6, '.', '' ), '0' ), '.' ) : (string) $v; };
$nuovo = $opt;
foreach ( $nuovi as $pkey => $campi ) {
	foreach ( $campi as $campo => $v ) {
		echo sprintf( "%s.%s: %s → %s\n", $pkey, $campo, $fmt( $opt[ $pkey ][ $campo ] ?? '(assente)' ), $fmt( $v ) );
		$nuovo[ $pkey ][ $campo ] = $v;
	}
}

if ( ! $apply ) {
	echo "Dry-run: nessuna modifica. Per applicare: aggiungere `apply`.\n";
	return;
}
update_option( 'sterlinaoro_catalog_coins', $nuovo );
$dopo = get_option( 'sterlinaoro_catalog_coins' );
$ko   = 0;
foreach ( $nuovi as $pkey => $campi ) {
	foreach ( $campi as $campo => $v ) {
		$r = $dopo[ $pkey ][ $campo ] ?? null;
		$bene = is_float( $v ) ? ( is_numeric( $r ) && abs( (float) $r - $v ) < 1e-9 ) : ( $r === $v );
		if ( ! $bene ) {
			$ko++;
			echo "KO dopo rilettura: $pkey.$campo\n";
		}
	}
}
echo $ko ? "APPLY con $ko campi non corretti\n" : "Applicato e riletto: tutti i campi corretti.\n";
