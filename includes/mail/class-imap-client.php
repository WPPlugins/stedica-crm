<?php
/**
 * A small read-only IMAP client.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Speaks just enough IMAP4rev1 (RFC 3501) to read new mail: LOGIN, EXAMINE (read-only, so
 * nothing is ever marked as read), UID SEARCH, UID FETCH with BODY.PEEK and LOGOUT. It never
 * stores, moves, flags or deletes. The connection is SSL/TLS or STARTTLS with the server's
 * certificate verified; a plain connection is allowed only to this machine (a local mail
 * bridge), which may also use a self-signed certificate.
 *
 * Plain PHP streams, so it needs no extension beyond OpenSSL. Every failure raises
 * Imap_Error.
 */
final class Imap_Client {

	/**
	 * The most of one message that is read, in bytes.
	 */
	public const READ_LIMIT = 262144;

	/**
	 * The largest literal accepted from a server, in bytes.
	 */
	private const MAX_LITERAL = 1048576;

	/**
	 * Connection.
	 *
	 * @var resource|null
	 */
	private $stream = null;

	/**
	 * Last command tag number.
	 *
	 * @var int
	 */
	private int $tag = 0;

	/**
	 * Time by which everything must be done.
	 *
	 * @var int
	 */
	private int $deadline;

	/**
	 * Server host.
	 *
	 * @var string
	 */
	private string $host;

	/**
	 * Server port.
	 *
	 * @var int
	 */
	private int $port;

	/**
	 * ssl, starttls or none.
	 *
	 * @var string
	 */
	private string $security;

	/**
	 * Seconds to wait for each read.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Sets the client up; nothing connects until connect().
	 *
	 * @param string $host     Server host.
	 * @param int    $port     Server port.
	 * @param string $security ssl, starttls or none.
	 * @param int    $budget   Seconds the whole session may take.
	 * @param int    $timeout  Seconds to wait for each read.
	 */
	public function __construct( string $host, int $port, string $security, int $budget = 60, int $timeout = 15 ) {
		$this->host     = $host;
		$this->port     = $port;
		$this->security = $security;
		$this->timeout  = $timeout;
		$this->deadline = time() + $budget;
	}

	/**
	 * A client on a stream that is already open, for tests.
	 *
	 * @param resource $stream Stream.
	 */
	public static function on_stream( $stream ): self {
		$client         = new self( 'localhost', 0, 'none' );
		$client->stream = $stream;
		return $client;
	}

	/**
	 * Whether a host is this machine.
	 *
	 * @param string $host Host.
	 */
	public static function is_loopback( string $host ): bool {
		$host = strtolower( trim( $host, '[] ' ) );
		return in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || str_ends_with( $host, '.localhost' ) || str_starts_with( $host, '127.' );
	}

