<?php
/**
 * Reads an email message.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a raw message (RFC 5322 with MIME) into what the timeline needs: the people, the ids
 * that thread it, the date and a plain-text body without the quoted history. Attachment names
 * are kept, their contents are not. Plain PHP, so it can be tested without WordPress, and it
 * copes with a message cut short (the mailbox reads at most 256 KB of each).
 */
final class Mime {

	/**
	 * The longest body kept, in characters.
	 */
	public const MAX_TEXT = 20000;

	/**
	 * How deep nested parts are followed.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * Names mbstring lists that are transfer encodings, not charsets: a part labelled with one
	 * is left as it is.
	 */
	private const NOT_CHARSETS = array( 'base64', 'uuencode', 'html-entities', 'quoted-printable', 'qprint' );

	/**
	 * Parses a message.
	 *
	 * @param string $raw The message as received.
	 * @return array{subject: string, from: list<array{email: string, name: string}>, to: list<array{email: string, name: string}>, cc: list<array{email: string, name: string}>, message_id: string, in_reply_to: list<string>, references: list<string>, date: int, text: string, attachments: list<string>, skip: string}
	 */
	public static function parse( string $raw ): array {
		$raw                 = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		list( $head, $body ) = self::split( $raw );
		$headers             = self::headers( $head );
		$parts               = array(
			'plain'       => null,
			'html'        => null,
			'attachments' => array(),
		);
		self::walk( $headers, $body, $parts, 0 );

		$text = null !== $parts['plain'] ? $parts['plain'] : ( null !== $parts['html'] ? self::html_to_text( $parts['html'] ) : '' );
		$text = self::tidy( $text );
		$text = self::without_quotes( $text );
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			$text = rtrim( mb_substr( $text, 0, self::MAX_TEXT ) ) . '…';
		}

