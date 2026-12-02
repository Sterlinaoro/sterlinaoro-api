<?php
/**
 * Esecuzione locale (senza WordPress) delle prove che usano solo funzioni pure del mu-plugin.
 * Uso: php wordpress/test/run-local.php <file-di-prova.php>
 * Definisce ABSPATH e stub minimi, carica il mu-plugin e la libreria, poi la prova.
 * Se HOME non contiene sto-n52-payload/test/_lib.php, usa quella del repo.
 */
define( 'ABSPATH', __DIR__ );
function wp_json_encode( $v ) { return json_encode( $v ); }
function add_action( $h, $cb ) {}
require __DIR__ . '/../wp-content/mu-plugins/sto-app-catalogo.php';
$tmp = sys_get_temp_dir() . '/sto-local-home';
@mkdir( $tmp . '/sto-n52-payload/test', 0777, true );
copy( __DIR__ . '/_lib.php', $tmp . '/sto-n52-payload/test/_lib.php' );
putenv( 'HOME=' . $tmp );
require __DIR__ . '/' . basename( $argv[1] );
