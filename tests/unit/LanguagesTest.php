<?php
/**
 * Translations shipped with the plugin.
 *
 * @package WpAuditReader
 */

use PHPUnit\Framework\TestCase;

/**
 * Keeps the template, the .po files and the compiled .mo files in step with the code.
 */
final class LanguagesTest extends TestCase {

	private const LOCALES   = array( 'cs_CZ', 'de_DE', 'es_ES', 'fr_FR', 'it_IT', 'nl_NL', 'pl_PL', 'pt_BR', 'sk_SK' );
	private const FUNCTIONS = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );

	/**
	 * Every text in the code is in the template.
	 */
	public function test_template_holds_every_text_of_the_code(): void {
		$template = array_keys( self::entries( 'wp-audit-reader.pot' ) );
		$texts    = self::texts_in_code();

		$this->assertGreaterThan( 80, count( $texts ) );
		$this->assertSame( array(), array_values( array_diff( $texts, $template ) ), 'Regenerate languages/ as described in README.md.' );
	}

	/**
	 * Supported locales.
	 *
	 * @return array<string,array{string}>
	 */
	public function locales(): array {
		return array_combine(
			self::LOCALES,
			array_map(
				static function ( string $locale ): array {
					return array( $locale );
				},
				self::LOCALES
			)
		);
	}

	/**
	 * Every text is translated, keeps its placeholders, and the compiled file says the same.
	 *
	 * @dataProvider locales
	 *
	 * @param string $locale Locale.
	 */
	public function test_locale_is_complete( string $locale ): void {
		$template = array_keys( self::entries( 'wp-audit-reader.pot' ) );
		$entries  = self::entries( "wp-audit-reader-$locale.po" );

		$this->assertSame( $template, array_keys( $entries ) );

		foreach ( $entries as $source => $translation ) {
			$this->assertNotSame( '', $translation, $source );
			$this->assertSame( self::placeholders( $source ), self::placeholders( $translation ), $source );
		}

		$compiled = self::compiled( "wp-audit-reader-$locale.mo" );
		unset( $compiled[''] );
		ksort( $entries );
		ksort( $compiled );
		$this->assertSame( $entries, $compiled, 'Run wp i18n make-mo languages.' );
	}

	/**
	 * Literal texts passed to the translation functions.
	 *
	 * @return string[]
	 */
	private static function texts_in_code(): array {
		$texts = array();
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			$tokens = array_values(
				array_filter(
					token_get_all( (string) file_get_contents( $file->getPathname() ) ),
					static function ( $token ): bool {
						return ! is_array( $token ) || T_WHITESPACE !== $token[0];
					}
				)
			);

			foreach ( $tokens as $index => $token ) {
				if ( is_array( $token ) && T_STRING === $token[0] && in_array( $token[1], self::FUNCTIONS, true ) && is_array( $tokens[ $index + 2 ] ?? null ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $index + 2 ][0] ) {
					$texts[] = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $tokens[ $index + 2 ][1], 1, -1 ) );
				}
			}
		}

		return array_values( array_unique( $texts ) );
	}

	/**
	 * Source => translation pairs of a .po or .pot file, without the header.
	 *
	 * @param string $file File name.
	 * @return array<string,string>
	 */
	private static function entries( string $file ): array {
		$entries = array();
		preg_match_all( '~^msgid (".*")\nmsgstr (".*")$~m', self::read( $file ), $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$entries[ (string) json_decode( $match[1] ) ] = (string) json_decode( $match[2] );
		}
		unset( $entries[''] );

		return $entries;
	}

	/**
	 * Source => translation pairs of a compiled .mo file.
	 *
	 * @param string $file File name.
	 * @return array<string,string>
	 */
	private static function compiled( string $file ): array {
		$data    = self::read( $file );
		$entries = array();
		$header  = (array) unpack( 'Vmagic/Vrevision/Vcount/Vsources/Vtranslations', $data );

		self::assertSame( 0x950412de, $header['magic'] );

		for ( $i = 0; $i < $header['count']; $i++ ) {
			$source = (array) unpack( 'Vlength/Voffset', $data, $header['sources'] + 8 * $i );
			$target = (array) unpack( 'Vlength/Voffset', $data, $header['translations'] + 8 * $i );

			$entries[ substr( $data, $source['offset'], $source['length'] ) ] = substr( $data, $target['offset'], $target['length'] );
		}

		return $entries;
	}

	/**
	 * Sorted printf placeholders and the parts that must stay as they are.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function placeholders( string $text ): array {
		preg_match_all( '~%(?:\d+\$)?[sd]|&lt;tool&gt;|/\.well-known/|wp-config\.php|WPAR_[A-Z_]+~', $text, $matches );
		sort( $matches[0] );

		return $matches[0];
	}

	/**
	 * Content of a file in languages/.
	 *
	 * @param string $file File name.
	 */
	private static function read( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/' . $file );
	}
}