	/**
	 * Connects and reads the greeting, starting TLS when asked.
	 *
	 * @throws Imap_Error When the server cannot be reached or refuses.
	 */
	public function connect(): void {
		$loopback = self::is_loopback( $this->host );
		if ( 'none' === $this->security && ! $loopback ) {
			throw new Imap_Error( 'plaintext' );
		}
		$ssl = array(
			'verify_peer'       => ! $loopback,
			'verify_peer_name'  => ! $loopback,
			'allow_self_signed' => $loopback,
			'peer_name'         => $this->host,
			'SNI_enabled'       => true,
		);
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) && is_readable( ABSPATH . WPINC . '/certificates/ca-bundle.crt' ) ) {
			// The same certificate authorities WordPress trusts for its own requests.
			$ssl['cafile'] = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		}
		$context = stream_context_create( array( 'ssl' => $ssl ) );
		$host    = str_contains( $this->host, ':' ) ? '[' . trim( $this->host, '[]' ) . ']' : $this->host;
		$remote  = ( 'ssl' === $this->security ? 'ssl://' : 'tcp://' ) . $host . ':' . $this->port;
		$errno   = 0;
		$errstr  = '';
		$stream  = @stream_socket_client( $remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The failure is reported through Imap_Error.
		if ( ! is_resource( $stream ) ) {
			throw new Imap_Error( 'connect', (string) $errstr ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
		}
		stream_set_timeout( $stream, $this->timeout );
		$this->stream = $stream;

		$greeting = $this->read_line();
		if ( ! preg_match( '/^\* (OK|PREAUTH)\b/i', $greeting ) ) {
			throw new Imap_Error( 'greeting', $greeting ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
		}
		if ( 'starttls' === $this->security ) {
			$this->command( 'STARTTLS' );
			$crypto = @stream_socket_enable_crypto( $stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- As above.
			if ( true !== $crypto ) {
				throw new Imap_Error( 'tls' );
			}
		}
	}

	/**
	 * Signs in.
	 *
	 * @param string $user     User name.
	 * @param string $password Password.
	 * @throws Imap_Error When the server refuses.
	 */
	public function login( string $user, string $password ): void {
		try {
			$this->command( 'LOGIN', array( $user, $password ) );
		} catch ( Imap_Error $error ) {
			throw new Imap_Error( 'protocol' === $error->reason ? 'login' : $error->reason, $error->detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
		}
	}

	/**
	 * Opens a folder read-only.
	 *
	 * @param string $folder Folder name, in UTF-8.
	 * @return array{uidvalidity: int, uidnext: int, exists: int}
	 * @throws Imap_Error When the folder cannot be opened.
	 */
	public function examine( string $folder ): array {
		try {
			$lines = $this->command( 'EXAMINE', array( self::encode_folder( $folder ) ) );
		} catch ( Imap_Error $error ) {
			throw new Imap_Error( 'protocol' === $error->reason ? 'folder' : $error->reason, $error->detail ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
		}
		$out = array(
			'uidvalidity' => 0,
			'uidnext'     => 0,
			'exists'      => 0,
		);
		foreach ( $lines as $line ) {
			if ( preg_match( '/\[UIDVALIDITY (\d+)\]/i', $line['text'], $m ) ) {
				$out['uidvalidity'] = (int) $m[1];
			} elseif ( preg_match( '/\[UIDNEXT (\d+)\]/i', $line['text'], $m ) ) {
				$out['uidnext'] = (int) $m[1];
			} elseif ( preg_match( '/^\* (\d+) EXISTS/i', $line['text'], $m ) ) {
				$out['exists'] = (int) $m[1];
			}
		}
		return $out;
	}

	/**
	 * UIDs of messages that arrived on or after a day.
	 *
	 * @param int $since Unix time; only its date counts.
	 * @return list<int>
	 */
	public function uids_since( int $since ): array {
		return $this->search( 'SINCE ' . gmdate( 'j-M-Y', $since ) );
	}

	/**
	 * UIDs above a UID.
	 *
	 * @param int $after Last UID already read.
	 * @return list<int>
	 */
	public function uids_after( int $after ): array {
		// "n:*" always includes the newest message, even below n.
		return array_values( array_filter( $this->search( 'UID ' . ( $after + 1 ) . ':*' ), static fn( int $uid ) => $uid > $after ) );
	}

	/**
	 * Runs UID SEARCH.
	 *
	 * @param string $criteria Search criteria.
	 * @return list<int>
	 */
	private function search( string $criteria ): array {
		$uids = array();
		foreach ( $this->command( 'UID SEARCH ' . $criteria ) as $line ) {
			if ( preg_match( '/^\* SEARCH\b(.*)$/i', $line['text'], $m ) ) {
				$found = preg_split( '/\s+/', trim( $m[1] ) );
				foreach ( is_array( $found ) ? $found : array() as $uid ) {
					if ( ctype_digit( $uid ) ) {
						$uids[] = (int) $uid;
					}
				}
			}
		}
		$uids = array_values( array_unique( $uids ) );
		sort( $uids );
		return $uids;
	}

	/**
	 * The start of a message (up to READ_LIMIT bytes), without marking it as read.
	 *
	 * @param int $uid Message UID.
	 * @return string|null Raw message, or null when the server has no such message.
	 */
	public function fetch( int $uid ): ?string {
		foreach ( $this->command( 'UID FETCH ' . $uid . ' (UID BODY.PEEK[]<0.' . self::READ_LIMIT . '>)' ) as $line ) {
			if ( preg_match( '/^\* \d+ FETCH\b/i', $line['text'] ) && preg_match( '/\bUID ' . $uid . '\b/i', $line['text'] ) && isset( $line['literals'][0] ) ) {
				return $line['literals'][0];
			}
		}
		return null;
	}

	/**
	 * Signs out and closes the connection. Never fails.
	 */
	public function logout(): void {
		if ( ! is_resource( $this->stream ) ) {
			return;
		}
		try {
			$this->deadline = max( $this->deadline, time() + 5 );
			$this->command( 'LOGOUT' );
		} catch ( Imap_Error $error ) {
			unset( $error );
		}
		fclose( $this->stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- A network socket, not a file.
		$this->stream = null;
	}

	/**
	 * Sends a command and reads up to its tagged answer.
	 *
	 * @param string       $command   Command and any fixed arguments.
	 * @param list<string> $arguments Strings to send quoted, or as literals when they need it.
	 * @return list<array{text: string, literals: list<string>}> Untagged responses.
	 * @throws Imap_Error When the server answers NO or BAD, or the connection fails.
	 */
	private function command( string $command, array $arguments = array() ): array {
		$tag = 'S' . ( ++$this->tag );
		$out = $tag . ' ' . $command;
		foreach ( $arguments as $argument ) {
			if ( 1 === preg_match( '/^[\x20-\x7e]*$/', $argument ) ) {
				$out .= ' "' . addcslashes( $argument, '"\\' ) . '"';
				continue;
			}
			// Anything else goes as a literal, after the server says to continue.
			$this->write( $out . ' {' . strlen( $argument ) . "}\r\n" );
			$this->continuation();
			$out = $argument;
		}
		$this->write( $out . "\r\n" );

		$untagged = array();
		while ( true ) {
			$response = $this->read_response();
			if ( str_starts_with( $response['text'], $tag . ' ' ) ) {
				$status = strtoupper( (string) strtok( substr( $response['text'], strlen( $tag ) + 1 ), ' ' ) );
				if ( 'OK' !== $status ) {
					throw new Imap_Error( 'protocol', substr( $response['text'], strlen( $tag ) + 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
				}
				return $untagged;
			}
			if ( preg_match( '/^\* BYE\b/i', $response['text'] ) && 'LOGOUT' !== $command ) {
				throw new Imap_Error( 'protocol', $response['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
			}
			if ( str_starts_with( $response['text'], '*' ) ) {
				$untagged[] = $response;
			}
		}
	}

	/**
	 * Waits for the server's "+" before a literal.
	 *
	 * @throws Imap_Error When the server refuses instead.
	 */
	private function continuation(): void {
		$line = $this->read_line();
		if ( ! str_starts_with( $line, '+' ) ) {
			throw new Imap_Error( 'protocol', $line ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Imap_Error is data for the mailbox screen, never printed as HTML.
		}
	}

	/**
	 * Reads one response line, with any literals it carries.
	 *
	 * @return array{text: string, literals: list<string>}
	 * @throws Imap_Error On a timeout or a closed connection.
	 */
	public function read_response(): array {
		$text     = '';
		$literals = array();
		while ( true ) {
			$line = $this->read_line();
			if ( preg_match( '/\{(\d+)\+?\}$/', $line, $m ) ) {
				$size = (int) $m[1];
				if ( $size > self::MAX_LITERAL ) {
					throw new Imap_Error( 'protocol', 'literal too large' );
				}
				$literals[] = $this->read_bytes( $size );
				$text      .= $line . ' ';
				continue;
			}
			$text .= $line;
			return array(
				'text'     => $text,
				'literals' => $literals,
			);
		}
	}

	/**
	 * Reads a line without its line end.
	 *
	 * @throws Imap_Error On a timeout or a closed connection.
	 */
	private function read_line(): string {
		$this->check_time();
		$line = fgets( $this->stream() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets -- A network socket, not a file.
		if ( false === $line ) {
			throw new Imap_Error( $this->timed_out() ? 'timeout' : 'protocol', 'connection closed' );
		}
		return rtrim( $line, "\r\n" );
	}

	/**
	 * Reads exactly some bytes.
	 *
	 * @param int $size Bytes.
	 * @throws Imap_Error On a timeout or a closed connection.
	 */
	private function read_bytes( int $size ): string {
		$data = '';
		$have = 0;
		while ( $have < $size ) {
			$this->check_time();
			$chunk = fread( $this->stream(), min( 8192, $size - $have ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- A network socket, not a file.
			if ( false === $chunk || ( '' === $chunk && ( feof( $this->stream() ) || $this->timed_out() ) ) ) {
				throw new Imap_Error( $this->timed_out() ? 'timeout' : 'protocol', 'connection closed' );
			}
			$data .= $chunk;
			$have += strlen( $chunk );
		}
		return $data;
	}

	/**
	 * Writes to the server.
	 *
	 * @param string $data Bytes.
	 * @throws Imap_Error When the connection is gone.
	 */
	private function write( string $data ): void {
		$this->check_time();
		$length = strlen( $data );
		$sent   = 0;
		while ( $sent < $length ) {
			$written = fwrite( $this->stream(), substr( $data, $sent ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A network socket, not a file.
			if ( false === $written || 0 === $written ) {
				throw new Imap_Error( 'protocol', 'connection closed' );
			}
			$sent += $written;
		}
	}

	/**
	 * The open stream.
	 *
	 * @return resource
	 * @throws Imap_Error When not connected.
	 */
	private function stream() {
		if ( ! is_resource( $this->stream ) ) {
			throw new Imap_Error( 'connect', 'not connected' );
		}
		return $this->stream;
	}

	/**
	 * Whether the last read timed out.
	 */
	private function timed_out(): bool {
		return is_resource( $this->stream ) && ! empty( stream_get_meta_data( $this->stream )['timed_out'] );
	}

	/**
	 * Stops when the session has used its time.
	 *
	 * @throws Imap_Error When the time is up.
	 */
	private function check_time(): void {
		if ( time() > $this->deadline ) {
			throw new Imap_Error( 'timeout' );
		}
	}

	/**
	 * A folder name in IMAP's modified UTF-7.
	 *
	 * @param string $folder Folder name in UTF-8.
	 */
	public static function encode_folder( string $folder ): string {
		if ( 1 === preg_match( '/^[\x20-\x25\x27-\x7e]*$/', $folder ) ) {
			return $folder;
		}
		return mb_convert_encoding( $folder, 'UTF7-IMAP', 'UTF-8' );
	}
}
