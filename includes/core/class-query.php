<?php
/**
 * Fluent Query Builder for entity queries.
 *
 * @package Starter_Shelter
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

/**
 * Fluent interface for building WP_Query with auto-hydration.
 *
 * @since 1.0.0
 */
class Query {

    /**
     * The post type to query.
     *
     * @var string
     */
    private string $post_type;

    /**
     * Meta query conditions.
     *
     * @var array
     */
    private array $meta_query = [];

    /**
     * Taxonomy query conditions.
     *
     * @var array
     */
    private array $tax_query = [];

    /**
     * Post status filter.
     *
     * @var string|array
     */
    private $post_status = 'publish';

    /**
     * Order by field.
     *
     * @var string
     */
    private string $orderby = 'date';

    /**
     * Order direction.
     *
     * @var string
     */
    private string $order = 'DESC';

    /**
     * Meta key for ordering by meta.
     *
     * @var string|null
     */
    private ?string $meta_key = null;

    /**
     * Meta type for ordering.
     *
     * @var string
     */
    private string $meta_type = 'CHAR';

    /**
     * Meta prefix for the entity.
     *
     * @var string
     */
    private string $meta_prefix = '_skdon_';

	/**
	 * Whether to include permalinks in results.
	 *
	 * @since 2.0.0
	 * @var bool
	 */
	private bool $include_permalinks = false;

    /**
     * Additional query args.
     *
     * @var array
     */
    private array $additional_args = [];

    /**
     * Private constructor - use for() factory method.
     */
    private function __construct() {}

    /**
     * Start a new query for a post type.
     *
     * @since 1.0.0
     *
     * @param string $post_type The post type to query.
     * @return self
     */
    public static function for( string $post_type ): self {
        $query            = new self();
        $query->post_type = $post_type;

        $config              = Entity_Hydrator::get_config( $post_type );
        $query->meta_prefix  = $config['meta_prefix'] ?? '_skdon_';

        return $query;
    }

	/**
	 * Include permalinks in hydrated results.
	 *
	 * Adds a 'permalink' key to each item. Use this instead of
	 * looping get_permalink() after paginate().
	 *
	 * @since 2.0.0
	 *
	 * @return self
	 */
	public function withPermalinks(): self {
		$this->include_permalinks = true;
		return $this;
	}

    /**
     * Add a where clause for exact match.
     *
     * @since 1.0.0
     *
     * @param string $field The field name (without prefix).
     * @param mixed  $value The value to match.
     * @return self
     */
    public function where( string $field, $value ): self {
        if ( null === $value || '' === $value ) {
            return $this;
        }

        $this->meta_query[] = [
            'key'   => $this->meta_prefix . $field,
            'value' => $value,
        ];

        return $this;
    }

    /**
     * Filter by a field whose absence implies a default value.
     *
     * Mirrors normalize-on-read defaults: e.g. an empty or missing
     * `_skdon_dedication_type` reads as 'memory'. A plain equality
     * (see {@see where()}) would then disagree with what's displayed —
     * filtering by the default value must ALSO match rows where the meta
     * is missing or empty. Filtering by a non-default value stays a plain
     * equality.
     *
     * @since 2.1.0
     *
     * @param string $field   The field name (without prefix).
     * @param mixed  $value   The value to match.
     * @param mixed  $default The value an absent/empty meta normalizes to.
     * @return self
     */
    public function whereDefaulted( string $field, $value, $default ): self {
        if ( null === $value || '' === $value ) {
            return $this;
        }

        $key = $this->meta_prefix . $field;

        if ( $value === $default ) {
            $this->meta_query[] = [
                'relation' => 'OR',
                [ 'key' => $key, 'value' => $value ],
                [ 'key' => $key, 'compare' => 'NOT EXISTS' ],
                [ 'key' => $key, 'value' => '', 'compare' => '=' ],
            ];
        } else {
            $this->meta_query[] = [
                'key'   => $key,
                'value' => $value,
            ];
        }

        return $this;
    }

