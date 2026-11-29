<?php
/**
 * STO-N52 — libreria minima per le prove, eseguite con `wp eval-file -` sullo staging.
 * Ogni file di prova comincia con: require getenv( 'HOME' ) . '/sto-n52-payload/test/_lib.php';
 * e finisce con: sto_t_end();
 * Nessuna prova parla con Zoho: stub_http() risponde a tutte le richieste HTTP.
 * Unica scrittura: il transient del token Zoho, cancellato all'inizio e alla fine.
 */
$GLOBALS['sto_t_fail'] = 0;
$GLOBALS['sto_t_pass'] = 0;
$GLOBALS['sto_t_end']  = false;
$GLOBALS['sto_calls']  = array();

function t( $nome, $ok ) {
	if ( $ok ) {
		$GLOBALS['sto_t_pass']++;
		echo "PASS $nome\n";
	} else {
		$GLOBALS['sto_t_fail']++;
		echo "FAIL $nome\n";
	}
}

/** Risponde a tutte le richieste HTTP: token Zoho finto, il resto da $fn( $url, $args ) → ['code' => int, 'body' => string]. */
function stub_http( callable $fn ) {
	if ( isset( $GLOBALS['sto_stub'] ) ) {
		remove_filter( 'pre_http_request', $GLOBALS['sto_stub'], 10 );
	}
	$GLOBALS['sto_calls'] = array();
	$GLOBALS['sto_stub']  = function ( $pre, $args, $url ) use ( $fn ) {
		$GLOBALS['sto_calls'][] = array( 'url' => $url, 'args' => $args );
		$r = ( strpos( $url, 'accounts.zoho.eu/oauth/v2/token' ) !== false )
			? array( 'code' => 200, 'body' => '{"access_token":"tok-test"}' )
			: $fn( $url, $args );
		return array(
			'headers'  => array(),
			'body'     => $r['body'],
			'response' => array( 'code' => $r['code'], 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	};
	add_filter( 'pre_http_request', $GLOBALS['sto_stub'], 10, 3 );
}

function calls_to( $pezzo_url ) {
	return count( array_filter( $GLOBALS['sto_calls'], function ( $c ) use ( $pezzo_url ) {
		return strpos( $c['url'], $pezzo_url ) !== false;
	} ) );
}

function sto_t_reset_token() {
	if ( class_exists( 'SterlinaOro_Zoho_CRM' ) ) {
		delete_transient( SterlinaOro_Zoho_CRM::TOKEN_TRANSIENT );
	}
}

function sto_t_end() {
	$GLOBALS['sto_t_end'] = true;
}

sto_t_reset_token();
register_shutdown_function( function () {
	sto_t_reset_token();
	$e = error_get_last();
	$fatale = $e && in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true );
	if ( $fatale ) {
		echo 'ERRORE FATALE: ' . $e['message'] . "\n";
	}
	$ok = ! $fatale && $GLOBALS['sto_t_end'] && $GLOBALS['sto_t_fail'] === 0;
	echo ( $ok ? 'ESITO: OK' : 'ESITO: FALLITO' ) . ' (' . $GLOBALS['sto_t_pass'] . ' ok, ' . $GLOBALS['sto_t_fail'] . " falliti)\n";
} );