		$ids = self::ids( self::header( $headers, 'message-id' ) );
		return array(
			'subject'     => trim( self::decode_words( self::header( $headers, 'subject' ) ) ),
			'from'        => self::addresses( self::header( $headers, 'from' ) ),
			'to'          => self::addresses( implode( ',', $headers['to'] ?? array() ) ),
			'cc'          => self::addresses( implode( ',', $headers['cc'] ?? array() ) ),
			'message_id'  => $ids[0] ?? '',
			'in_reply_to' => self::ids( self::header( $headers, 'in-reply-to' ) ),
			'references'  => self::ids( self::header( $headers, 'references' ) ),
			'date'        => self::date( self::header( $headers, 'date' ) ),
			'text'        => $text,
			'attachments' => array_slice( array_values( array_unique( $parts['attachments'] ) ), 0, 20 ),
			'skip'        => self::skip_reason( $headers ),
		);
	}

	/**
	 * Why a message is not a conversation: auto (an automatic reply), bounce (a delivery
	 * report), bulk (a mailing list or bulk mail), or an empty string.
	 *
	 * @param array<string, list<string>> $headers Headers.
	 */
	public static function skip_reason( array $headers ): string {
		$type = strtolower( self::header( $headers, 'content-type' ) );
		$from = self::addresses( self::header( $headers, 'from' ) );
		$user = strtolower( (string) strstr( $from[0]['email'] ?? '', '@', true ) );
		if ( str_starts_with( $type, 'multipart/report' ) || in_array( $user, array( 'mailer-daemon', 'postmaster' ), true ) || '<>' === trim( self::header( $headers, 'return-path' ) ) ) {
			return 'bounce';
		}
		$auto = strtolower( trim( self::header( $headers, 'auto-submitted' ) ) );
		if ( ( '' !== $auto && 'no' !== $auto ) || isset( $headers['x-autoreply'] ) || isset( $headers['x-autorespond'] ) ) {
			return 'auto';
		}
		$precedence = strtolower( trim( self::header( $headers, 'precedence' ) ) );
		if ( 'auto_reply' === $precedence ) {
			return 'auto';
		}
		if ( in_array( $precedence, array( 'bulk', 'list', 'junk' ), true ) || isset( $headers['list-id'] ) || isset( $headers['list-unsubscribe'] ) ) {
			return 'bulk';
		}
		return '';
	}

	/**
	 * What a delivery report (RFC 3464) says, or null when the message is not a complete one:
	 * who it was about, and the Message-IDs of the email it is about.
	 *
	 * @param string $raw The raw message.
	 * @return array{recipients: list<array{email: string, action: string, status: string, diagnostic: string}>, message_ids: list<string>}|null
	 */
	public static function delivery_report( string $raw ): ?array {
		$raw                 = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		list( $head, $body ) = self::split( $raw );
		$headers             = self::headers( $head );
		list( $type )        = self::value_and_params( self::header( $headers, 'content-type' ) );
		if ( 'multipart/report' !== strtolower( $type ) ) {
			return null;
		}
		$report = array(
			'recipients'  => array(),
			'message_ids' => array(),
		);
		self::walk_report( $headers, $body, $report, 0 );
		return array() === $report['recipients'] || array() === $report['message_ids'] ? null : $report;
	}

	/**
	 * Collects a delivery report's status blocks and the original message's Message-ID.
	 *
	 * @param array<string, list<string>>                                                                                                                 $headers Part headers.
	 * @param string                                                                                                                                $body    Part body.
	 * @param array{recipients: list<array{email: string, action: string, status: string, diagnostic: string}>, message_ids: list<string>} $report  Collected so far.
	 * @param int                                                                                                                                   $depth   Nesting.
	 */
	private static function walk_report( array $headers, string $body, array &$report, int $depth ): void {
		list( $type, $params ) = self::value_and_params( self::header( $headers, 'content-type' ) );
		$type                  = strtolower( $type );
		if ( str_starts_with( $type, 'multipart/' ) ) {
			$boundary = (string) ( $params['boundary'] ?? '' );
			if ( '' === $boundary || $depth >= self::MAX_DEPTH ) {
				return;
			}
			foreach ( self::multipart( $body, $boundary ) as $chunk ) {
				list( $part_head, $part_body ) = self::split( $chunk );
				self::walk_report( self::headers( $part_head ), $part_body, $report, $depth + 1 );
			}
			return;
		}
		if ( ! in_array( $type, array( 'message/delivery-status', 'message/rfc822', 'text/rfc822-headers' ), true ) ) {
			return;
		}
		$content = str_replace( array( "\r\n", "\r" ), "\n", self::decode_body( $body, strtolower( trim( self::header( $headers, 'content-transfer-encoding' ) ) ) ) );
		if ( 'message/delivery-status' !== $type ) {
			$original = self::headers( self::split( $content )[0] );
			$id       = trim( self::header( $original, 'message-id' ), "<> \t" );
			if ( '' !== $id ) {
				$report['message_ids'][] = $id;
			}
			return;
		}
		foreach ( (array) preg_split( '/\n[ \t]*\n/', trim( $content ) ) as $block ) {
			$fields = self::headers( (string) $block );
			$to     = self::header( $fields, 'final-recipient' );
			if ( '' === $to ) {
				continue;
			}
			$address                = strpos( $to, ';' );
			$report['recipients'][] = array(
				'email'      => strtolower( trim( false === $address ? $to : substr( $to, $address + 1 ), "<> \t" ) ),
				'action'     => strtolower( trim( self::header( $fields, 'action' ) ) ),
				'status'     => trim( self::header( $fields, 'status' ) ),
				'diagnostic' => trim( self::header( $fields, 'diagnostic-code' ) ),
			);
		}
	}

	/**
	 * What one recipient's report means for that address. Only a report that the address
	 * itself is bad is a hard bounce: a refusal for another reason (5.7.x, a server that will
	 * not take mail from this sender) says nothing about the address, and must not stop email
	 * to a good one.
	 *
	 * @param string $action The report's Action field.
	 * @param string $status The report's Status field, such as 5.1.1.
	 * @return string bounce, soft_bounce, rejected, or empty for no failure.
	 */
	public static function report_outcome( string $action, string $status ): string {
		$action = strtolower( trim( $action ) );
		if ( '' !== $action && 'failed' !== $action ) {
			return '';
		}
		if ( 1 !== preg_match( '/^([245])\.(\d{1,3})\.(\d{1,3})$/', trim( $status ), $m ) ) {
			return 'failed' === $action ? 'rejected' : '';
		}
		if ( '2' === $m[1] ) {
			return '';
		}
		if ( '4' === $m[1] ) {
			return 'soft_bounce';
		}
		$class  = (int) $m[2];
		$detail = (int) $m[3];
		if ( 2 === $class && 2 === $detail ) {
			return 'soft_bounce';
		}
		if ( ( 1 === $class && ! in_array( $detail, array( 7, 8 ), true ) ) || ( 2 === $class && 1 === $detail ) ) {
			return 'bounce';
		}
		return 'rejected';
	}

	/**
	 * Splits headers from body at the first empty line.
	 *
	 * @param string $raw Message or part, with \n line ends.
	 * @return array{0: string, 1: string}
	 */
	private static function split( string $raw ): array {
		if ( str_starts_with( $raw, "\n" ) ) {
			return array( '', substr( $raw, 1 ) );
		}
		$at = strpos( $raw, "\n\n" );
		return false === $at ? array( $raw, '' ) : array( substr( $raw, 0, $at ), substr( $raw, $at + 2 ) );
	}

	/**
	 * Unfolds and indexes headers by lower-case name.
	 *
	 * @param string $head Header block.
	 * @return array<string, list<string>>
	 */
	public static function headers( string $head ): array {
		$head = (string) preg_replace( "/\n[ \t]+/", ' ', $head );
		$out  = array();
		foreach ( explode( "\n", $head ) as $line ) {
			$colon = strpos( $line, ':' );
			if ( false === $colon || 0 === $colon ) {
				continue;
			}
			$name = strtolower( trim( substr( $line, 0, $colon ) ) );
			if ( 1 !== preg_match( '/^[\x21-\x39\x3b-\x7e]+$/', $name ) ) {
				continue;
			}
			$out[ $name ][] = trim( substr( $line, $colon + 1 ) );
		}
		return $out;
	}

	/**
	 * The first value of a header, or an empty string.
	 *
	 * @param array<string, list<string>> $headers Headers.
	 * @param string                      $name    Lower-case name.
	 */
	private static function header( array $headers, string $name ): string {
		return (string) ( $headers[ $name ][0] ?? '' );
	}

	/**
	 * Follows the parts of a message, keeping the first plain and HTML bodies and the names
	 * of attachments.
	 *
	 * @param array<string, list<string>>                                              $headers Part headers.
	 * @param string                                                                   $body    Part body.
	 * @param array{plain: string|null, html: string|null, attachments: list<string>} $parts   Collected so far.
	 * @param int                                                                      $depth   Nesting.
	 */
	private static function walk( array $headers, string $body, array &$parts, int $depth ): void {
		list( $type, $params )                    = self::value_and_params( self::header( $headers, 'content-type' ) );
		$type                                     = '' === $type ? 'text/plain' : strtolower( $type );
		list( $disposition, $disposition_params ) = self::value_and_params( self::header( $headers, 'content-disposition' ) );
		$name                                     = (string) ( $disposition_params['filename'] ?? $params['name'] ?? '' );

		if ( str_starts_with( $type, 'multipart/' ) ) {
			$boundary = (string) ( $params['boundary'] ?? '' );
			if ( '' === $boundary || $depth >= self::MAX_DEPTH ) {
				return;
			}
			foreach ( self::multipart( $body, $boundary ) as $chunk ) {
				list( $part_head, $part_body ) = self::split( $chunk );
				self::walk( self::headers( $part_head ), $part_body, $parts, $depth + 1 );
			}
			return;
		}

		$attachment = 'attachment' === strtolower( $disposition ) || ( '' !== $name && 'inline' !== strtolower( $disposition ) ) || ! str_starts_with( $type, 'text/' );
		if ( $attachment ) {
			if ( '' !== $name ) {
				$parts['attachments'][] = mb_substr( self::decode_words( $name ), 0, 120 );
			} elseif ( 'message/rfc822' === $type ) {
				$parts['attachments'][] = 'message.eml';
			}
			return;
		}

		$content = self::to_utf8( self::decode_body( $body, strtolower( trim( self::header( $headers, 'content-transfer-encoding' ) ) ) ), (string) ( $params['charset'] ?? 'us-ascii' ) );
		if ( 'text/html' === $type ) {
			$parts['html'] = $parts['html'] ?? $content;
		} elseif ( 'text/plain' === $type ) {
			$parts['plain'] = $parts['plain'] ?? $content;
		}
	}

	/**
	 * The parts of a multipart body, without preamble and epilogue. A body cut short keeps
	 * the parts it has.
	 *
	 * @param string $body     Body.
	 * @param string $boundary Boundary.
	 * @return list<string>
	 */
	private static function multipart( string $body, string $boundary ): array {
		$pieces = preg_split( '/(?:^|\n)--' . preg_quote( $boundary, '/' ) . '((?:--)?)[ \t]*(?:\n|$)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $pieces ) || count( $pieces ) < 2 ) {
			return array();
		}
		$out = array();
		// The pieces alternate: content, then the "--" capture (empty or "--") of the marker
		// that ended it. The first content is the preamble.
		$count = count( $pieces );
		for ( $i = 1; $i < $count; $i += 2 ) {
			$closing = '--' === ( $pieces[ $i ] ?? '' );
			if ( $closing ) {
				break;
			}
			if ( isset( $pieces[ $i + 1 ] ) ) {
				$out[] = $pieces[ $i + 1 ];
			}
		}
		return $out;
	}

	/**
	 * Decodes a transfer encoding.
	 *
	 * @param string $body     Encoded body.
	 * @param string $encoding Lower-case Content-Transfer-Encoding.
	 */
	private static function decode_body( string $body, string $encoding ): string {
		if ( 'base64' === $encoding ) {
			$clean = (string) preg_replace( '/[^A-Za-z0-9+\/]/', '', $body );
			// The padding is gone, so a last group of 2 or 3 characters is real data. Only a
			// lone character holds no whole byte, and strict decoding would refuse it.
			$clean = 1 === strlen( $clean ) % 4 ? substr( $clean, 0, -1 ) : $clean;
			$out   = base64_decode( $clean, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- MIME transfer encoding.
			return false === $out ? '' : $out;
		}
		if ( 'quoted-printable' === $encoding ) {
			return quoted_printable_decode( (string) preg_replace( "/=[ \t]*\n/", '', $body ) );
		}
		return $body;
	}

	/**
	 * A header value and its parameters (RFC 2045, with RFC 2231 continuations and charsets).
	 *
	 * @param string $value Header value, e.g. text/plain; charset="utf-8".
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function value_and_params( string $value ): array {
		$pieces = self::split_outside_quotes( $value, ';' );
		$main   = trim( (string) array_shift( $pieces ) );
		$params = array();
		$parts  = array();
		foreach ( $pieces as $piece ) {
			$equals = strpos( $piece, '=' );
			if ( false === $equals ) {
				continue;
			}
			$key = strtolower( trim( substr( $piece, 0, $equals ) ) );
			$val = trim( substr( $piece, $equals + 1 ) );
			if ( strlen( $val ) >= 2 && '"' === $val[0] && '"' === substr( $val, -1 ) ) {
				$val = stripcslashes( substr( $val, 1, -1 ) );
			}
			if ( 1 === preg_match( '/^([a-z0-9_.-]+)\*(\d+)?(\*)?$/', $key, $m ) ) {
				$parts[ $m[1] ][ (int) ( $m[2] ?? 0 ) ] = array( $val, ! empty( $m[3] ) || ( ! isset( $m[2] ) || '' === $m[2] ) );
				continue;
			}
			$params[ $key ] = $val;
		}
		foreach ( $parts as $key => $sections ) {
			ksort( $sections );
			$charset = '';
			$joined  = '';
			foreach ( $sections as $index => $section ) {
				list( $val, $encoded ) = $section;
				if ( $encoded ) {
					if ( 0 === $index && 1 === preg_match( "/^([^']*)'[^']*'(.*)$/s", $val, $m ) ) {
						$charset = $m[1];
						$val     = $m[2];
					}
					$val = rawurldecode( $val );
				}
				$joined .= $val;
			}
			$params[ $key ] = '' === $charset ? $joined : self::to_utf8( $joined, $charset );
		}
		return array( $main, $params );
	}

	/**
	 * Splits on a separator outside double quotes and angle brackets.
	 *
	 * @param string $value     Text.
	 * @param string $separator One character.
	 * @return list<string>
	 */
	private static function split_outside_quotes( string $value, string $separator ): array {
		$out     = array();
		$current = '';
		$quoted  = false;
		$angle   = 0;
		$length  = strlen( $value );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $value[ $i ];
			if ( '\\' === $char && $quoted && $i + 1 < $length ) {
				$current .= $char . $value[ ++$i ];
				continue;
			}
			if ( '"' === $char ) {
				$quoted = ! $quoted;
			} elseif ( ! $quoted && '<' === $char ) {
				++$angle;
			} elseif ( ! $quoted && '>' === $char && $angle > 0 ) {
				--$angle;
			} elseif ( ! $quoted && 0 === $angle && $separator === $char ) {
				$out[]   = $current;
				$current = '';
				continue;
			}
			$current .= $char;
		}
		$out[] = $current;
		return $out;
	}

	/**
	 * Decodes RFC 2047 encoded words to UTF-8.
	 *
	 * @param string $value Header text.
	 */
	public static function decode_words( string $value ): string {
		// Space between two encoded words is not part of the text.
		$value = (string) preg_replace( '/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)/', '$1', $value );
		$value = (string) preg_replace_callback(
			'/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/',
			static function ( array $m ): string {
				$charset = (string) preg_replace( '/\*.*$/', '', $m[1] );
				if ( 'B' === strtoupper( $m[2] ) ) {
					$bytes = base64_decode( $m[3] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- RFC 2047 encoded word.
				} else {
					$bytes = quoted_printable_decode( str_replace( '_', ' ', $m[3] ) );
				}
				return self::to_utf8( (string) $bytes, $charset );
			},
			$value
		);
		return self::to_utf8( $value, 'utf-8' );
	}

	/**
	 * Converts text to valid UTF-8 from a declared charset.
	 *
	 * @param string $text    Bytes.
	 * @param string $charset Declared charset.
	 */
	public static function to_utf8( string $text, string $charset ): string {
		$charset = strtolower( trim( $charset, " \t\"'" ) );
		if ( in_array( $charset, array( '', 'utf-8', 'utf8', 'us-ascii', 'ascii' ), true ) ) {
			if ( mb_check_encoding( $text, 'UTF-8' ) ) {
				return $text;
			}
			// Mislabelled mail is almost always Windows-1252.
			$charset = 'windows-1252';
		}
		if ( in_array( $charset, array( 'iso-8859-1', 'latin1', 'latin-1' ), true ) ) {
			// Mail labelled ISO-8859-1 often uses Windows-1252's extra characters.
			$charset = 'windows-1252';
		}
		$converted = false;
		if ( self::mb_knows( $charset ) ) {
			$converted = @mb_convert_encoding( $text, 'UTF-8', $charset ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unknown charset in someone else's email must not raise a warning.
		} elseif ( function_exists( 'iconv' ) ) {
			$converted = @iconv( $charset, 'UTF-8//IGNORE', $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
		}
		if ( ! is_string( $converted ) ) {
			$converted = $text;
		}
		return mb_scrub( $converted, 'UTF-8' );
	}

	/**
	 * Whether mbstring knows a charset.
	 *
	 * @param string $charset Lower-case charset.
	 */
	private static function mb_knows( string $charset ): bool {
		static $known = null;
		if ( null === $known ) {
			$known = array();
			foreach ( mb_list_encodings() as $encoding ) {
				// mbstring also lists transfer encodings that are not charsets, and from PHP 8.2
				// touching them, even to ask for their aliases, raises a deprecation notice.
				if ( in_array( strtolower( $encoding ), self::NOT_CHARSETS, true ) ) {
					continue;
				}
				$known[ strtolower( $encoding ) ] = true;
				foreach ( mb_encoding_aliases( $encoding ) as $alias ) {
					$known[ strtolower( $alias ) ] = true;
				}
			}
		}
		return isset( $known[ $charset ] );
	}

	/**
	 * Addresses in a header.
	 *
	 * @param string $value Header value, e.g. "Ana Ruiz" <ana@example.com>, bob@example.com.
	 * @return list<array{email: string, name: string}>
	 */
	public static function addresses( string $value ): array {
		$out  = array();
		$seen = array();
		// Groups ("Team: a@x, b@y;") keep their members.
		$value = (string) preg_replace( '/(^|,)\s*[^,"<>:]*:\s*/', '$1', str_replace( ';', ',', $value ) );
		foreach ( self::split_outside_quotes( $value, ',' ) as $piece ) {
			$piece = trim( $piece );
			if ( '' === $piece ) {
				continue;
			}
			if ( 1 === preg_match( '/<([^<>]*)>/', $piece, $m ) ) {
				$email = $m[1];
				$name  = trim( str_replace( $m[0], '', $piece ) );
			} elseif ( 1 === preg_match( '/[^\s<>"(),;:]+@[^\s<>"(),;:]+/', $piece, $m ) ) {
				$email = $m[0];
				$name  = trim( (string) preg_replace( '/\(([^()]*)\)/', '$1', str_replace( $m[0], '', $piece ) ) );
			} else {
				continue;
			}
			$email = strtolower( trim( $email, " \t.'\"" ) );
			if ( 1 !== preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email ) || isset( $seen[ $email ] ) ) {
				continue;
			}
			$seen[ $email ] = true;
			if ( strlen( $name ) >= 2 && '"' === $name[0] && '"' === substr( $name, -1 ) ) {
				$name = stripcslashes( substr( $name, 1, -1 ) );
			}
			$out[] = array(
				'email' => $email,
				'name'  => mb_substr( trim( self::decode_words( $name ), " \t'\"" ), 0, 190 ),
			);
		}
		return $out;
	}

	/**
	 * Message ids in a header, without angle brackets.
	 *
	 * @param string $value Header value.
	 * @return list<string>
	 */
	public static function ids( string $value ): array {
		if ( preg_match_all( '/<([^<>\s]{3,250})>/', $value, $m ) ) {
			return array_values( array_unique( $m[1] ) );
		}
		$value = trim( $value );
		return ( '' !== $value && 1 === preg_match( '/^[^\s<>]{3,250}$/', $value ) ) ? array( $value ) : array();
	}

	/**
	 * A Date header as a Unix time, or 0.
	 *
	 * @param string $value Header value.
	 */
	private static function date( string $value ): int {
		$value = trim( (string) preg_replace( '/\([^()]*\)/', '', $value ) );
		if ( '' === $value ) {
			return 0;
		}
		$time = strtotime( $value );
		return false === $time ? 0 : $time;
	}

	/**
	 * HTML as readable text.
	 *
	 * @param string $html HTML.
	 */
	public static function html_to_text( string $html ): string {
		$html = (string) preg_replace( '#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $html );
		// Quoted history in HTML mail sits in a blockquote or Gmail's quote container.
		$html = (string) preg_replace( '#<blockquote\b[^>]*>.*$#is', '', $html );
		$html = (string) preg_replace( '#<div\b[^>]*class="[^"]*gmail_quote[^"]*"[^>]*>.*$#is', '', $html );
		$html = (string) preg_replace( '#<(br|hr)\b[^>]*>#i', "\n", $html );
		$html = (string) preg_replace( '#</(p|div|li|tr|h[1-6]|table|blockquote)\s*>#i', "\n", $html );
		$html = (string) preg_replace( '#<li\b[^>]*>#i', '- ', $html );
		$html = (string) preg_replace( '#<a\b[^>]*href="(https?://[^"]+)"[^>]*>(.*?)</a>#is', '$2 ($1)', $html );
		$text = (string) preg_replace( '/<[^>]*>/', '', $html );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Tidies whitespace.
	 *
	 * @param string $text Text.
	 */
	private static function tidy( string $text ): string {
		$text = str_replace( array( "\r\n", "\r", "\u{00a0}" ), array( "\n", "\n", ' ' ), $text );
		$text = (string) preg_replace( '/[ \t]+$/m', '', $text );
		$text = (string) preg_replace( "/\n{3,}/", "\n\n", $text );
		return trim( $text );
	}

	/**
	 * The new part of a reply: the quoted history after a reply header ("On … wrote:",
	 * "El … escribió:", an Outlook header block) or a trailing block of "> " lines is cut.
	 * Text that is nothing but a quote is kept whole.
	 *
	 * @param string $text Plain text.
	 */
	public static function without_quotes( string $text ): string {
		$lines = explode( "\n", $text );
		$count = count( $lines );
		$cut   = $count;
		for ( $i = 0; $i < $count; $i++ ) {
			$line  = trim( $lines[ $i ] );
			$joint = trim( $line . ' ' . trim( $lines[ $i + 1 ] ?? '' ) );
			$after = strtolower( trim( $lines[ $i + 1 ] ?? '' ) . ' ' . trim( $lines[ $i + 2 ] ?? '' ) . ' ' . trim( $lines[ $i + 3 ] ?? '' ) );
			if (
				1 === preg_match( '/^(On|El|Le|Am|Em|Il|Op)\s.{4,250}(wrote|escribió|a écrit|schrieb|escreveu|ha scritto|schreef)\s?:$/iu', $line )
				|| 1 === preg_match( '/^(On|El|Le|Am|Em|Il|Op)\s.{4,250}(wrote|escribió|a écrit|schrieb|escreveu|ha scritto|schreef)\s?:$/iu', $joint )
				|| 1 === preg_match( '/^-{2,}\s*(Original Message|Mensaje original|Message d\'origine|Ursprüngliche Nachricht|Forwarded message|Mensaje reenviado)\s*-{2,}$/iu', $line )
				|| ( 1 === preg_match( '/^\*?(From|De|Von|Da):\*?\s.+/u', $line ) && 1 === preg_match( '/(^|\s)\*?(sent|date|enviado|fecha|envoyé|gesendet|inviato):/u', $after ) )
			) {
				$cut = $i;
				break;
			}
		}
		// A run of quoted lines at the end goes too.
		$end = $cut;
		while ( $end > 0 && ( '' === trim( $lines[ $end - 1 ] ) || str_starts_with( ltrim( $lines[ $end - 1 ] ), '>' ) ) ) {
			--$end;
		}
		$quoted_tail = false;
		for ( $j = $end; $j < $cut; $j++ ) {
			if ( str_starts_with( ltrim( $lines[ $j ] ), '>' ) ) {
				$quoted_tail = true;
				break;
			}
		}
		if ( $quoted_tail ) {
			$cut = $end;
		}
		$kept = trim( implode( "\n", array_slice( $lines, 0, $cut ) ) );
		// Outlook puts a line of underscores above its header block.
		$kept = trim( (string) preg_replace( '/\n_{8,}\s*$/', '', $kept ) );
		return '' === $kept ? $text : $kept;
	}
}
