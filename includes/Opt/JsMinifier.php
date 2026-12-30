<?php
/**
 * Conservative, ASI-safe O(N) lexical JavaScript minifier (zero external dependencies).
 *
 * Guarantees:
 *  - Preserves single/double-quoted strings, nested template literals (`...${...}...`),
 *    and RegExp literals (/pattern/flags including [...] character classes) verbatim.
 *  - Strips // single-line comments and /* block comments * / (emitting \n when a block
 *    comment spans lines to preserve Automatic Semicolon Insertion).
 *  - Removes indentation, blank lines, and redundant spaces around unambiguous operators
 *    while NEVER collapsing `+ +`, `- -`, `/ /`, `/ *`, identifier boundaries, or
 *    ASI-sensitive line breaks (only drops newlines directly after `;`, `,`, `{`).
 *  - Fails open: returns original code untouched on any malformed/unclosed literal.
 *
 * @package FeatherCache
 */

namespace FeatherCache\Opt;

defined( 'ABSPATH' ) || exit;

final class JsMinifier {

	/** Keywords after which a `/` begins a RegExp literal rather than division. */
	const REGEX_KEYWORDS = array(
		'return'     => true,
		'case'       => true,
		'throw'      => true,
		'in'         => true,
		'instanceof' => true,
		'typeof'     => true,
		'void'       => true,
		'delete'     => true,
		'new'        => true,
		'do'         => true,
		'else'       => true,
		'of'         => true,
		'yield'      => true,
		'await'      => true,
	);

	/** Punctuation characters after which `/` begins a RegExp literal. */
	const REGEX_PREV_CHARS = array(
		'(' => true,
		'[' => true,
		'{' => true,
		',' => true,
		';' => true,
		':' => true,
		'?' => true,
		'=' => true,
		'!' => true,
		'&' => true,
		'|' => true,
		'^' => true,
		'~' => true,
		'+' => true,
		'-' => true,
		'*' => true,
		'%' => true,
		'<' => true,
		'>' => true,
	);

	/** Punctuation around which horizontal whitespace is safe to omit (with pair guards). */
	const SAFE_TIGHT_PUNCT = array(
		'=' => true,
		',' => true,
		';' => true,
		':' => true,
		'{' => true,
		'}' => true,
		'(' => true,
		')' => true,
		'[' => true,
		']' => true,
		'?' => true,
		'<' => true,
		'>' => true,
		'|' => true,
		'&' => true,
		'!' => true,
		'^' => true,
		'*' => true,
		'%' => true,
	);

