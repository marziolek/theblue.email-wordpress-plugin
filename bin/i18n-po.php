<?php
/**
 * Builds languages/theblue-email-forms-{locale}.po from the .pot and a table
 * of translations (bin/i18n/{locale}.json: msgid, or "context\u0004msgid", to
 * the translation, or a list of plural forms). Translations already in the
 * .po are kept unless the table has the string. The .po files are not
 * shipped: they are imported into translate.wordpress.org.
 *
 *   php bin/i18n-po.php pl_PL de_DE es_ES      build the files
 *   php bin/i18n-po.php --missing pl_PL        list strings with no translation
 *
 * Then: wp i18n make-mo languages && wp i18n make-json languages --no-purge
 *
 * @package TheBlueEmail\Forms
 */

declare(strict_types=1);

const PLURALS = array(
	'pl_PL' => 'nplurals=3; plural=(n==1 ? 0 : n%10>=2 && n%10<=4 && (n%100<12 || n%100>14) ? 1 : 2);',
	'de_DE' => 'nplurals=2; plural=(n != 1);',
	'es_ES' => 'nplurals=2; plural=(n != 1);',
);

$root    = dirname( __DIR__ );
$args    = array_slice( $argv, 1 );
$missing = in_array( '--missing', $args, true );
$locales = array_values( array_diff( $args, array( '--missing' ) ) );

/**
 * Entries of a .po or .pot file.
 *
 * @return array<string, array{comments: string[], ctxt: ?string, id: string, plural: ?string, str: string[]}>
 */
function read_po( string $file ): array {
	if ( ! is_file( $file ) ) {
		return array();
	}
	$entries = array();
	foreach ( preg_split( "/\R\R+/", trim( (string) file_get_contents( $file ) ) ) as $block ) {
		$e    = array( 'comments' => array(), 'ctxt' => null, 'id' => null, 'plural' => null, 'str' => array() );
		$last = null;
		foreach ( preg_split( '/\R/', $block ) as $line ) {
			if ( str_starts_with( $line, '#' ) ) {
				$e['comments'][] = $line;
			} elseif ( preg_match( '/^(msgctxt|msgid_plural|msgid|msgstr(?:\[(\d+)\])?) (".*")$/', $line, $m ) ) {
				$last = array( $m[1], $m[2] ?? '' );
				set_part( $e, $last, unquote( $m[3] ) );
			} elseif ( preg_match( '/^(".*")$/', $line, $m ) && null !== $last ) {
				set_part( $e, $last, unquote( $m[1] ), true );
			}
		}
		if ( null === $e['id'] ) {
			continue;
		}
		$entries[ key_of( $e['ctxt'], $e['id'] ) ] = $e;
	}
	return $entries;
}

function set_part( array &$e, array $part, string $text, bool $append = false ): void {
	[ $name, $index ] = $part;
	if ( 'msgctxt' === $name ) {
		$e['ctxt'] = ( $append ? $e['ctxt'] : '' ) . $text;
	} elseif ( 'msgid' === $name ) {
		$e['id'] = ( $append ? $e['id'] : '' ) . $text;
	} elseif ( 'msgid_plural' === $name ) {
		$e['plural'] = ( $append ? $e['plural'] : '' ) . $text;
	} else {
		$i              = '' === $index ? 0 : (int) $index;
		$e['str'][ $i ] = ( $append ? ( $e['str'][ $i ] ?? '' ) : '' ) . $text;
	}
}

function unquote( string $q ): string {
	return stripcslashes( substr( $q, 1, -1 ) );
}

function quote( string $s ): string {
	return '"' . addcslashes( $s, "\"\\\n\t" ) . '"';
}

function key_of( ?string $ctxt, string $id ): string {
	return null === $ctxt ? $id : $ctxt . "\x04" . $id;
}

$pot = read_po( $root . '/languages/theblue-email-forms.pot' );
unset( $pot[''] );

foreach ( $locales as $locale ) {
	if ( ! isset( PLURALS[ $locale ] ) ) {
		fwrite( STDERR, "Unknown locale $locale\n" );
		exit( 1 );
	}
	$po_file = $root . "/languages/theblue-email-forms-$locale.po";
	$old     = read_po( $po_file );
	$table   = is_file( $root . "/bin/i18n/$locale.json" ) ? json_decode( (string) file_get_contents( $root . "/bin/i18n/$locale.json" ), true, 512, JSON_THROW_ON_ERROR ) : array();
	$nplural = (int) preg_replace( '/\D.*/s', '', substr( PLURALS[ $locale ], 9 ) );
	$out     = array();
	$todo    = array();

	foreach ( $pot as $key => $e ) {
		$t = $table[ $key ] ?? null;
		if ( null === $t && isset( $old[ $key ] ) && '' !== implode( '', $old[ $key ]['str'] ) ) {
			$t = null === $e['plural'] ? $old[ $key ]['str'][0] : $old[ $key ]['str'];
		}
		if ( null === $t ) {
			$todo[] = $key;
		}
		if ( long_dash( $t ) ) {
			fwrite( STDERR, "$locale: long dash in the translation of: $key\n" );
			exit( 1 );
		}

		$lines = $e['comments'];
		if ( null !== $e['ctxt'] ) {
			$lines[] = 'msgctxt ' . quote( $e['ctxt'] );
		}
		$lines[] = 'msgid ' . quote( $e['id'] );
		if ( null !== $e['plural'] ) {
			$lines[] = 'msgid_plural ' . quote( $e['plural'] );
			for ( $i = 0; $i < $nplural; $i++ ) {
				$lines[] = "msgstr[$i] " . quote( is_array( $t ) ? (string) ( $t[ $i ] ?? '' ) : '' );
			}
		} else {
			$lines[] = 'msgstr ' . quote( is_string( $t ) ? $t : '' );
		}
		$out[] = implode( "\n", $lines );
	}

	if ( $missing ) {
		echo json_encode( array_fill_keys( $todo, '' ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
		continue;
	}

	$version = preg_match( '/Version:\s+(\S+)/', (string) file_get_contents( $root . '/theblue-email-forms.php' ), $m ) ? $m[1] : '';
	$header  = implode(
		"\n",
		array(
			'msgid ""',
			'msgstr ""',
			quote( "Project-Id-Version: theblue.email Forms $version\n" ),
			quote( "Report-Msgid-Bugs-To: https://wordpress.org/support/plugin/theblue-email-forms\n" ),
			quote( "MIME-Version: 1.0\n" ),
			quote( "Content-Type: text/plain; charset=UTF-8\n" ),
			quote( "Content-Transfer-Encoding: 8bit\n" ),
			quote( 'PO-Revision-Date: ' . gmdate( 'Y-m-d H:i' ) . "+0000\n" ),
			quote( "X-Domain: theblue-email-forms\n" ),
			quote( "Language: $locale\n" ),
			quote( 'Plural-Forms: ' . PLURALS[ $locale ] . "\n" ),
		)
	);

	file_put_contents( $po_file, $header . "\n\n" . implode( "\n\n", $out ) . "\n" );
	printf( "%s: %d strings, %d untranslated\n", $locale, count( $pot ), count( $todo ) );
}

/**
 * Whether a translation holds a long dash (owner's rule: plain hyphens only).
 *
 * @param mixed $t The translation.
 */
function long_dash( $t ): bool {
	foreach ( (array) $t as $s ) {
		if ( is_string( $s ) && preg_match( '/[\x{2013}\x{2014}]/u', $s ) ) {
			return true;
		}
	}
	return false;
}
