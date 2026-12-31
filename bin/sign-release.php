<?php
// Writes release.json and release.json.sig next to a built package.
// Usage: RELEASE_SIGNING_KEY=<base64 secret key> php bin/sign-release.php <version> <zip>

if ( $argc < 3 ) {
	fwrite( STDERR, "Usage: php bin/sign-release.php <version> <zip>\n" );
	exit( 1 );
}

list( , $version, $zip ) = $argv;
$secret                  = base64_decode( (string) getenv( 'RELEASE_SIGNING_KEY' ), true );

if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) || ! is_file( $zip ) ) {
	fwrite( STDERR, "Invalid version or package.\n" );
	exit( 1 );
}

if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "RELEASE_SIGNING_KEY is missing or not a base64 Ed25519 secret key.\n" );
	exit( 1 );
}

$manifest = json_encode(
	array(
		'version'    => $version,
		'zip_sha256' => hash_file( 'sha256', $zip ),
	),
	JSON_UNESCAPED_SLASHES
);

// A release signed with another key would never be offered by installed plugins, without any visible error.
require __DIR__ . '/../src/Updater/Verifier.php';
if ( ! hash_equals( WpAuditReader\Updater\Verifier::PUBLIC_KEY, base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret ) ) ) ) {
	fwrite( STDERR, "RELEASE_SIGNING_KEY does not belong to Updater\\Verifier::PUBLIC_KEY.\n" );
	exit( 1 );
}

$dir = dirname( $zip );
file_put_contents( $dir . '/release.json', $manifest );
file_put_contents( $dir . '/release.json.sig', base64_encode( sodium_crypto_sign_detached( $manifest, $secret ) ) );

fwrite( STDOUT, "Signed release.json for $version\n" );
