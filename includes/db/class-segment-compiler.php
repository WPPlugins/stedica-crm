<?php
/**
 * Turns a segment definition into SQL.
 *
 * @package Stedica\CRM
 */

namespace Stedica\CRM\DB;

use Stedica\CRM\Commerce\Rfm;
use Stedica\CRM\Core\Lifecycle;
use Stedica\CRM\Email\Suppressions;
use Stedica\CRM\Privacy\Consent;
use Stedica\CRM\Quality\Quality;
use Stedica\CRM\Scoring\Email_Type;
use Stedica\CRM\Security\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A definition is:
 *
 *     {
 *       "match": "all" | "any",
 *       "conditions": [ { "field": "...", "op": "...", "value": ... }, { "group": { "match", "conditions" } } ],
 *       "exclude": { "match", "conditions" }
 *     }
 *
 * Fields: core contact columns, `tag`, `list`, `task`, `company_name`, `company_country`,
 * `company_industry`, email activity (`campaign`, `email_clicked`, `email_suppressed`), and
 * `cf:<key>` for custom fields. Groups nest one level.
 *
 * The output is a WHERE fragment that refers to the contacts table by its name (passed as
 * a %i parameter, because the list query does not alias it) and contains only
 * placeholders: column names come from whitelists, every value goes through prepare().
 * Negative operators (is not, has none, not in list) include records with no value.
 */
final class Segment_Compiler {

	private const MAX_CONDITIONS = 50;

	private const MAX_VALUES = 200;

	private const TEXT_COLUMNS = array( 'first_name', 'last_name', 'email', 'phone', 'job_title', 'source' );

	private const TEXT_OPS = array( 'is', 'is_not', 'contains', 'not_contains', 'starts_with', 'is_empty', 'is_not_empty' );

	/**
	 * SQL and parameters.
	 *
	 * @var list<mixed>
	 */
	private array $params = array();

	/**
	 * Custom fields by key.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $fields;

	/**
	 * Conditions seen, to cap the total.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * The user whose own and unowned companies, deals and tasks conditions may look at, or
	 * null for everything.
	 *
	 * @var int|null
	 */
	private ?int $owner;

	/**
	 * Constructor.
	 *
	 * @param int|null $owner See $owner.
	 */
	private function __construct( ?int $owner ) {
		$this->fields = Repo_Fields::by_key( 'contact' );
		$this->owner  = $owner;
	}

	/**
	 * Compiles a definition.
	 *
	 * @param array<string, mixed> $definition Segment definition.
	 * @param Scope|null           $scope      The reader's scope: conditions on companies, deals
	 *                                         and tasks then only see records they may see, so a
	 *                                         filter cannot reveal hidden ones. Null for the
	 *                                         system's own uses (scoring, restricted content).
	 * @return array{0: string, 1: list<mixed>}|WP_Error Fragment and parameters; an empty fragment matches everyone.
	 */
	public static function compile( array $definition, ?Scope $scope = null ) {
		$compiler = new self( $scope?->owner_id );
		$sql      = $compiler->group( $definition, 0 );
		if ( is_wp_error( $sql ) ) {
			return $sql;
		}
		if ( ! empty( $definition['exclude']['conditions'] ) ) {
			$exclude = $compiler->group( (array) $definition['exclude'], 0 );
			if ( is_wp_error( $exclude ) ) {
				return $exclude;
			}
			if ( '' !== $exclude ) {
				$sql = ( '' === $sql ? '1=1' : $sql ) . ' AND NOT (' . $exclude . ')';
			}
		}
		return array( $sql, $compiler->params );
	}

	/**
	 * A number a query can use: numeric, finite and within the columns' range. "1e400" is
	 * numeric but infinite, and would break the SQL.
	 *
	 * @param mixed $value Value.
	 */
	private static function is_number( $value ): bool {
		return is_numeric( $value ) && is_finite( (float) $value ) && abs( (float) $value ) < 1e14;
	}

