<?php
/**
 * STO-N52 D4 — prova del fallback dell'immagine nel catalogo per l'app (stessa regola del tema del sito).
 * Sullo staging: ssh … 'cd ~/www/staging27.sterlinaoro.it/public_html && wp eval-file -' < wordpress/test/test-d4-catalogo-immagini.php
 * In locale (senza WordPress): php wordpress/test/run-local.php test-d4-catalogo-immagini.php
 * Sola lettura: il resolver reale si prova solo sulla firma; la logica si prova con resolver finti.
 */
require getenv( 'HOME' ) . '/sto-n52-payload/test/_lib.php';

$moneta = function ( array $extra = array() ) {
	return array_merge( array( 'pkey' => 'k', 'nome' => 'N', 'peso_g' => '1 g', 'titolo_lega' => '900', 'grams_fine' => 1, 'sort_order' => 1 ), $extra );
};
$img = function ( array $cat, $resolver = null ) {
	$p = sto_app_catalogo_payload( $cat, $resolver );
	return $p['monete'][0]['img_url'];
};

$viste = array();
$res   = function ( $url_btn ) use ( &$viste ) {
	$viste[] = $url_btn;
	return 'https://sito/img-' . trim( $url_btn, '/' ) . '.jpg';
};

t( 'img_url vuoto + url_btn: usa il resolver', $img( array( $moneta( array( 'img_url' => '', 'url_btn' => '/monete-d-oro/20-dollari-oro/' ) ) ), $res ) === 'https://sito/img-monete-d-oro/20-dollari-oro.jpg' );
t( 'img_url assente + url_btn: usa il resolver', $img( array( $moneta( array( 'url_btn' => '/a/' ) ) ), $res ) === 'https://sito/img-a.jpg' );
t( 'il resolver riceve url_btn esatto', end( $viste ) === '/a/' );

$viste = array();
t( 'img_url manuale vince', $img( array( $moneta( array( 'img_url' => 'https://x/m.png', 'url_btn' => '/a/' ) ) ), $res ) === 'https://x/m.png' );
t( 'img_url manuale: resolver non chiamato', $viste === array() );
t( 'img_url solo spazi = vuoto', $img( array( $moneta( array( 'img_url' => "  \t", 'url_btn' => '/b/' ) ) ), $res ) === 'https://sito/img-b.jpg' );
t( 'senza resolver: stringa vuota', $img( array( $moneta( array( 'url_btn' => '/a/' ) ) ) ) === '' );
t( 'resolver che restituisce stringa vuota', $img( array( $moneta( array( 'url_btn' => '/a/' ) ) ), function () { return ''; } ) === '' );
t( 'resolver che restituisce false', $img( array( $moneta( array( 'url_btn' => '/a/' ) ) ), function () { return false; } ) === '' );

$viste = array();
t( 'senza url_btn: vuoto', $img( array( $moneta() ), $res ) === '' );
t( 'url_btn vuoto: vuoto', $img( array( $moneta( array( 'url_btn' => '' ) ) ), $res ) === '' );
t( 'senza url_btn: resolver non chiamato', $viste === array() );

$a = sto_app_catalogo_payload( array( $moneta( array( 'url_btn' => '/a/' ) ) ), function () { return 'u1'; } );
$b = sto_app_catalogo_payload( array( $moneta( array( 'url_btn' => '/a/' ) ) ), function () { return 'u2'; } );
t( 'versione cambia se cambia l\'immagine', $a['versione'] !== $b['versione'] );
t( 'versione = md5 delle monete con immagini', $a['versione'] === md5( wp_json_encode( $a['monete'] ) ) );

t( 'resolver reale definito', function_exists( 'sto_app_immagine_pagina' ) );

sto_t_end();
