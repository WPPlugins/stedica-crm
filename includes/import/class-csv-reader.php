<?php
/**
 * Reads CSV files the way spreadsheets write them.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\Import;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming a large CSV row by row; WP_Filesystem has no streaming reader.

/**
 * Handles what Excel and Google Sheets actually produce: a UTF-8 byte-order mark, comma,
 * semicolon or tab separators, and Windows-1252 text from older Excel versions.
 * Reads resume from a byte offset, so an import can be processed in batches.
 */
final class Csv_Reader {

	/**
	 * Longest line read, in bytes.
	 */
	private const MAX_LINE = 1048576;

	/**
	 * Most cells kept per row.
	 */
	public const MAX_CELLS = 500;


	/**
	 * Open file.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Separator.
	 *
	 * @var string
	 */
	private string $delimiter;

	/**
	 * Whether rows must be converted from Windows-1252.
	 *
	 * @var bool
	 */
	private bool $convert = false;

	/**
	 * Blank rows skipped just before the row the last next() returned.
	 *
	 * @var int
	 */
	private int $skipped = 0;

	/**
	 * Opens a file.
	 *
	 * @param string $path      File.
	 * @param string $delimiter Separator, or empty to detect.
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	public function __construct( string $path, string $delimiter = '' ) {
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'Cannot open the file.' );
		}
		$this->handle    = $handle;
		$sample          = (string) fread( $handle, 65536 );
		$this->delimiter = '' !== $delimiter ? $delimiter : self::detect_delimiter( $sample );
		$this->convert   = ! mb_check_encoding( $sample, 'UTF-8' );
		rewind( $handle );
		if ( "\xEF\xBB\xBF" !== fread( $handle, 3 ) ) {
			rewind( $handle );
		}
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}
	}

	/**
	 * The detected separator.
	 */
	public function delimiter(): string {
		return $this->delimiter;
	}

	/**
	 * The next row, trimmed and in UTF-8, or null at the end. Blank lines and rows of only
	 * empty cells are skipped.
	 *
	 * @return list<string>|null
	 */
	public function next(): ?array {
		$this->skipped = 0;
		while ( true ) {
			// At most 1 MB a line, so one broken quote cannot pull a whole file into memory.
			$row = fgetcsv( $this->handle, self::MAX_LINE, $this->delimiter, '"', '' );
			if ( false === $row ) {
				return null;
			}
			if ( array( null ) === $row ) {
				++$this->skipped;
				continue;
			}
			$cells = array_map(
				function ( $cell ): string {
					$cell = (string) $cell;
					if ( $this->convert ) {
						$cell = (string) mb_convert_encoding( $cell, 'UTF-8', 'Windows-1252' );
					}
					return trim( $cell );
				},
				array_slice( $row, 0, self::MAX_CELLS )
			);
			// Spreadsheets often leave rows of empty cells (;;;;) at the end. Skip them.
			if ( '' === implode( '', $cells ) ) {
				++$this->skipped;
				continue;
			}
			return $cells;
		}
	}

	/**
	 * How many blank rows next() stepped over before the row it returned, so callers can
	 * report spreadsheet row numbers.
	 */
	public function skipped(): int {
		return $this->skipped;
	}

	/**
	 * The current byte offset, to resume from.
	 */
	public function offset(): int {
		return (int) ftell( $this->handle );
	}

	/**
	 * Moves to a byte offset returned by offset().
	 *
	 * @param int $offset Offset.
	 */
	public function seek( int $offset ): void {
		fseek( $this->handle, $offset );
	}

	/**
	 * Counts data rows after the header, up to a limit.
	 *
	 * @param int $limit Most rows to count.
	 */
	public function count_rows( int $limit ): int {
		$start = $this->offset();
		$count = 0;
		while ( $count < $limit && null !== $this->next() ) {
			++$count;
		}
		$this->seek( $start );
		return $count;
	}

	/**
	 * The separator used most in the first line: comma, semicolon or tab.
	 *
	 * @param string $sample Start of the file.
	 */
	private static function detect_delimiter( string $sample ): string {
		$first = strtok( $sample, "\n" );
		$first = false === $first ? '' : $first;
		$best  = ',';
		$most  = 0;
		foreach ( array( ',', ';', "\t" ) as $candidate ) {
			$found = substr_count( $first, $candidate );
			if ( $found > $most ) {
				$most = $found;
				$best = $candidate;
			}
		}
		return $best;
	}
}
// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