    /**
     * Add a where clause with comparison operator.
     *
     * @since 1.0.0
     *
     * @param string $field   The field name.
     * @param mixed  $value   The value to compare.
     * @param string $compare The comparison operator.
     * @param string $type    Optional meta type.
     * @return self
     */
    public function whereCompare( string $field, $value, string $compare, string $type = 'CHAR' ): self {
        if ( null === $value ) {
            return $this;
        }

        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'value'   => $value,
            'compare' => $compare,
            'type'    => $type,
        ];

        return $this;
    }

    /**
     * Add a date range filter.
     *
     * @since 1.0.0
     *
     * @param string      $field The date field name.
     * @param string|null $from  Start date (Y-m-d).
     * @param string|null $to    End date (Y-m-d).
     * @return self
     */
    public function whereDateBetween( string $field, ?string $from, ?string $to ): self {
        if ( ! $from && ! $to ) {
            return $this;
        }

        $key = $this->meta_prefix . $field;

        if ( $from && $to ) {
            $this->meta_query[] = [
                'key'     => $key,
                'value'   => [ $from, $to ],
                'compare' => 'BETWEEN',
                'type'    => 'DATE',
            ];
        } elseif ( $from ) {
            $this->meta_query[] = [
                'key'     => $key,
                'value'   => $from,
                'compare' => '>=',
                'type'    => 'DATE',
            ];
        } else {
            $this->meta_query[] = [
                'key'     => $key,
                'value'   => $to,
                'compare' => '<=',
                'type'    => 'DATE',
            ];
        }

        return $this;
    }

    /**
     * Add a date range filter on a field, or where a post has none, on
     * another: a membership's paid_date, which only a renewal has, or else
     * its start_date (#87).
     *
     * @param string $field    The date field read first.
     * @param string $fallback The date field read without it.
     * @param string $from     Start date (Y-m-d).
     * @param string $to       End date (Y-m-d).
     * @return self
     */
    public function whereDateBetweenEither( string $field, string $fallback, string $from, string $to ): self {
        $this->meta_query[] = [
            'relation' => 'OR',
            [
                'key'     => $this->meta_prefix . $field,
                'value'   => [ $from, $to ],
                'compare' => 'BETWEEN',
                'type'    => 'DATE',
            ],
            [
                [
                    'key'     => $this->meta_prefix . $field,
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key'     => $this->meta_prefix . $fallback,
                    'value'   => [ $from, $to ],
                    'compare' => 'BETWEEN',
                    'type'    => 'DATE',
                ],
            ],
        ];

        return $this;
    }

    /**
     * Filter by year.
     *
     * @since 1.0.0
     *
     * @param string   $field The date field name.
     * @param int|null $year  The year to filter by.
     * @return self
     */
    public function whereYear( string $field, ?int $year ): self {
        if ( ! $year ) {
            return $this;
        }
        return $this->whereDateBetween( $field, "$year-01-01", "$year-12-31" );
    }

    /**
     * Filter by taxonomy terms.
     *
     * @since 1.0.0
     *
     * @param string    $taxonomy The taxonomy name.
     * @param int|int[] $terms    Term ID(s) to filter by.
     * @param string    $field    The term field to use.
     * @return self
     */
    public function whereInTaxonomy( string $taxonomy, $terms, string $field = 'term_id' ): self {
        if ( ! $terms ) {
            return $this;
        }

        $this->tax_query[] = [
            'taxonomy' => $taxonomy,
            'field'    => $field,
            'terms'    => (array) $terms,
        ];

        return $this;
    }

    /**
     * Add a LIKE search on a field.
     *
     * @since 1.0.0
     *
     * @param string      $field The field name.
     * @param string|null $term  The search term.
     * @return self
     */
    public function search( string $field, ?string $term ): self {
        if ( ! $term ) {
            return $this;
        }

        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'value'   => $term,
            'compare' => 'LIKE',
        ];

        return $this;
    }

    /**
     * Add a LIKE search across multiple fields (OR).
     *
     * @since 1.0.0
     *
     * @param array       $fields Array of field names.
     * @param string|null $term   The search term.
     * @return self
     */
    public function searchMultiple( array $fields, ?string $term ): self {
        if ( ! $term || empty( $fields ) ) {
            return $this;
        }

        $or_clauses = [ 'relation' => 'OR' ];

        foreach ( $fields as $field ) {
            $or_clauses[] = [
                'key'     => $this->meta_prefix . $field,
                'value'   => $term,
                'compare' => 'LIKE',
            ];
        }

        $this->meta_query[] = $or_clauses;

        return $this;
    }

    /**
     * Add an IN clause.
     *
     * @since 1.0.0
     *
     * @param string $field  The field name.
     * @param array  $values Array of values.
     * @return self
     */
    public function whereIn( string $field, array $values ): self {
        if ( empty( $values ) ) {
            return $this;
        }

        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'value'   => $values,
            'compare' => 'IN',
        ];

        return $this;
    }

    /**
     * Add a NOT IN clause.
     *
     * @since 1.0.0
     *
     * @param string $field  The field name.
     * @param array  $values Array of values to exclude.
     * @return self
     */
    public function whereNotIn( string $field, array $values ): self {
        if ( empty( $values ) ) {
            return $this;
        }

        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'value'   => $values,
            'compare' => 'NOT IN',
        ];

        return $this;
    }

    /**
     * Filter for non-null/non-empty values.
     *
     * @since 1.0.0
     *
     * @param string $field The field name.
     * @return self
     */
    public function whereExists( string $field ): self {
        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'compare' => 'EXISTS',
        ];

        $this->meta_query[] = [
            'key'     => $this->meta_prefix . $field,
            'value'   => '',
            'compare' => '!=',
        ];

        return $this;
    }

    /**
     * Filter to posts where a meta key does NOT exist (or is empty).
     *
     * Inverse of whereExists(). Finds posts that have never had this
     * meta set, or where it was deleted.
     *
     * @since 2.1.0
     *
     * @param string $field The meta field name (without prefix).
     * @return self
     */
    public function whereNotExists( string $field ): self {
        $this->meta_query[] = [
            'relation' => 'OR',
            [
                'key'     => $this->meta_prefix . $field,
                'compare' => 'NOT EXISTS',
            ],
            [
                'key'     => $this->meta_prefix . $field,
                'value'   => '',
                'compare' => '=',
            ],
        ];

        return $this;
    }

    /**
     * Set the post status filter.
     *
     * @since 1.0.0
     *
     * @param string|array $status Post status(es).
     * @return self
     */
    public function status( $status ): self {
        $this->post_status = $status;
        return $this;
    }

    /**
     * Set the order by field and direction.
     *
     * @since 1.0.0
     *
     * @param string $field     The field to order by.
     * @param string $direction Order direction.
     * @param string $type      Meta type for meta ordering.
     * @return self
     */
    public function orderBy( string $field, string $direction = 'DESC', string $type = 'CHAR' ): self {
        $this->order = strtoupper( $direction );

        $standard = [ 'date', 'title', 'ID', 'modified', 'rand', 'menu_order', 'author', 'name' ];

        if ( in_array( $field, $standard, true ) ) {
            $this->orderby  = $field;
            $this->meta_key = null;
        } else {
            $this->orderby   = 'meta_value';
            $this->meta_key  = $this->meta_prefix . $field;
            $this->meta_type = $type;

            if ( in_array( $type, [ 'NUMERIC', 'DECIMAL' ], true ) ) {
                $this->orderby = 'meta_value_num';
            }
        }

        return $this;
    }

    /**
     * Add additional WP_Query args.
     *
     * @since 1.0.0
     *
     * @param array $args Additional args to merge.
     * @return self
     */
    public function withArgs( array $args ): self {
        $this->additional_args = array_merge( $this->additional_args, $args );
        return $this;
    }

    /**
     * Execute the query with pagination.
     *
     * @since 1.0.0
     *
     * @param int $page     Current page number.
     * @param int $per_page Items per page.
     * @return array{items: array, total: int, total_pages: int, page: int, per_page: int}
     */
    public function paginate( int $page = 1, int $per_page = 10 ): array {
        $args     = $this->build_args( $page, $per_page );
        $wp_query = new \WP_Query( $args );

		$items = $this->include_permalinks
			? Entity_Hydrator::hydrate_many_with_permalinks( $wp_query->posts, $this->post_type )
			: Entity_Hydrator::hydrate_many( $wp_query->posts, $this->post_type );

        return [
            'items'       => $items,
            'total'       => $wp_query->found_posts,
            'total_pages' => $wp_query->max_num_pages,
            'page'        => $page,
            'per_page'    => $per_page,
        ];
    }

    /**
     * Get all results without pagination.
     *
     * @since 1.0.0
     *
     * @param int $limit Maximum number of results (-1 for all).
     * @return array Array of hydrated entities.
     */
    public function get( int $limit = -1 ): array {
        $args             = $this->build_args( 1, $limit );
        $args['nopaging'] = true;
        unset( $args['paged'] );

        $wp_query = new \WP_Query( $args );

        return $this->include_permalinks
			? Entity_Hydrator::hydrate_many_with_permalinks( $wp_query->posts, $this->post_type )
			: Entity_Hydrator::hydrate_many( $wp_query->posts, $this->post_type );
    }

    /**
     * Get the first result only.
     *
     * @since 1.0.0
     *
     * @return array|null The first entity or null.
     */
    public function first(): ?array {
        $results = $this->paginate( 1, 1 );
        return $results['items'][0] ?? null;
    }

    /**
     * Get count only (optimized).
     *
     * @since 1.0.0
     *
     * @return int The count.
     */
    public function count(): int {
        $args           = $this->build_args( 1, 1 );
        $args['fields'] = 'ids';

        return ( new \WP_Query( $args ) )->found_posts;
    }

    /**
     * Check if any results exist.
     *
     * @since 1.0.0
     *
     * @return bool Whether any results exist.
     */
    public function exists(): bool {
        return $this->count() > 0;
    }

    /**
     * Get post IDs only.
     *
     * @since 1.0.0
     *
     * @param int $limit Maximum number of IDs.
     * @return int[] Array of post IDs.
     */
    public function pluckIds( int $limit = -1 ): array {
        $args             = $this->build_args( 1, $limit );
        $args['fields']   = 'ids';
        $args['nopaging'] = true;
        unset( $args['paged'] );

        return ( new \WP_Query( $args ) )->posts;
    }

    /**
     * Calculate sum of a numeric field.
     *
     * @since 1.0.0
     *
     * @param string $field The field to sum.
     * @return float The sum.
     */
    public function sum( string $field ): float {
        // Resolve the matching post IDs via WP_Query so every filter Query
        // supports — meta_query (incl. OR groups), tax_query, date_query,
        // search, post__in — applies correctly. The previous implementation
        // hand-built joins from meta_query only, silently ignoring
        // taxonomy and OR-grouped filters.
        $ids = $this->pluckIds();
        if ( empty( $ids ) ) {
            return 0.0;
        }

        global $wpdb;
        $meta_key     = $this->meta_prefix . $field;
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return (float) $wpdb->get_var( $wpdb->prepare(
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the only interpolated parts are $wpdb table properties and a generated %d placeholder list; every user value is bound through $wpdb->prepare().
            "SELECT COALESCE( SUM( CAST( meta_value AS DECIMAL(15,2) ) ), 0 )
             FROM {$wpdb->postmeta}
             WHERE post_id IN ( $placeholders ) AND meta_key = %s",
            ...array_merge( $ids, [ $meta_key ] )
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        ) );
    }

    /**
     * Build WP_Query arguments.
     *
     * @since 1.0.0
     *
     * @param int $page     Page number.
     * @param int $per_page Items per page.
     * @return array WP_Query args.
     */
    private function build_args( int $page, int $per_page ): array {
        $args = [
            'post_type'      => $this->post_type,
            'post_status'    => $this->post_status,
            'posts_per_page' => $per_page,
            'paged'          => $page,
            'order'          => $this->order,
            'orderby'        => $this->orderby,
        ];

        if ( ! empty( $this->meta_query ) ) {
            $args['meta_query'] = $this->meta_query;
        }

        if ( ! empty( $this->tax_query ) ) {
            $args['tax_query'] = $this->tax_query;
        }

        if ( $this->meta_key ) {
            $args['meta_key']  = $this->meta_key;
            $args['meta_type'] = $this->meta_type;
        }

        if ( ! empty( $this->additional_args ) ) {
            $args = array_merge( $args, $this->additional_args );
        }

        return $args;
    }
}