	/**
	 * Minify JavaScript conservatively without risking ASI or literal corruption.
	 */
	public static function minify( string $code ): string {
		$len = strlen( $code );
		if ( $len < 32 ) {
			return $code;
		}

		// Normalize CRLF/CR to LF and strip optional UTF-8 BOM.
		if ( 0 === strncmp( $code, "\xEF\xBB\xBF", 3 ) ) {
			$code = substr( $code, 3 );
			$len -= 3;
		}
		if ( false !== strpos( $code, "\r" ) ) {
			$code = str_replace( array( "\r\n", "\r" ), "\n", $code );
			$len  = strlen( $code );
		}

		$out           = '';
		$lastSig       = '';   // Last emitted non-whitespace character.
		$pendingSpace  = false;
		$pendingNl     = false;
		$canStartRegex = true;
		$depth         = 0;
		$tplStack      = array();
		$inTpl         = false;

		$flushWs = static function ( string $nextChar ) use ( &$out, &$lastSig, &$pendingSpace, &$pendingNl ): void {
			if ( '' === $out ) {
				$pendingSpace = false;
				$pendingNl    = false;
				return;
			}
			if ( $pendingNl ) {
				// Only drop a newline when the previous token mathematically cannot trigger ASI
				// (statement terminator `;`, continuation `,`, or block opener `{`) AND next isn't dangerous.
				if ( ( ';' === $lastSig || ',' === $lastSig || '{' === $lastSig )
					&& '' !== $nextChar
					&& ! self::needsSeparator( $lastSig, $nextChar )
				) {
					$pendingNl    = false;
					$pendingSpace = false;
					return;
				}
				$out         .= "\n";
				$pendingNl    = false;
				$pendingSpace = false;
				return;
			}
			if ( $pendingSpace ) {
				if ( '' !== $nextChar && self::needsSeparator( $lastSig, $nextChar ) ) {
					$out .= ' ';
				}
				$pendingSpace = false;
			}
		};

		for ( $i = 0; $i < $len; $i++ ) {
			$c    = $code[ $i ];
			$next = ( $i + 1 < $len ) ? $code[ $i + 1 ] : '';

			// Inside template literal raw text segment `...`
			if ( $inTpl ) {
				if ( '\\' === $c && $i + 1 < $len ) {
					$out .= $c . $next;
					$i++;
					continue;
				}
				if ( '`' === $c ) {
					$inTpl         = false;
					$canStartRegex = false;
					$out          .= '`';
					$lastSig       = '`';
					continue;
				}
				if ( '$' === $c && '{' === $next ) {
					$inTpl         = false;
					$canStartRegex = true;
					$tplStack[]    = $depth;
					$depth++;
					$out          .= '${';
					$lastSig       = '{';
					$i++;
					continue;
				}
				$out .= $c;
				continue;
			}

			// Horizontal whitespace.
			if ( ' ' === $c || "\t" === $c || "\f" === $c || "\v" === $c ) {
				$pendingSpace = true;
				continue;
			}

			// Newline.
			if ( "\n" === $c ) {
				$pendingNl = true;
				continue;
			}

			// Single-line comment // ...
			if ( '/' === $c && '/' === $next ) {
				$i += 2;
				while ( $i < $len && "\n" !== $code[ $i ] ) {
					$i++;
				}
				$pendingNl = true;
				continue;
			}

			// Block comment /* ... */
			if ( '/' === $c && '*' === $next ) {
				$hasNl  = false;
				$closed = false;
				$i     += 2;
				while ( $i + 1 < $len ) {
					if ( "\n" === $code[ $i ] ) {
						$hasNl = true;
					}
					if ( '*' === $code[ $i ] && '/' === $code[ $i + 1 ] ) {
						$closed = true;
						$i++;
						break;
					}
					$i++;
				}
				if ( ! $closed ) {
					// Malformed unclosed block comment: fail open.
					return $code;
				}
				if ( $hasNl ) {
					$pendingNl = true;
				} else {
					$pendingSpace = true;
				}
				continue;
			}

			// Quoted string '...' or "..."
			if ( "'" === $c || '"' === $c ) {
				$flushWs( $c );
				$quote  = $c;
				$start  = $i;
				$closed = false;
				$i++;
				while ( $i < $len ) {
					$sc = $code[ $i ];
					if ( '\\' === $sc && $i + 1 < $len ) {
						$i += 2;
						continue;
					}
					if ( $sc === $quote ) {
						$closed = true;
						break;
					}
					if ( "\n" === $sc ) {
						// Unescaped newline in classic string: fail open.
						return $code;
					}
					$i++;
				}
				if ( ! $closed ) {
					return $code;
				}
				$out          .= substr( $code, $start, $i - $start + 1 );
				$lastSig       = $quote;
				$canStartRegex = false;
				continue;
			}

			// Template literal start `
			if ( '`' === $c ) {
				$flushWs( '`' );
				$out    .= '`';
				$lastSig = '`';
				$inTpl   = true;
				continue;
			}

			// RegExp literal /pattern/flags
			if ( '/' === $c && $canStartRegex ) {
				$j       = $i + 1;
				$inClass = false;
				$closed  = false;
				while ( $j < $len ) {
					$rc = $code[ $j ];
					if ( "\n" === $rc ) {
						break;
					}
					if ( '\\' === $rc && $j + 1 < $len ) {
						$j += 2;
						continue;
					}
					if ( '[' === $rc ) {
						$inClass = true;
					} elseif ( ']' === $rc ) {
						$inClass = false;
					} elseif ( '/' === $rc && ! $inClass ) {
						$closed = true;
						$j++;
						while ( $j < $len && ctype_alpha( $code[ $j ] ) ) {
							$j++;
						}
						break;
					}
					$j++;
				}
				if ( $closed ) {
					$flushWs( '/' );
					$out          .= substr( $code, $i, $j - $i );
					$lastSig       = $code[ $j - 1 ];
					$canStartRegex = false;
					$i             = $j - 1;
					continue;
				}
			}

			// Identifier or keyword (needed to update $canStartRegex accurately, e.g. `return /foo/`).
			if ( ctype_alpha( $c ) || '_' === $c || '$' === $c ) {
				$flushWs( $c );
				$wStart = $i;
				$i++;
				while ( $i < $len && ( ctype_alnum( $code[ $i ] ) || '_' === $code[ $i ] || '$' === $code[ $i ] ) ) {
					$i++;
				}
				$word          = substr( $code, $wStart, $i - $wStart );
				$out          .= $word;
				$lastSig       = $word[ strlen( $word ) - 1 ];
				$canStartRegex = isset( self::REGEX_KEYWORDS[ $word ] );
				$i--;
				continue;
			}

			// Number literal (keep contiguous digits/decimals intact).
			if ( ctype_digit( $c ) ) {
				$flushWs( $c );
				$nStart = $i;
				$i++;
				while ( $i < $len && ( ctype_alnum( $code[ $i ] ) || '.' === $code[ $i ] || '_' === $code[ $i ] ) ) {
					$i++;
				}
				$num           = substr( $code, $nStart, $i - $nStart );
				$out          .= $num;
				$lastSig       = $num[ strlen( $num ) - 1 ];
				$canStartRegex = false;
				$i--;
				continue;
			}

			// Braces & template expression closing `}`
			if ( '{' === $c ) {
				$flushWs( '{' );
				$depth++;
				$out          .= '{';
				$lastSig       = '{';
				$canStartRegex = true;
				continue;
			}
			if ( '}' === $c ) {
				$flushWs( '}' );
				if ( $depth > 0 ) {
					$depth--;
				}
				$out    .= '}';
				$lastSig = '}';
				if ( ! empty( $tplStack ) && end( $tplStack ) === $depth ) {
					array_pop( $tplStack );
					$inTpl = true;
				} else {
					$canStartRegex = true;
				}
				continue;
			}

			// All other single punctuation / operator characters.
			$flushWs( $c );
			$out    .= $c;
			$lastSig = $c;
			if ( isset( self::REGEX_PREV_CHARS[ $c ] ) ) {
				$canStartRegex = true;
			} elseif ( ')' === $c || ']' === $c || '.' === $c ) {
				$canStartRegex = false;
			}
		}

		// Fail-open if ended inside an unclosed template literal.
		if ( $inTpl ) {
			return $code;
		}

		return trim( $out );
	}