	/**
	 * The custom field keys a definition filters on, at any depth.
	 *
	 * @param array<string, mixed> $definition Definition.
	 * @return list<string>
	 */
	public static function custom_fields( array $definition ): array {
		$keys = array();
		foreach ( array_merge( (array) ( $definition['conditions'] ?? array() ), (array) ( $definition['exclude']['conditions'] ?? array() ) ) as $condition ) {
			if ( ! is_array( $condition ) ) {
				continue;
			}
			if ( isset( $condition['group'] ) && is_array( $condition['group'] ) ) {
				$keys = array_merge( $keys, self::custom_fields( $condition['group'] ) );
			} elseif ( is_string( $condition['field'] ?? null ) && str_starts_with( $condition['field'], 'cf:' ) ) {
				$keys[] = substr( $condition['field'], 3 );
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Validates a definition without keeping the SQL.
	 *
	 * @param mixed $definition Submitted definition.
	 * @return array<string, mixed>|WP_Error The definition, normalised.
	 */
	public static function validate( $definition ) {
		if ( is_string( $definition ) ) {
			$definition = json_decode( $definition, true );
		}
		if ( ! is_array( $definition ) ) {
			return self::error( __( 'The filter is not valid.', 'stedica-crm' ) );
		}
		$compiled = self::compile( $definition );
		return is_wp_error( $compiled ) ? $compiled : $definition;
	}

	/**
	 * A group of conditions joined by AND or OR.
	 *
	 * @param array<string, mixed> $group Group.
	 * @param int                  $depth Nesting depth.
	 * @return string|WP_Error
	 */
	private function group( array $group, int $depth ) {
		$match = 'any' === ( $group['match'] ?? 'all' ) ? ' OR ' : ' AND ';
		$parts = array();
		foreach ( (array) ( $group['conditions'] ?? array() ) as $condition ) {
			if ( ! is_array( $condition ) ) {
				return self::error( __( 'The filter is not valid.', 'stedica-crm' ) );
			}
			if ( isset( $condition['group'] ) ) {
				if ( $depth >= 1 ) {
					return self::error( __( 'Filters can nest only one group deep.', 'stedica-crm' ) );
				}
				$sql = $this->group( (array) $condition['group'], $depth + 1 );
			} else {
				$sql = $this->condition( $condition );
			}
			if ( is_wp_error( $sql ) ) {
				return $sql;
			}
			if ( '' !== $sql ) {
				$parts[] = '(' . $sql . ')';
			}
		}
		return implode( $match, $parts );
	}

	/**
	 * One condition.
	 *
	 * @param array<string, mixed> $condition field, op, value.
	 * @return string|WP_Error
	 */
	private function condition( array $condition ) {
		if ( ++$this->count > self::MAX_CONDITIONS ) {
			return self::error( __( 'A filter can have at most 50 conditions.', 'stedica-crm' ) );
		}
		$field = (string) ( $condition['field'] ?? '' );
		$op    = (string) ( $condition['op'] ?? '' );
		$value = $condition['value'] ?? null;

		if ( in_array( $field, self::TEXT_COLUMNS, true ) ) {
			return $this->text( $field, $op, $value );
		}
		switch ( $field ) {
			case 'lifecycle_stage':
				return $this->choice( 'lifecycle_stage', $op, $value, Lifecycle::keys() );
			case 'status':
				return $this->choice( 'status', $op, $value, Repo_Contacts::STATUSES );
			case 'owner_id':
				return $this->reference( 'owner_id', $op, $value );
			case 'company_id':
				return $this->reference( 'company_id', $op, $value );
			case 'created_at':
			case 'updated_at':
			case 'last_seen_at':
				return $this->datetime( $field, $op, $value );
			case 'tag':
				return $this->tags( $op, $value );
			case 'list':
				return $this->list_membership( $op, $value );
			case 'task':
				return $this->tasks( $op );
			case 'deal':
				return $this->deals( $op );
			case 'consent':
				return $this->consent( $op, $value );
			case 'email_type':
				return $this->choice( 'email_type', $op, $value, Email_Type::TYPES );
			case 'quality':
				return $this->quality( $op, $value );
			case 'grade':
				return $this->choice( 'grade', $op, $value, self::grades() );
			case 'fit_score':
			case 'engagement_score':
			case 'orders_count':
				return $this->score( $field, $op, $value );
			case 'total_spent':
				return $this->score( $field, $op, $value, true );
			case 'first_order_at':
			case 'last_order_at':
				return $this->datetime( $field, $op, $value );
			case 'rfm_segment':
				return $this->choice( 'rfm_segment', $op, $value, Rfm::SEGMENTS );
			case 'rfm_r':
			case 'rfm_f':
			case 'rfm_m':
				$positions = array(
					'rfm_r' => 1,
					'rfm_f' => 2,
					'rfm_m' => 3,
				);
				return $this->rfm_part( $positions[ $field ], $op, $value );
			case 'bought':
			case 'bought_category':
				return $this->bought( 'bought_category' === $field, $op, $value );
			case 'page_group':
				return $this->page_group( $op, $value );
			case 'searched':
				return $this->searched( $op, $value );
			case 'campaign':
				return $this->campaign( $op, $value );
			case 'automation':
				return $this->automation( $op, $value );
			case 'email_clicked':
				return $this->email_clicked( $op );
			case 'email_suppressed':
				return $this->email_suppressed( $op, $value );
			case 'company_name':
			case 'company_country':
			case 'company_industry':
				return $this->company( substr( $field, 8 ), $op, $value );
		}
		if ( str_starts_with( $field, 'cf:' ) && isset( $this->fields[ substr( $field, 3 ) ] ) ) {
			return $this->custom( $this->fields[ substr( $field, 3 ) ], $op, $value );
		}
		$extension = $this->extension( $field, $op, $value );
		if ( null !== $extension ) {
			return $extension;
		}
		return self::error(
			/* translators: %s: field name in a filter. */
			sprintf( __( 'Unknown filter field: %s.', 'stedica-crm' ), $field )
		);
	}

	/**
	 * A field an extension answers for. Built-in fields are decided first, so an extension can
	 * add a field and never change one.
	 *
	 * @param string $field Field name.
	 * @param string $op    Operator.
	 * @param mixed  $value Value.
	 * @return string|WP_Error|null Null when no extension knows the field.
	 */
	private function extension( string $field, string $op, $value ) {
		/**
		 * Compiles a filter condition on a field this plugin does not know.
		 *
		 * Return array( 'sql' => …, 'params' => array( … ) ), where the SQL is a boolean expression
		 * about one row of the contacts table, written with wpdb placeholders; or a WP_Error when
		 * the operator or value is not acceptable; or the value received when the field is not yours.
		 *
		 * @param mixed  $compiled The answer so far: null, or what another extension returned, which
		 *                         is checked below because any plugin can return anything here.
		 * @param string $field    Field name.
		 * @param string $op       Operator.
		 * @param mixed  $value    Value.
		 */
		$compiled = apply_filters( 'stedica_crm_segment_condition', null, $field, $op, $value );
		if ( null === $compiled || is_wp_error( $compiled ) ) {
			return $compiled;
		}
		$sql    = is_array( $compiled ) && is_string( $compiled['sql'] ?? null ) ? trim( $compiled['sql'] ) : '';
		$params = is_array( $compiled ) ? array_values( (array) ( $compiled['params'] ?? array() ) ) : array();
		// A wrong count would shift every later value in the query onto the wrong placeholder.
		if ( '' === $sql || preg_match_all( '/%[sdfi]/', $sql ) !== count( $params ) ) {
			return self::error(
				/* translators: %s: field name in a filter. */
				sprintf( __( 'Unknown filter field: %s.', 'stedica-crm' ), $field )
			);
		}
		$this->params = array_merge( $this->params, $params );
		return '(' . $sql . ')';
	}

	/**
	 * Text comparison on a contact column.
	 *
	 * @param string $column Column.
	 * @param string $op     Operator.
	 * @param mixed  $value  Value.
	 * @return string|WP_Error
	 */
	private function text( string $column, string $op, $value ) {
		return $this->text_on( $this->column( $column ), $op, $value );
	}

	/**
	 * Text comparison on any column. `$col` returns the column's SQL and pushes its own
	 * parameters, so it is called once per occurrence, in the order the SQL reads.
	 *
	 * @param callable(): string $col   Column handle.
	 * @param string             $op    Operator.
	 * @param mixed              $value Value.
	 * @return string|WP_Error
	 */
	private function text_on( callable $col, string $op, $value ) {
		global $wpdb;
		if ( ! in_array( $op, self::TEXT_OPS, true ) ) {
			return $this->bad_op( $op );
		}
		if ( 'is_empty' === $op ) {
			$a = $col();
			$b = $col();
			return "({$a} IS NULL OR {$b} = '')";
		}
		if ( 'is_not_empty' === $op ) {
			$a = $col();
			$b = $col();
			return "({$a} IS NOT NULL AND {$b} <> '')";
		}
		$text = is_scalar( $value ) ? mb_substr( (string) $value, 0, 191 ) : '';
		switch ( $op ) {
			case 'is':
				$a              = $col();
				$this->params[] = $text;
				return "{$a} = %s";
			case 'is_not':
				$a              = $col();
				$b              = $col();
				$this->params[] = $text;
				return "({$a} IS NULL OR {$b} <> %s)";
			case 'contains':
				$a              = $col();
				$this->params[] = '%' . $wpdb->esc_like( $text ) . '%';
				return "{$a} LIKE %s";
			case 'not_contains':
				$a              = $col();
				$b              = $col();
				$this->params[] = '%' . $wpdb->esc_like( $text ) . '%';
				return "({$a} IS NULL OR {$b} NOT LIKE %s)";
			default: // starts_with.
				$a              = $col();
				$this->params[] = $wpdb->esc_like( $text ) . '%';
				return "{$a} LIKE %s";
		}
	}

	/**
	 * A score column compared with a number.
	 *
	 * @param string $column fit_score or engagement_score.
	 * @param string $op     gt, gte, lt, lte or eq.
	 * @param mixed  $value  Number from 0 to 100.
	 * @return string|WP_Error
	 */
	private function score( string $column, string $op, $value, bool $decimal = false ) {
		$ops = array(
			'eq'  => '=',
			'gt'  => '>',
			'gte' => '>=',
			'lt'  => '<',
			'lte' => '<=',
		);
		if ( ! isset( $ops[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		if ( ! self::is_number( $value ) ) {
			return self::error( __( 'Use a number.', 'stedica-crm' ) );
		}
		$col            = $this->column( $column );
		$a              = $col();
		$this->params[] = $decimal ? (float) $value : (int) $value;
		return "{$a} {$ops[ $op ]} " . ( $decimal ? '%f' : '%d' );
	}

	/**
	 * One digit of the RFM code, 1 to 5. Contacts who never bought have no code and never match.
	 *
	 * @param int    $position 1 recency, 2 frequency, 3 monetary.
	 * @param string $op       Comparison.
	 * @param mixed  $value    Digit.
	 * @return string|WP_Error
	 */
	private function rfm_part( int $position, string $op, $value ) {
		$ops = array(
			'eq'  => '=',
			'gt'  => '>',
			'gte' => '>=',
			'lt'  => '<',
			'lte' => '<=',
		);
		if ( ! isset( $ops[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		if ( ! is_numeric( $value ) || (int) $value < 1 || (int) $value > 5 ) {
			return self::error( __( 'Use a number from 1 to 5.', 'stedica-crm' ) );
		}
		$col            = $this->column( 'rfm' );
		$a              = $col();
		$b              = $col();
		$this->params[] = $position;
		// Single digits compare correctly as text.
		$this->params[] = (string) (int) $value;
		return "({$a} <> '' AND SUBSTRING({$b}, %d, 1) {$ops[ $op ]} %s)";
	}

	/**
	 * Whether the contact has a paid order with any of some products, or products in some
	 * categories.
	 *
	 * @param bool   $category Values are product category ids rather than product ids.
	 * @param string $op       has_any or has_none.
	 * @param mixed  $value    Ids.
	 * @return string|WP_Error
	 */
	private function bought( bool $category, string $op, $value ) {
		global $wpdb;
		if ( ! in_array( $op, array( 'has_any', 'has_none' ), true ) ) {
			return $this->bad_op( $op );
		}
		$ids = array_values( array_filter( array_map( 'intval', self::values( $value ) ) ) );
		if ( ! $ids ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		// One uncorrelated list of buyers, built once. A correlated EXISTS let SQLite walk every
		// line of the product for each contact (11 minutes at 100,000 contacts). The product's
		// orders are found from its lines: joined directly, MySQL read every paid order and
		// its lines instead (2.5 times slower at 100,000 contacts).
		array_push( $this->params, Schema::table( 'contacts' ), Schema::table( 'orders' ), Schema::table( 'order_items' ), Schema::table( 'orders' ) );
		if ( $category ) {
			array_push( $this->params, $wpdb->term_relationships, $wpdb->term_taxonomy );
			$in       = $this->in_list( $ids, '%d' );
			$products = "oi.product_id IN (SELECT tr.object_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = 'product_cat' AND tt.term_id IN ({$in}))";
		} else {
			$in       = $this->in_list( $ids, '%d' );
			$products = "oi.product_id IN ({$in})";
		}
		$not = 'has_none' === $op ? 'NOT ' : '';
		return "%i.id {$not}IN (SELECT od.contact_id FROM %i AS od WHERE od.paid = 1 AND od.contact_id IS NOT NULL AND od.id IN (SELECT line_order.id FROM %i AS oi INNER JOIN %i AS line_order ON line_order.source = oi.source AND line_order.order_id = oi.order_id WHERE {$products}))";
	}

	/**
	 * Every grade, A1 to D4.
	 *
	 * @return list<string>
	 */
	private static function grades(): array {
		$grades = array();
		foreach ( array( 'A', 'B', 'C', 'D' ) as $letter ) {
			foreach ( array( 1, 2, 3, 4 ) as $level ) {
				$grades[] = $letter . $level;
			}
		}
		return $grades;
	}

	/**
	 * Choice among known values.
	 *
	 * @param string       $column  Column.
	 * @param string       $op      is, is_not, in, not_in.
	 * @param mixed        $value   Value or list.
	 * @param list<string> $allowed Allowed values.
	 * @return string|WP_Error
	 */
	private function choice( string $column, string $op, $value, array $allowed ) {
		if ( ! in_array( $op, array( 'is', 'is_not', 'in', 'not_in' ), true ) ) {
			return $this->bad_op( $op );
		}
		$values = array_values( array_intersect( self::values( $value ), $allowed ) );
		if ( ! $values ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		$col = $this->column( $column );
		if ( in_array( $op, array( 'is', 'in' ), true ) ) {
			$a  = $col();
			$in = $this->in_list( $values, '%s' );
			return "{$a} IN ({$in})";
		}
		$a  = $col();
		$b  = $col();
		$in = $this->in_list( $values, '%s' );
		return "({$a} IS NULL OR {$b} NOT IN ({$in}))";
	}

	/**
	 * Data-quality flags: has any of, has none of, has no issue, has some issue.
	 *
	 * @param string $op    in, not_in, is_empty, is_not_empty.
	 * @param mixed  $value Flags.
	 * @return string|WP_Error
	 */
	private function quality( string $op, $value ) {
		$col = $this->column( 'quality' );
		if ( 'is_empty' === $op ) {
			return $col() . " = ''";
		}
		if ( 'is_not_empty' === $op ) {
			return $col() . " <> ''";
		}
		if ( ! in_array( $op, array( 'in', 'not_in' ), true ) ) {
			return $this->bad_op( $op );
		}
		$flags = array_values( array_intersect( self::values( $value ), Quality::FLAGS ) );
		if ( ! $flags ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		$parts = array();
		foreach ( $flags as $flag ) {
			$parts[]        = $col() . ' LIKE %s';
			$this->params[] = '%,' . $flag . ',%';
		}
		$any = '(' . implode( ' OR ', $parts ) . ')';
		return 'in' === $op ? $any : "NOT {$any}";
	}

	/**
	 * Owner or company reference.
	 *
	 * @param string $column Column.
	 * @param string $op     is, is_not, is_empty, is_not_empty.
	 * @param mixed  $value  Id or list of ids.
	 * @return string|WP_Error
	 */
	private function reference( string $column, string $op, $value ) {
		$col = $this->column( $column );
		switch ( $op ) {
			case 'is_empty':
				return $col() . ' IS NULL';
			case 'is_not_empty':
				return $col() . ' IS NOT NULL';
			case 'is':
			case 'is_not':
				$ids = array_values( array_filter( array_map( 'intval', self::values( $value ) ) ) );
				if ( ! $ids ) {
					return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
				}
				if ( 'is' === $op ) {
					$a  = $col();
					$in = $this->in_list( $ids, '%d' );
					return "{$a} IN ({$in})";
				}
				$a  = $col();
				$b  = $col();
				$in = $this->in_list( $ids, '%d' );
				return "({$a} IS NULL OR {$b} NOT IN ({$in}))";
		}
		return $this->bad_op( $op );
	}

	/**
	 * Date comparison on a datetime column (stored in UTC). Dates are in the site's time
	 * zone: "before 2026-10-01" means before midnight there.
	 *
	 * @param string $column Column.
	 * @param string $op     before, after, in_last_days, not_in_last_days.
	 * @param mixed  $value  Y-m-d or a number of days.
	 * @return string|WP_Error
	 */
	private function datetime( string $column, string $op, $value ) {
		$col = $this->column( $column );
		switch ( $op ) {
			case 'before':
			case 'after':
				$day = self::site_day_start_utc( (string) ( is_scalar( $value ) ? $value : '' ), 'after' === $op ? 1 : 0 );
				if ( null === $day ) {
					return self::error( __( 'Use a date such as 2026-10-01.', 'stedica-crm' ) );
				}
				$a              = $col();
				$this->params[] = $day;
				return 'before' === $op ? "{$a} < %s" : "{$a} >= %s";
			case 'in_last_days':
				$a              = $col();
				$this->params[] = gmdate( 'Y-m-d H:i:s', time() - max( 0, min( 3650, (int) $value ) ) * DAY_IN_SECONDS );
				return "{$a} >= %s";
			case 'not_in_last_days':
				$a              = $col();
				$b              = $col();
				$this->params[] = gmdate( 'Y-m-d H:i:s', time() - max( 0, min( 3650, (int) $value ) ) * DAY_IN_SECONDS );
				return "({$a} IS NULL OR {$b} < %s)";
		}
		return $this->bad_op( $op );
	}

	/**
	 * Tag membership.
	 *
	 * @param string $op    has_any, has_all, has_none.
	 * @param mixed  $value Tag id or ids.
	 * @return string|WP_Error
	 */
	private function tags( string $op, $value ) {
		// Capped here as in_list() caps them, so "has all" compares with the tags it really checks.
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', self::values( $value ) ) ) ) ), 0, self::MAX_VALUES );
		if ( ! $ids ) {
			return self::error( __( 'Choose at least one tag.', 'stedica-crm' ) );
		}
		if ( ! in_array( $op, array( 'has_any', 'has_all', 'has_none' ), true ) ) {
			return $this->bad_op( $op );
		}
		$this->params[] = Schema::table( 'contact_tags' );
		$this->params[] = Schema::table( 'contacts' );
		$in             = $this->in_list( $ids, '%d' );
		$from           = "FROM %i AS ct WHERE ct.contact_id = %i.id AND ct.tag_id IN ({$in})";
		if ( 'has_all' === $op ) {
			$this->params[] = count( $ids );
			return "(SELECT COUNT(DISTINCT ct.tag_id) {$from}) = %d";
		}
		return ( 'has_none' === $op ? 'NOT ' : '' ) . "EXISTS (SELECT 1 {$from})";
	}

	/**
	 * List membership by status.
	 *
	 * @param string $op    in_list, not_in_list, unsubscribed, or pending (waiting to confirm a
	 *                      double opt-in).
	 * @param mixed  $value List id.
	 * @return string|WP_Error
	 */
	private function list_membership( string $op, $value ) {
		$list_id = (int) ( self::values( $value )[0] ?? 0 );
		if ( $list_id <= 0 ) {
			return self::error( __( 'Choose a list.', 'stedica-crm' ) );
		}
		$statuses = array(
			'in_list'      => 'subscribed',
			'not_in_list'  => 'subscribed',
			'unsubscribed' => 'unsubscribed',
			'pending'      => 'pending',
		);
		if ( ! isset( $statuses[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		array_push( $this->params, Schema::table( 'contact_lists' ), Schema::table( 'contacts' ), $list_id, $statuses[ $op ] );
		$exists = 'EXISTS (SELECT 1 FROM %i AS cl WHERE cl.contact_id = %i.id AND cl.list_id = %d AND cl.status = %s)';
		return 'not_in_list' === $op ? 'NOT ' . $exists : $exists;
	}

	/**
	 * Open or overdue tasks about the contact.
	 *
	 * @param string $op has_open, has_overdue, has_none_open.
	 * @return string|WP_Error
	 */
	private function tasks( string $op ) {
		if ( ! in_array( $op, array( 'has_open', 'has_overdue', 'has_none_open' ), true ) ) {
			return $this->bad_op( $op );
		}
		array_push( $this->params, Schema::table( 'tasks' ), Schema::table( 'contacts' ) );
		$sql = "SELECT 1 FROM %i AS tk WHERE tk.contact_id = %i.id AND tk.status = 'open'";
		if ( 'has_overdue' === $op ) {
			$this->params[] = current_time( 'mysql', true );
			$sql           .= ' AND tk.due_at IS NOT NULL AND tk.due_at < %s';
		}
		$sql .= $this->visible( 'tk' );
		return ( 'has_none_open' === $op ? 'NOT ' : '' ) . "EXISTS ({$sql})";
	}

	/**
	 * The contact's current consent for a purpose.
	 *
	 * @param string $op    granted, withdrawn, objected, or none (never asked).
	 * @param mixed  $value Purpose.
	 * @return string|WP_Error
	 */
	private function consent( string $op, $value ) {
		$purpose = is_scalar( $value ) ? (string) $value : '';
		if ( ! in_array( $purpose, Consent::PURPOSES, true ) ) {
			return self::error( __( 'Choose a purpose and a status from the list.', 'stedica-crm' ) );
		}
		if ( ! in_array( $op, array( 'granted', 'withdrawn', 'objected', 'none' ), true ) ) {
			return $this->bad_op( $op );
		}
		array_push( $this->params, Schema::table( 'contact_consents' ), Schema::table( 'contacts' ), $purpose );
		$sql = 'SELECT 1 FROM %i AS cc WHERE cc.contact_id = %i.id AND cc.purpose = %s';
		if ( 'none' === $op ) {
			return "NOT EXISTS ({$sql})";
		}
		$this->params[] = $op;
		return "EXISTS ({$sql} AND cc.status = %s)";
	}

	/**
	 * Visits to a page group in a recent window.
	 *
	 * @param string $op    visited_7, visited_30, visited_90 or not_visited_30.
	 * @param mixed  $value Page group key.
	 * @return string|WP_Error
	 */
	private function page_group( string $op, $value ) {
		$windows = array(
			'visited_7'      => 7,
			'visited_30'     => 30,
			'visited_90'     => 90,
			'not_visited_30' => 30,
		);
		if ( ! isset( $windows[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		$group = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
		if ( '' === $group ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		array_push( $this->params, Schema::table( 'page_events' ), Schema::table( 'contacts' ), $group, gmdate( 'Y-m-d H:i:s', time() - $windows[ $op ] * DAY_IN_SECONDS ) );
		$exists = "EXISTS (SELECT 1 FROM %i AS pe WHERE pe.contact_id = %i.id AND pe.page_group = %s AND pe.type = 'view' AND pe.created_at > %s)";
		return str_starts_with( $op, 'not_' ) ? 'NOT ' . $exists : $exists;
	}

	/**
	 * Words the contact searched for on the site.
	 *
	 * @param string $op    contains.
	 * @param mixed  $value Text.
	 * @return string|WP_Error
	 */
	private function searched( string $op, $value ) {
		global $wpdb;
		if ( 'contains' !== $op ) {
			return $this->bad_op( $op );
		}
		$text = is_scalar( $value ) ? mb_substr( trim( (string) $value ), 0, 190 ) : '';
		if ( '' === $text ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		array_push( $this->params, Schema::table( 'page_events' ), Schema::table( 'contacts' ), '%' . $wpdb->esc_like( $text ) . '%' );
		return "EXISTS (SELECT 1 FROM %i AS ps WHERE ps.contact_id = %i.id AND ps.type = 'search' AND ps.query LIKE %s)";
	}

	/**
	 * What the contact did with one campaign. Opens are counted by a pixel that mail apps
	 * block or load on their own, so "opened" is a hint, never proof.
	 *
	 * @param string $op    received, not_received, opened, clicked or not_clicked.
	 * @param mixed  $value Campaign id.
	 * @return string|WP_Error
	 */
	private function campaign( string $op, $value ) {
		$extra = array(
			'received'     => '',
			'not_received' => '',
			'opened'       => ' AND sd.opened_at IS NOT NULL',
			'clicked'      => ' AND sd.clicked_at IS NOT NULL',
			// Received it and did not click: one send per contact and campaign.
			'not_clicked'  => ' AND sd.clicked_at IS NULL',
		);
		if ( ! isset( $extra[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		$id = is_numeric( $value ) ? (int) $value : 0;
		if ( $id <= 0 ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		array_push( $this->params, Schema::table( 'sends' ), Schema::table( 'contacts' ), $id );
		$exists = "EXISTS (SELECT 1 FROM %i AS sd WHERE sd.contact_id = %i.id AND sd.campaign_id = %d AND sd.status = 'sent'{$extra[ $op ]})";
		return 'not_received' === $op ? 'NOT ' . $exists : $exists;
	}

	/**
	 * Being in an automation, now or ever.
	 *
	 * @param string $op    in (a run going now), not_in, entered (ever), finished (a run that
	 *                      reached the end).
	 * @param mixed  $value Automation id.
	 * @return string|WP_Error
	 */
	private function automation( string $op, $value ) {
		$extra = array(
			'in'       => " AND ar.status IN ('active', 'waiting')",
			'not_in'   => " AND ar.status IN ('active', 'waiting')",
			'entered'  => '',
			'finished' => " AND ar.status = 'completed'",
		);
		if ( ! isset( $extra[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		$id = is_numeric( $value ) ? (int) $value : 0;
		if ( $id <= 0 ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		array_push( $this->params, Schema::table( 'automation_runs' ), Schema::table( 'contacts' ), $id );
		$exists = "EXISTS (SELECT 1 FROM %i AS ar WHERE ar.contact_id = %i.id AND ar.automation_id = %d{$extra[ $op ]})";
		return 'not_in' === $op ? 'NOT ' . $exists : $exists;
	}

	/**
	 * A click in any email in a recent window.
	 *
	 * @param string $op clicked_7, clicked_30, clicked_90 or not_clicked_90.
	 * @return string|WP_Error
	 */
	private function email_clicked( string $op ) {
		$windows = array(
			'clicked_7'      => 7,
			'clicked_30'     => 30,
			'clicked_90'     => 90,
			'not_clicked_90' => 90,
		);
		if ( ! isset( $windows[ $op ] ) ) {
			return $this->bad_op( $op );
		}
		array_push( $this->params, Schema::table( 'sends' ), Schema::table( 'contacts' ), gmdate( 'Y-m-d H:i:s', time() - $windows[ $op ] * DAY_IN_SECONDS ) );
		$exists = 'EXISTS (SELECT 1 FROM %i AS sk WHERE sk.contact_id = %i.id AND sk.clicked_at > %s)';
		return str_starts_with( $op, 'not_' ) ? 'NOT ' . $exists : $exists;
	}

	/**
	 * Whether the contact's address is on the do-not-email list, for any reason or one.
	 *
	 * @param string $op    is or is_not.
	 * @param mixed  $value any, bounce, complaint, unsubscribe or manual.
	 * @return string|WP_Error
	 */
	private function email_suppressed( string $op, $value ) {
		if ( ! in_array( $op, array( 'is', 'is_not' ), true ) ) {
			return $this->bad_op( $op );
		}
		$reason = is_scalar( $value ) && '' !== (string) $value ? (string) $value : 'any';
		if ( 'any' !== $reason && ! in_array( $reason, Suppressions::REASONS, true ) ) {
			return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
		}
		array_push( $this->params, Schema::table( 'suppressions' ), Schema::table( 'contacts' ) );
		$sql = "SELECT 1 FROM %i AS su WHERE su.email = %i.email AND su.reason <> ''";
		if ( 'any' !== $reason ) {
			$this->params[] = $reason;
			$sql           .= ' AND su.reason = %s';
		}
		return ( 'is_not' === $op ? 'NOT ' : '' ) . "EXISTS ({$sql})";
	}

	/**
	 * Deals the contact is on, by outcome.
	 *
	 * @param string $op has_open, has_won, has_lost, has_none.
	 * @return string|WP_Error
	 */
	private function deals( string $op ) {
		$outcomes = array(
			'has_open' => 'open',
			'has_won'  => 'won',
			'has_lost' => 'lost',
		);
		if ( ! isset( $outcomes[ $op ] ) && 'has_none' !== $op ) {
			return $this->bad_op( $op );
		}
		array_push( $this->params, Schema::table( 'deal_contacts' ), Schema::table( 'deals' ), Schema::table( 'contacts' ) );
		$sql = 'SELECT 1 FROM %i AS dc INNER JOIN %i AS dl ON dl.id = dc.deal_id WHERE dc.contact_id = %i.id';
		if ( isset( $outcomes[ $op ] ) ) {
			$this->params[] = $outcomes[ $op ];
			$sql           .= ' AND dl.outcome = %s';
		}
		$sql .= $this->visible( 'dl' );
		return ( 'has_none' === $op ? 'NOT ' : '' ) . "EXISTS ({$sql})";
	}

	/**
	 * A condition on the contact's company.
	 *
	 * @param string $column name, country or industry.
	 * @param string $op     Text operator.
	 * @param mixed  $value  Value.
	 * @return string|WP_Error
	 */
	private function company( string $column, string $op, $value ) {
		if ( ! in_array( $column, array( 'name', 'country', 'industry' ), true ) ) {
			return $this->bad_op( $column );
		}
		$negative = in_array( $op, array( 'is_not', 'not_contains', 'is_empty' ), true );
		$positive = array(
			'is_not'       => 'is',
			'not_contains' => 'contains',
			'is_empty'     => 'is_not_empty',
		)[ $op ] ?? $op;
		array_push( $this->params, Schema::table( 'companies' ), Schema::table( 'contacts' ) );
		$col   = function () use ( $column ): string {
			$this->params[] = $column;
			return 'co.%i';
		};
		$inner = $this->text_on( $col, $positive, 'country' === $column && is_scalar( $value ) ? strtoupper( (string) $value ) : $value );
		if ( is_wp_error( $inner ) ) {
			return $inner;
		}
		return ( $negative ? 'NOT ' : '' ) . "EXISTS (SELECT 1 FROM %i AS co WHERE co.id = %i.company_id AND {$inner}" . $this->visible( 'co' ) . ')';
	}

	/**
	 * The reader's scope on a related table, pushing its parameter; empty when unrestricted.
	 *
	 * @param string $alias Table alias.
	 */
	private function visible( string $alias ): string {
		if ( null === $this->owner ) {
			return '';
		}
		$this->params[] = $this->owner;
		return " AND ({$alias}.owner_id = %d OR {$alias}.owner_id IS NULL)";
	}

	/**
	 * A condition on a custom field.
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param string               $op    Operator for the field's type.
	 * @param mixed                $value Value.
	 * @return string|WP_Error
	 */
	private function custom( array $field, string $op, $value ) {
		$negations = array(
			'is_not'       => 'is',
			'not_contains' => 'contains',
			'not_in'       => 'in',
			'has_none'     => 'has_any',
			'is_empty'     => 'is_not_empty',
		);
		$negative  = isset( $negations[ $op ] );
		$positive  = $negations[ $op ] ?? $op;

		array_push( $this->params, Schema::table( 'field_values' ), Schema::table( 'contacts' ), (int) $field['id'] );
		$base = "SELECT 1 FROM %i AS fv WHERE fv.object_type = 'contact' AND fv.object_id = %i.id AND fv.field_id = %d";

		$inner = $this->custom_condition( $field, $positive, $value );
		if ( is_wp_error( $inner ) ) {
			return $inner;
		}
		$sql = '' === $inner ? "EXISTS ({$base})" : "EXISTS ({$base} AND {$inner})";
		return $negative ? 'NOT ' . $sql : $sql;
	}

	/**
	 * The positive comparison on fv's typed columns.
	 *
	 * @param array<string, mixed> $field Field definition.
	 * @param string               $op    Positive operator.
	 * @param mixed                $value Value.
	 * @return string|WP_Error Empty when the row's existence is the whole test.
	 */
	private function custom_condition( array $field, string $op, $value ) {
		global $wpdb;
		if ( 'is_not_empty' === $op ) {
			return '';
		}
		switch ( $field['type'] ) {
			case 'number':
				$ops = array(
					'eq'  => '=',
					'gt'  => '>',
					'gte' => '>=',
					'lt'  => '<',
					'lte' => '<=',
				);
				if ( 'between' === $op ) {
					$range = self::values( $value );
					if ( 2 !== count( $range ) || ! self::is_number( $range[0] ) || ! self::is_number( $range[1] ) ) {
						return self::error( __( 'Give both ends of the range.', 'stedica-crm' ) );
					}
					array_push( $this->params, (float) $range[0], (float) $range[1] );
					return 'fv.value_number BETWEEN %f AND %f';
				}
				if ( ! isset( $ops[ $op ] ) || ! self::is_number( $value ) ) {
					return isset( $ops[ $op ] ) ? self::error( __( 'Use a number.', 'stedica-crm' ) ) : $this->bad_op( $op );
				}
				$this->params[] = (float) $value;
				return 'fv.value_number ' . $ops[ $op ] . ' %f';

			case 'date':
				if ( in_array( $op, array( 'on', 'before', 'after' ), true ) ) {
					$date = is_scalar( $value ) ? (string) $value : '';
					if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
						return self::error( __( 'Use a date such as 2026-10-01.', 'stedica-crm' ) );
					}
					$this->params[] = $date;
					return 'fv.value_date ' . array(
						'on'     => '=',
						'before' => '<',
						'after'  => '>',
					)[ $op ] . ' %s';
				}
				if ( in_array( $op, array( 'in_next_days', 'in_last_days' ), true ) ) {
					$days  = max( 0, min( 3650, (int) $value ) );
					$today = wp_date( 'Y-m-d' );
					$other = wp_date( 'Y-m-d', time() + ( 'in_next_days' === $op ? 1 : -1 ) * $days * DAY_IN_SECONDS );
					array_push( $this->params, min( $today, $other ), max( $today, $other ) );
					return 'fv.value_date BETWEEN %s AND %s';
				}
				return $this->bad_op( $op );

			case 'select':
				if ( ! in_array( $op, array( 'is', 'in' ), true ) ) {
					return $this->bad_op( $op );
				}
				$values = array_values( array_intersect( self::values( $value ), \Stedica\CRM\Core\Field_Types::option_values( $field ) ) );
				if ( ! $values ) {
					return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
				}
				return 'fv.value_text IN (' . $this->in_list( $values, '%s' ) . ')';

			case 'multiselect':
				if ( ! in_array( $op, array( 'has_any', 'has_all' ), true ) ) {
					return $this->bad_op( $op );
				}
				$values = array_values( array_intersect( self::values( $value ), \Stedica\CRM\Core\Field_Types::option_values( $field ) ) );
				if ( ! $values ) {
					return self::error( __( 'Choose at least one value for each condition.', 'stedica-crm' ) );
				}
				$likes = array();
				foreach ( $values as $choice ) {
					$this->params[] = '%|' . $wpdb->esc_like( $choice ) . '|%';
					$likes[]        = 'fv.value_text LIKE %s';
				}
				return '(' . implode( 'has_all' === $op ? ' AND ' : ' OR ', $likes ) . ')';

			case 'checkbox':
				if ( ! in_array( $op, array( 'is_true', 'is_false' ), true ) ) {
					return $this->bad_op( $op );
				}
				return 'is_true' === $op ? "fv.value_text = '1'" : "fv.value_text = '0'";

			default: // text, textarea, url, email, phone.
				return $this->text_on( static fn(): string => 'fv.value_text', $op, $value );
		}
	}

	/**
	 * A handle for a contacts column: each call pushes the table and column names and
	 * returns `%i.%i`.
	 *
	 * @param string $column Whitelisted column.
	 * @return callable(): string
	 */
	private function column( string $column ): callable {
		return function () use ( $column ): string {
			$this->params[] = Schema::table( 'contacts' );
			$this->params[] = $column;
			return '%i.%i';
		};
	}

	/**
	 * Placeholders for a list of values, pushing them.
	 *
	 * @param list<int|string> $values      Values.
	 * @param string           $placeholder %s or %d.
	 */
	private function in_list( array $values, string $placeholder ): string {
		$values = array_slice( $values, 0, self::MAX_VALUES );
		foreach ( $values as $value ) {
			$this->params[] = $value;
		}
		return implode( ',', array_fill( 0, count( $values ), $placeholder ) );
	}

	/**
	 * A value or list of values as strings.
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function values( $value ): array {
		$list = is_array( $value ) ? $value : array( $value );
		return array_values( array_map( 'strval', array_filter( $list, 'is_scalar' ) ) );
	}

	/**
	 * UTC start of a site-local day, plus whole days.
	 *
	 * @param string $date Y-m-d.
	 * @param int    $plus Days to add.
	 */
	private static function site_day_start_utc( string $date, int $plus ): ?string {
		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			return null;
		}
		return $day->modify( "+{$plus} days" )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Error for an operator a field does not support.
	 *
	 * @param string $op Operator.
	 */
	private function bad_op( string $op ): WP_Error {
		return self::error(
			/* translators: %s: filter operator. */
			sprintf( __( 'That comparison is not available for this field: %s.', 'stedica-crm' ), $op )
		);
	}

	/**
	 * A 400.
	 *
	 * @param string $message Message.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'stedica_crm_invalid_filter', $message, array( 'status' => 400 ) );
	}
}