	/**
	 * Determine whether a space MUST be preserved between `$prev` and `$next` tokens.
	 */
	private static function needsSeparator( string $prev, string $next ): bool {
		if ( '' === $prev || '' === $next ) {
			return false;
		}
		// Never merge `+ +` / `+ ++` / `- -` / `- --` / `/ /` / `/ *` / `< !--`.
		if ( ( '+' === $prev && '+' === $next )
			|| ( '-' === $prev && '-' === $next )
			|| ( '/' === $prev && ( '/' === $next || '*' === $next ) )
			|| ( '<' === $prev && '!' === $next )
		) {
			return true;
		}
		// Preserve space around `+`, `-`, `/` unless paired with unambiguous tight punctuation.
		if ( '+' === $prev || '-' === $prev || '/' === $prev ) {
			return ! isset( self::SAFE_TIGHT_PUNCT[ $next ] );
		}
		if ( '+' === $next || '-' === $next || '/' === $next ) {
			return ! isset( self::SAFE_TIGHT_PUNCT[ $prev ] );
		}
		// Two identifier/number/Unicode word chars MUST remain separated (`var x`, `return 1`, `in obj`).
		$prevWord = ( ctype_alnum( $prev ) || '_' === $prev || '$' === $prev || ord( $prev ) >= 128 );
		$nextWord = ( ctype_alnum( $next ) || '_' === $next || '$' === $next || ord( $next ) >= 128 );
		if ( $prevWord && $nextWord ) {
			return true;
		}
		// Keep space between `.` and digits or word chars where `1 .toString()` could occur.
		if ( $prevWord && '.' === $next ) {
			return true;
		}
		if ( isset( self::SAFE_TIGHT_PUNCT[ $prev ] ) || isset( self::SAFE_TIGHT_PUNCT[ $next ] ) ) {
			return false;
		}
		return false;
	}
}
