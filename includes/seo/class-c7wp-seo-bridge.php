<?php
/**
 * Fetches Commerce7 route SEO from the external SEO service and prints it.
 *
 * The plugin signs the request, caches the response, and escapes the HTML.
 * Title, schema, and wine-list rules live on the service.
 *
 * @package   wp-commerce7
 * @author    Michael Bourne
 * @license   GPL3
 * @link      https://ursa6.com
 * @since     1.8.2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * SEO bridge for Commerce7 front-end routes.
 */
class C7WP_SEO_Bridge {

	const FRESH_TTL      = 1800;
	const STALE_TTL      = 43200;
	const TIMEOUT        = 3;
	const WIDGET_TIMEOUT = 2;
	const MAX_BODY       = 32768;

	/**
	 * Transient holding the widget types the service builds lists for.
	 */
	const WIDGET_TYPES_KEY = 'c7wp_seo_widget_types';

	/**
	 * Bump when the cached JSON shape changes. Old transients are ignored.
	 */
	const CACHE_VERSION = '2';

	/**
	 * Option holding the latest refused WordPress request. Not autoloaded.
	 */
	const FAILURE_OPTION = 'c7wp_seo_last_failure';

	/**
	 * Cached payload for the current request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $payload = null;

	/**
	 * Cache key that should be refreshed after the response is sent.
	 *
	 * @var string
	 */
	private static $refresh_key = '';

	/**
	 * Whether the collection list has already been printed.
	 *
	 * @var bool
	 */
	private static $list_printed = false;

	/**
	 * Whether a widget list has been printed.
	 *
	 * @var bool
	 */
	private static $widget_list_printed = false;

	/**
	 * Whether the style that hides crawler lists has been printed.
	 *
	 * @var bool
	 */
	private static $style_printed = false;

	/**
	 * Stale widget cache keys to refresh after the response, keyed by transient key.
	 *
	 * @var array<string, array{type: string, data: string}>
	 */
	private static $widget_refresh = array();

	/**
	 * Whether an SEO plugin graph was merged with the Commerce7 schema.
	 *
	 * @var bool
	 */
	private static $schema_merged = false;

	/**
	 * Register hooks.
	 */
	public static function register() {
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'template_redirect', array( __CLASS__, 'prepare' ), 0 );
		add_action( 'wp_head', array( __CLASS__, 'print_head' ), 1 );
		add_filter( 'the_content', array( __CLASS__, 'insert_list' ), 12 );
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'filter_shortcode_widget' ), 10, 3 );
		add_filter( 'render_block', array( __CLASS__, 'filter_block_widget' ), 10, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'enqueue_list_script' ), 1 );
		add_action( 'shutdown', array( __CLASS__, 'refresh_stale' ) );

		add_filter( 'pre_get_document_title', array( __CLASS__, 'filter_title' ) );
		add_filter( 'wpseo_title', array( __CLASS__, 'filter_title' ) );
		add_filter( 'wpseo_metadesc', array( __CLASS__, 'filter_description' ) );
		add_filter( 'wpseo_frontend_presenter_classes', array( __CLASS__, 'filter_yoast_social' ) );
		add_filter( 'wpseo_robots', array( __CLASS__, 'filter_robots_string' ) );

		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'filter_title' ) );
		add_filter( 'rank_math/frontend/description', array( __CLASS__, 'filter_description' ) );
		add_filter( 'rank_math/frontend/robots', array( __CLASS__, 'filter_rank_math_robots' ) );

		add_filter( 'aioseo_title', array( __CLASS__, 'filter_title' ) );
		add_filter( 'aioseo_description', array( __CLASS__, 'filter_description' ) );

		add_filter( 'seopress_titles_title', array( __CLASS__, 'filter_title' ) );
		add_filter( 'seopress_titles_desc', array( __CLASS__, 'filter_description' ) );

		self::register_schema_merge();
		add_action( 'wp_footer', array( __CLASS__, 'print_schema_fallback' ), 1 );
	}

	/**
	 * Merge Commerce7 schema into the first active SEO plugin graph.
	 *
	 * Only one plugin is hooked so two graphs cannot both receive the Product piece.
	 */
	private static function register_schema_merge() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'wpseo_schema_graph', array( __CLASS__, 'filter_seo_schema_graph' ), 20 );
			return;
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			add_filter( 'rank_math/json_ld', array( __CLASS__, 'filter_seo_schema_graph' ), 100 );
			return;
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			add_filter( 'aioseo_schema_output', array( __CLASS__, 'filter_seo_schema_graph' ) );
			return;
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			// Append to the SEOPress graph only when SEOPress already printed one.
			add_filter( 'seopress_schemas_graph', array( __CLASS__, 'filter_seopress_schema_graph' ) );
		}
	}

	/**
	 * Worker endpoint. Override with the c7wp_seo_worker_url filter.
	 *
	 * @return string
	 */
	public static function worker_url() {
		$url = apply_filters( 'c7wp_seo_worker_url', 'https://seo.c7wp.com/v1/meta' );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Widget endpoint. Follows a custom worker URL unless c7wp_seo_widget_url overrides it.
	 *
	 * @return string
	 */
	public static function widget_url() {
		$default = (string) preg_replace( '#/v1/meta$#', '/v1/widget', self::worker_url() );
		$url     = apply_filters( 'c7wp_seo_widget_url', $default );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Load a cached or live payload for this request.
	 */
	public static function prepare() {
		if ( ! self::should_request() ) {
			return;
		}

		$context = self::request_context();
		if ( null === $context ) {
			return;
		}

		$key    = self::cache_key( $context );
		$cached = get_transient( $key );

		if ( is_array( $cached ) && isset( $cached['stored_at'] ) ) {
			self::$payload = $cached;
			$age           = time() - (int) $cached['stored_at'];
			if ( $age >= self::FRESH_TTL && $age < self::STALE_TTL ) {
				self::$refresh_key = $key;
			}
			self::suppress_core_robots();
			return;
		}

		$live = self::fetch( $context );
		if ( is_array( $live ) ) {
			set_transient( $key, $live, self::STALE_TTL );
			self::$payload = $live;
			self::suppress_core_robots();
			return;
		}

		$negative = array(
			'stored_at'   => time(),
			'title'       => '',
			'description' => '',
			'head'        => '',
			'list'        => '',
		);
		set_transient( $key, $negative, 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Print sanitized head tags.
	 */
	public static function print_head() {
		$payload = self::payload();
		if ( ! is_array( $payload ) || '' === $payload['head'] ) {
			return;
		}

		$head = $payload['head'];
		if ( self::schema_plugin_active() && self::catalog_schema() ) {
			$head = self::strip_json_ld( $head );
		}
		if ( '' === $head ) {
			return;
		}

		echo $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- sanitized in sanitize_head().
	}

	/**
	 * Print standalone Commerce7 JSON-LD when no SEO plugin graph was merged.
	 *
	 * Used when no SEO plugin is active, or when the active plugin printed no graph.
	 */
	public static function print_schema_fallback() {
		if ( self::$schema_merged || ! self::schema_plugin_active() ) {
			return;
		}

		$schema = self::catalog_schema();
		if ( ! is_array( $schema ) ) {
			return;
		}

		echo '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD from the sanitized payload.
	}

	/**
	 * Place the wine list after the Commerce7 mount.
	 *
	 * The list stays in the HTML for crawlers that do not run JavaScript.
	 * It is clipped out of the layout, then removed once Commerce7 fills #c7-content.
	 * Whitespace or a non-breaking space inside the mount still counts as empty.
	 *
	 * Hooked at priority 12 so it runs after Elementor replaces the_content
	 * (priority 9) and after do_shortcode (priority 11). The widget HTML,
	 * including #c7-content, is already in the string Elementor returns.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function insert_list( $content ) {
		if ( self::$list_printed || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$payload = self::payload();
		if ( ! is_array( $payload ) || '' === $payload['list'] ) {
			return $content;
		}

		self::$list_printed = true;
		$list               = self::list_markup( $payload['list'] );
		// NBSP as a character or as &nbsp; / &#160; / &#xA0; is still an empty mount.
		$pattern            = '/<div\b[^>]*\bid=(["\'])c7-content\1[^>]*>(?:\s|&nbsp;|&#0*160;|&#x0*a0;|\xC2\xA0)*<\/div>/i';
		$updated            = preg_replace_callback(
			$pattern,
			static function ( $matches ) use ( $list ) {
				return $matches[0] . $list;
			},
			$content,
			1,
			$count
		);

		if ( is_string( $updated ) && $count > 0 ) {
			return $updated;
		}

		return $content . $list;
	}

	/**
	 * Visually hide the crawler list without removing it from the HTML.
	 *
	 * The style prints once per page and follows the list, so the list stays
	 * directly after the Commerce7 mount it describes.
	 *
	 * @param string $list Sanitized list markup.
	 * @return string
	 */
	private static function list_markup( $list ) {
		if ( self::$style_printed ) {
			return $list;
		}
		self::$style_printed = true;
		$style               = '<style>.c7wp-seo-wines{border:0;clip:rect(1px,1px,1px,1px);clip-path:inset(50%);height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;width:1px;white-space:nowrap}</style>';
		return $list . $style;
	}

	/**
	 * Add a crawler list to a [c7wp] widget. Every page builder renders through this shortcode.
	 *
	 * @param string|false $output Shortcode output.
	 * @param string       $tag Shortcode tag.
	 * @param array|string $attr Raw shortcode attributes.
	 * @return string|false
	 */
	public static function filter_shortcode_widget( $output, $tag, $attr ) {
		if ( 'c7wp' !== $tag || ! is_string( $output ) || ! is_array( $attr ) ) {
			return $output;
		}
		$type = isset( $attr['type'] ) ? (string) $attr['type'] : '';
		$data = isset( $attr['data'] ) ? (string) $attr['data'] : '';
		return self::add_widget_list( $output, $type, $data );
	}

	/**
	 * Add a crawler list to a Commerce7 block. Blocks save static HTML, so the
	 * widget's value is read from the mount's first data attribute.
	 *
	 * @param string $content Rendered block HTML.
	 * @param array  $block Parsed block.
	 * @return string
	 */
	public static function filter_block_widget( $content, $block ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( 0 !== strpos( $name, 'c7wp/' ) || ! is_string( $content ) ) {
			return $content;
		}
		if ( ! preg_match( '/\sdata-[a-z-]+=(["\'])([^"\']*)\1/i', $content, $matches ) ) {
			return $content;
		}
		return self::add_widget_list( $content, substr( $name, 5 ), html_entity_decode( $matches[2], ENT_QUOTES ) );
	}

	/**
	 * Place the service's list for one widget directly after the widget's mount.
	 *
	 * @param string $html Widget HTML.
	 * @param string $type Widget type, such as collection.
	 * @param string $data Widget value, such as a collection slug.
	 * @return string
	 */
	private static function add_widget_list( $html, $type, $data ) {
		$data = trim( $data );
		if ( ! preg_match( '/^[a-z0-9_-]{1,32}$/', $type ) || ! preg_match( '/^[A-Za-z0-9._-]{1,120}$/', $data ) ) {
			return $html;
		}
		if ( false !== strpos( $html, 'c7wp-seo-wines' ) || ! self::can_request() ) {
			return $html;
		}
		$types = get_transient( self::WIDGET_TYPES_KEY );
		if ( is_array( $types ) && ! in_array( $type, $types, true ) ) {
			return $html;
		}

		$list = self::widget_list( $type, $data );
		if ( '' === $list ) {
			return $html;
		}
		self::$widget_list_printed = true;
		$markup                    = self::list_markup( $list );

		// Inside the widget wrapper, right after the mount Commerce7 draws into.
		$trimmed = rtrim( $html );
		if ( '</div>' === substr( $trimmed, -6 ) ) {
			return substr( $trimmed, 0, -6 ) . $markup . '</div>';
		}
		return $html . $markup;
	}

	/**
	 * Cached or live list for one widget. Stale entries are refreshed after the response.
	 *
	 * @param string $type Widget type.
	 * @param string $data Widget value.
	 * @return string Sanitized list, or an empty string.
	 */
	private static function widget_list( $type, $data ) {
		$key    = self::widget_cache_key( $type, $data );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['stored_at'] ) ) {
			$age = time() - (int) $cached['stored_at'];
			if ( $age >= self::FRESH_TTL && $age < self::STALE_TTL ) {
				self::$widget_refresh[ $key ] = array(
					'type' => $type,
					'data' => $data,
				);
			}
			return isset( $cached['html'] ) ? (string) $cached['html'] : '';
		}

		$live = self::fetch_widget( $type, $data );
		if ( is_array( $live ) ) {
			set_transient( $key, $live, self::STALE_TTL );
			return $live['html'];
		}

		set_transient(
			$key,
			array(
				'stored_at' => time(),
				'html'      => '',
			),
			2 * MINUTE_IN_SECONDS
		);
		return '';
	}

	/**
	 * Transient key for one widget. Shared by every page that shows the same widget.
	 *
	 * @param string $type Widget type.
	 * @param string $data Widget value.
	 * @return string
	 */
	private static function widget_cache_key( $type, $data ) {
		$options = c7wp_get_settings();
		$tenant  = isset( $options['c7wp_tenant'] ) ? (string) $options['c7wp_tenant'] : '';
		$token   = isset( $options['c7wp_seo_site_token'] ) ? (string) $options['c7wp_seo_site_token'] : '';
		return 'c7wp_seow_' . self::CACHE_VERSION . '_' . md5( $tenant . '|' . $type . '|' . $data . '|' . untrailingslashit( home_url() ) . '|' . hash( 'sha256', $token ) );
	}

	/**
	 * Signed GET for one widget's list.
	 *
	 * @param string $type Widget type.
	 * @param string $data Widget value.
	 * @return array{stored_at: int, html: string}|null
	 */
	private static function fetch_widget( $type, $data ) {
		$options = c7wp_get_settings();
		$tenant  = isset( $options['c7wp_tenant'] ) ? (string) $options['c7wp_tenant'] : '';
		$token   = isset( $options['c7wp_seo_site_token'] ) ? (string) $options['c7wp_seo_site_token'] : '';
		$site    = untrailingslashit( home_url() );
		$url     = self::widget_url();
		if ( '' === $tenant || '' === $token || '' === $url ) {
			return null;
		}

		$timestamp = time();
		$signature = hash_hmac( 'sha256', implode( '|', array( 'widget', $tenant, $type, $data, $timestamp, $site ) ), $token );

		$response = wp_remote_get(
			add_query_arg(
				array(
					'tenant' => rawurlencode( $tenant ),
					'type'   => rawurlencode( $type ),
					'data'   => rawurlencode( $data ),
					'ts'     => $timestamp,
					'site'   => rawurlencode( $site ),
					'sig'    => $signature,
				),
				$url
			),
			array(
				'timeout' => self::WIDGET_TIMEOUT,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			self::remember_failure( $response );
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BODY ) {
			return null;
		}

		$json = json_decode( $body, true );
		if ( ! is_array( $json ) ) {
			self::remember_failure( $response );
			return null;
		}

		self::forget_failure();

		if ( isset( $json['types'] ) && is_array( $json['types'] ) ) {
			$types = array();
			foreach ( $json['types'] as $value ) {
				if ( is_string( $value ) && preg_match( '/^[a-z0-9_-]{1,32}$/', $value ) ) {
					$types[] = $value;
				}
			}
			set_transient( self::WIDGET_TYPES_KEY, $types, self::STALE_TTL );
		}

		return array(
			'stored_at' => time(),
			'html'      => self::sanitize_list( isset( $json['html'] ) ? (string) $json['html'] : '' ),
		);
	}

	/**
	 * Enqueue the script that removes the crawler list after Commerce7 renders.
	 *
	 * Runs on wp_footer before footer scripts print, because the list is only
	 * known once the_content has run.
	 */
	public static function enqueue_list_script() {
		if ( ! self::$list_printed && ! self::$widget_list_printed ) {
			return;
		}

		wp_enqueue_script(
			'c7wp-seo-list',
			C7WP_URI . 'assets/public/js/c7wp-seo-list.js',
			array(),
			C7WP_VERSION,
			true
		);
	}

	/**
	 * Refresh stale cache entries after the page has been sent.
	 */
	public static function refresh_stale() {
		self::refresh_stale_widgets();
		self::refresh_stale_page();
	}

	/**
	 * Refresh stale widget lists seen on this page.
	 */
	private static function refresh_stale_widgets() {
		if ( empty( self::$widget_refresh ) || ! self::can_request() ) {
			return;
		}

		foreach ( self::$widget_refresh as $key => $widget ) {
			$lock = 'c7wp_seo_lock_' . $key;
			if ( get_transient( $lock ) ) {
				continue;
			}
			set_transient( $lock, 1, MINUTE_IN_SECONDS );

			$live = self::fetch_widget( $widget['type'], $widget['data'] );
			if ( is_array( $live ) ) {
				set_transient( $key, $live, self::STALE_TTL );
			}
		}
	}

	/**
	 * Refresh this route's stale page payload.
	 */
	private static function refresh_stale_page() {
		if ( '' === self::$refresh_key || ! self::should_request() ) {
			return;
		}

		$lock = 'c7wp_seo_lock_' . self::$refresh_key;
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );

		$context = self::request_context();
		if ( null === $context ) {
			return;
		}

		$live = self::fetch( $context );
		if ( is_array( $live ) ) {
			set_transient( self::$refresh_key, $live, self::STALE_TTL );
		}
	}

	/**
	 * Replace the document title when the service sent one.
	 *
	 * @param string $title Existing title.
	 * @return string
	 */
	public static function filter_title( $title ) {
		$payload = self::payload();
		if ( ! is_array( $payload ) || '' === $payload['title'] ) {
			return $title;
		}
		return $payload['title'];
	}

	/**
	 * Replace the meta description when the service sent one.
	 *
	 * @param string $description Existing description.
	 * @return string
	 */
	public static function filter_description( $description ) {
		$payload = self::payload();
		if ( ! is_array( $payload ) || '' === $payload['description'] ) {
			return $description;
		}
		return $payload['description'];
	}

	/**
	 * Skip Yoast Open Graph and Twitter tags when the service sent them.
	 *
	 * @param array $presenters Yoast presenter class names.
	 * @return array
	 */
	public static function filter_yoast_social( $presenters ) {
		if ( ! self::head_contains( 'property="og:' ) && ! self::head_contains( 'name="twitter:' ) ) {
			return $presenters;
		}

		$kept = array();
		foreach ( (array) $presenters as $presenter ) {
			if ( ! is_string( $presenter ) ) {
				$kept[] = $presenter;
				continue;
			}
			if ( false !== strpos( $presenter, 'Open_Graph' ) || false !== strpos( $presenter, 'Twitter' ) ) {
				continue;
			}
			$kept[] = $presenter;
		}
		return $kept;
	}

	/**
	 * Force a noindex robots string when the service asked for one.
	 *
	 * @param string $robots Existing robots value.
	 * @return string
	 */
	public static function filter_robots_string( $robots ) {
		if ( self::head_contains( 'noindex' ) ) {
			return 'noindex, nofollow';
		}
		return $robots;
	}

	/**
	 * Force Rank Math robots when the service asked for noindex.
	 *
	 * @param array $robots Rank Math robots directives.
	 * @return array
	 */
	public static function filter_rank_math_robots( $robots ) {
		if ( ! self::head_contains( 'noindex' ) ) {
			return $robots;
		}
		return array(
			'index'  => 'noindex',
			'follow' => 'nofollow',
		);
	}

	/**
	 * Keep the SEO plugin's sitewide schema and attach the Commerce7 page entity.
	 *
	 * Organization, LocalBusiness, WebSite, and similar pieces stay. The WebPage
	 * and breadcrumb are rewritten to the wine or collection URL, and the Product
	 * or ItemList from the service is added to the same graph.
	 *
	 * @param mixed $graph Schema graph from the active SEO plugin.
	 * @return mixed
	 */
	public static function filter_seo_schema_graph( $graph ) {
		$schema = self::catalog_schema();
		if ( ! is_array( $graph ) || ! is_array( $schema ) ) {
			return $graph;
		}

		self::$schema_merged = true;

		return self::merge_schema_graph( $graph, $schema );
	}

	/**
	 * Append Commerce7 schema to the SEOPress @graph when that graph exists.
	 *
	 * SEOPress decides whether sitewide schema is printed. An empty node list
	 * is left alone so the standalone Product or ItemList can print instead.
	 *
	 * @param mixed $nodes Schema nodes collected by SEOPress.
	 * @return mixed
	 */
	public static function filter_seopress_schema_graph( $nodes ) {
		$schema = self::catalog_schema();
		if ( ! is_array( $schema ) || ! is_array( $nodes ) || empty( $nodes ) ) {
			return $nodes;
		}

		self::$schema_merged = true;

		return self::merge_schema_graph( $nodes, $schema );
	}

	/**
	 * Current sanitized payload.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function payload() {
		return self::$payload;
	}

	/**
	 * Whether the sanitized head contains a marker.
	 *
	 * @param string $needle Marker.
	 * @return bool
	 */
	private static function head_contains( $needle ) {
		$payload = self::payload();
		return is_array( $payload ) && '' !== $payload['head'] && false !== strpos( $payload['head'], $needle );
	}

	/**
	 * Whether a supported SEO plugin can own the schema graph.
	 *
	 * @return bool
	 */
	private static function schema_plugin_active() {
		return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' );
	}

	/**
	 * Product or ItemList JSON-LD from the sanitized head.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function catalog_schema() {
		$payload = self::payload();
		if ( ! is_array( $payload ) || '' === $payload['head'] ) {
			return null;
		}
		if ( ! preg_match( '#<script type="application/ld\+json">(.*?)</script>#s', $payload['head'], $matches ) ) {
			return null;
		}

		$data = json_decode( $matches[1], true );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$type = self::schema_type( $data );
		if ( ! in_array( $type, array( 'Product', 'ItemList' ), true ) ) {
			return null;
		}

		return $data;
	}

	/**
	 * Remove JSON-LD scripts from a sanitized head fragment.
	 *
	 * @param string $html Head HTML.
	 * @return string
	 */
	private static function strip_json_ld( $html ) {
		$stripped = preg_replace( '#<script type="application/ld\+json">.*?</script>#s', '', $html );
		return is_string( $stripped ) ? $stripped : $html;
	}

	/**
	 * Merge sitewide SEO plugin pieces with the Commerce7 page entity.
	 *
	 * @param array<mixed>         $graph  Schema graph from the SEO plugin.
	 * @param array<string, mixed> $schema Product or ItemList from the service.
	 * @return array<int, array<string, mixed>>
	 */
	private static function merge_schema_graph( $graph, $schema ) {
		$pieces   = array();
		$page_ids = array();

		foreach ( $graph as $piece ) {
			if ( ! is_array( $piece ) ) {
				continue;
			}
			if ( isset( $piece['@graph'] ) && is_array( $piece['@graph'] ) ) {
				foreach ( $piece['@graph'] as $inner ) {
					if ( is_array( $inner ) ) {
						$pieces[] = $inner;
					}
				}
				continue;
			}
			$pieces[] = $piece;
		}

		$canonical = self::schema_canonical( $schema );
		$name      = isset( $schema['name'] ) ? (string) $schema['name'] : '';
		$desc      = isset( $schema['description'] ) ? (string) $schema['description'] : '';
		$published = self::schema_date( isset( $schema['datePublished'] ) ? $schema['datePublished'] : '' );
		$modified  = self::schema_date( isset( $schema['dateModified'] ) ? $schema['dateModified'] : '' );
		$entity    = self::catalog_schema_piece( $schema, $canonical );
		$kept      = array();
		$has_page  = false;
		$has_crumb = false;

		foreach ( $pieces as $piece ) {
			$type = self::schema_type( $piece );
			if ( self::is_page_schema_type( $type ) ) {
				if ( ! empty( $piece['@id'] ) && is_string( $piece['@id'] ) ) {
					$page_ids[] = $piece['@id'];
				}
				if ( ! empty( $piece['url'] ) && is_string( $piece['url'] ) ) {
					$page_ids[] = $piece['url'];
				}
				$kept[]   = self::rewrite_page_schema( $piece, $canonical, $name, $desc, $entity['@id'], $published, $modified );
				$has_page = true;
				continue;
			}
			if ( 'BreadcrumbList' === $type ) {
				$kept[]    = self::rewrite_breadcrumb_schema( $piece, $canonical, $name );
				$has_crumb = true;
				continue;
			}
			if ( self::is_replaced_schema_type( $type ) ) {
				continue;
			}
			$kept[] = $piece;
		}

		$page_ids = array_values( array_unique( array_filter( $page_ids ) ) );
		if ( ! empty( $page_ids ) && '' !== $canonical ) {
			$kept = self::replace_schema_ids( $kept, $page_ids, $canonical );
		}

		if ( ! $has_page && '' !== $canonical ) {
			$kept[] = self::rewrite_page_schema(
				array(
					'@type' => 'ItemList' === self::schema_type( $schema ) ? 'CollectionPage' : 'WebPage',
				),
				$canonical,
				$name,
				$desc,
				$entity['@id'],
				$published,
				$modified
			);
		}
		if ( ! $has_crumb && '' !== $canonical ) {
			$kept[] = self::rewrite_breadcrumb_schema( array(), $canonical, $name );
		}

		$kept[] = $entity;

		return array_values( $kept );
	}

	/**
	 * Product or ItemList piece with a stable @id and no @context.
	 *
	 * @param array<string, mixed> $schema    Catalog schema.
	 * @param string               $canonical Page URL.
	 * @return array<string, mixed>
	 */
	private static function catalog_schema_piece( $schema, $canonical ) {
		$piece = $schema;
		unset( $piece['@context'], $piece['datePublished'], $piece['dateModified'] );
		$suffix       = 'ItemList' === self::schema_type( $schema ) ? '#itemlist' : '#product';
		$piece['@id'] = ( '' !== $canonical ? $canonical : '' ) . $suffix;
		$piece['url'] = '' !== $canonical ? $canonical : ( isset( $piece['url'] ) ? $piece['url'] : '' );
		if ( '' === $piece['url'] ) {
			unset( $piece['url'] );
		}
		return $piece;
	}

	/**
	 * Point a WebPage-like piece at the Commerce7 URL and entity.
	 *
	 * @param array<string, mixed> $piece     Existing page piece.
	 * @param string               $canonical Page URL.
	 * @param string               $name      Wine or collection name.
	 * @param string               $desc      Page description.
	 * @param string               $entity_id Product or ItemList @id.
	 * @param string               $published Commerce7 created date, or empty.
	 * @param string               $modified  Commerce7 updated date, or empty.
	 * @return array<string, mixed>
	 */
	private static function rewrite_page_schema( $piece, $canonical, $name, $desc, $entity_id, $published, $modified ) {
		if ( '' !== $canonical ) {
			$piece['@id'] = $canonical;
			$piece['url'] = $canonical;
		}
		if ( '' !== $name ) {
			$piece['name'] = $name;
		}
		if ( '' !== $desc ) {
			$piece['description'] = $desc;
		}
		if ( '' !== $published ) {
			$piece['datePublished'] = $published;
		}
		if ( '' !== $modified ) {
			$piece['dateModified'] = $modified;
		}
		if ( '' !== $entity_id ) {
			$piece['mainEntity'] = array( '@id' => $entity_id );
		}
		if ( '' !== $canonical ) {
			$piece['breadcrumb'] = array( '@id' => $canonical . '#breadcrumb' );
		} else {
			unset( $piece['breadcrumb'] );
		}
		return $piece;
	}

	/**
	 * Home plus the current wine or collection.
	 *
	 * @param array<string, mixed> $piece     Existing breadcrumb piece.
	 * @param string               $canonical Page URL.
	 * @param string               $name      Wine or collection name.
	 * @return array<string, mixed>
	 */
	private static function rewrite_breadcrumb_schema( $piece, $canonical, $name ) {
		$home = untrailingslashit( home_url() );
		$piece['@type'] = 'BreadcrumbList';
		if ( '' !== $canonical ) {
			$piece['@id'] = $canonical . '#breadcrumb';
		}
		$piece['itemListElement'] = array(
			array(
				'@type'    => 'ListItem',
				'position' => 1,
				'name'     => get_bloginfo( 'name' ),
				'item'     => $home,
			),
			array(
				'@type'    => 'ListItem',
				'position' => 2,
				'name'     => '' !== $name ? $name : $canonical,
				'item'     => $canonical,
			),
		);
		return $piece;
	}

	/**
	 * Replace old WordPress page IDs with the Commerce7 canonical URL.
	 *
	 * @param array<int, array<string, mixed>> $pieces   Graph pieces.
	 * @param string[]                         $page_ids Old page IDs and URLs.
	 * @param string                           $canonical New page URL.
	 * @return array<int, array<string, mixed>>
	 */
	private static function replace_schema_ids( $pieces, $page_ids, $canonical ) {
		foreach ( $pieces as $index => $piece ) {
			$pieces[ $index ] = self::replace_schema_id_value( $piece, $page_ids, $canonical );
		}
		return $pieces;
	}

	/**
	 * Recursively rewrite page IDs inside one schema value.
	 *
	 * @param mixed    $value     Schema value.
	 * @param string[] $page_ids  Old page IDs and URLs.
	 * @param string   $canonical New page URL.
	 * @return mixed
	 */
	private static function replace_schema_id_value( $value, $page_ids, $canonical ) {
		if ( is_string( $value ) ) {
			foreach ( $page_ids as $page_id ) {
				$base = self::schema_id_base( $page_id );
				if ( $value === $page_id || $value === $base || $value === $base . '/' ) {
					return $canonical;
				}
				$hash = strpos( $value, '#' );
				if ( false === $hash ) {
					continue;
				}
				$value_base = untrailingslashit( substr( $value, 0, $hash ) );
				$fragment   = strtolower( substr( $value, $hash + 1 ) );
				if ( $value_base !== $base || ! self::is_page_schema_fragment( $fragment ) ) {
					continue;
				}
				if ( in_array( $fragment, array( 'breadcrumb', 'breadcrumblist' ), true ) ) {
					return $canonical . '#breadcrumb';
				}
				return $canonical;
			}
			return $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $inner ) {
			$value[ $key ] = self::replace_schema_id_value( $inner, $page_ids, $canonical );
		}
		return $value;
	}

	/**
	 * URL portion of a schema @id, without a trailing slash or fragment.
	 *
	 * @param string $id Schema @id or URL.
	 * @return string
	 */
	private static function schema_id_base( $id ) {
		$hash = strpos( $id, '#' );
		$base = false === $hash ? $id : substr( $id, 0, $hash );
		return untrailingslashit( $base );
	}

	/**
	 * Whether a schema fragment identifies the current page or its breadcrumb.
	 *
	 * Sitewide fragments such as organizationLogo stay on the SEO plugin ID.
	 *
	 * @param string $fragment Fragment without the leading hash.
	 * @return bool
	 */
	private static function is_page_schema_fragment( $fragment ) {
		return in_array( $fragment, array( 'webpage', 'collectionpage', 'itempage', 'breadcrumb', 'breadcrumblist' ), true );
	}

	/**
	 * Commerce7 ISO datetime for schema.org datePublished or dateModified.
	 *
	 * @param mixed $value Date value from the catalog schema.
	 * @return string
	 */
	private static function schema_date( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * Canonical URL for the current catalog schema.
	 *
	 * @param array<string, mixed> $schema Catalog schema.
	 * @return string
	 */
	private static function schema_canonical( $schema ) {
		if ( ! empty( $schema['url'] ) && is_string( $schema['url'] ) ) {
			return untrailingslashit( $schema['url'] );
		}
		$payload = self::payload();
		if ( is_array( $payload ) && preg_match( '#<link rel="canonical" href="([^"]+)">#', $payload['head'], $matches ) ) {
			return untrailingslashit( html_entity_decode( $matches[1], ENT_QUOTES ) );
		}
		return '';
	}

	/**
	 * Primary schema.org type for a piece.
	 *
	 * @param array<string, mixed> $piece Schema piece.
	 * @return string
	 */
	private static function schema_type( $piece ) {
		if ( empty( $piece['@type'] ) ) {
			return '';
		}
		if ( is_array( $piece['@type'] ) ) {
			foreach ( $piece['@type'] as $type ) {
				if ( is_string( $type ) && '' !== $type ) {
					return $type;
				}
			}
			return '';
		}
		return is_string( $piece['@type'] ) ? $piece['@type'] : '';
	}

	/**
	 * Whether this type describes the current page.
	 *
	 * @param string $type Schema type.
	 * @return bool
	 */
	private static function is_page_schema_type( $type ) {
		return in_array( $type, array( 'WebPage', 'CollectionPage', 'ItemPage', 'AboutPage', 'SearchResultsPage' ), true );
	}

	/**
	 * Whether the SEO plugin piece should be replaced by Commerce7 data.
	 *
	 * @param string $type Schema type.
	 * @return bool
	 */
	private static function is_replaced_schema_type( $type ) {
		return in_array( $type, array( 'Article', 'Product', 'ItemList', 'Offer', 'Review', 'FAQPage', 'HowTo' ), true );
	}

	/**
	 * Whether this Commerce7 route should call the SEO service.
	 *
	 * @return bool
	 */
	private static function should_request() {
		return self::can_request() && c7wp_is_frontend_route_request( self::requested_url() );
	}

	/**
	 * Whether this front-end request may call the SEO service at all.
	 *
	 * @return bool
	 */
	private static function can_request() {
		if ( is_admin() || is_feed() || is_preview() || wp_doing_ajax() || wp_doing_cron() ) {
			return false;
		}
		if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
			return false;
		}

		$options = c7wp_get_settings();
		if ( 'yes' !== ( $options['c7wp_enable_seo_bridge'] ?? 'no' ) ) {
			return false;
		}
		if ( '' === ( $options['c7wp_seo_site_token'] ?? '' ) || '' === ( $options['c7wp_tenant'] ?? '' ) ) {
			return false;
		}
		if ( '' === self::worker_url() ) {
			return false;
		}

		return true;
	}

	/**
	 * Tenant, path, and page used for the signature.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function request_context() {
		$options = c7wp_get_settings();
		$tenant  = isset( $options['c7wp_tenant'] ) ? (string) $options['c7wp_tenant'] : '';
		$token   = isset( $options['c7wp_seo_site_token'] ) ? (string) $options['c7wp_seo_site_token'] : '';
		$path    = self::request_path();

		if ( '' === $tenant || '' === $token || '/' === $path ) {
			return null;
		}

		return array(
			'tenant' => $tenant,
			'token'  => $token,
			'path'   => rawurldecode( $path ),
			'page'   => c7wp_has_commerce7_pagination_query() ? (int) wp_unslash( $_GET['page'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'type'   => self::route_type( $path ),
			'site'   => untrailingslashit( home_url() ),
		);
	}

	/**
	 * Public request URL.
	 *
	 * @return string
	 */
	private static function requested_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return home_url( $uri );
	}

	/**
	 * Path sent to the Worker, with a leading slash and no trailing slash.
	 *
	 * @return string
	 */
	private static function request_path() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		if ( '' !== $home && '/' !== $home && 0 === strpos( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}

		$path = '/' . trim( $path, '/' );
		return '/' === $path ? '/' : untrailingslashit( $path );
	}

	/**
	 * Commerce7 route key for a public path.
	 *
	 * Uses the saved custom slugs only when custom routes are enabled.
	 *
	 * @param string $path Request path.
	 * @return string
	 */
	private static function route_type( $path ) {
		$options = c7wp_get_settings();
		$routes  = c7wp_get_default_frontend_routes();

		if ( 'yes' === ( $options['c7wp_enable_custom_routes'] ?? 'no' ) && isset( $options['c7wp_frontend_routes'] ) && is_array( $options['c7wp_frontend_routes'] ) ) {
			$routes = $options['c7wp_frontend_routes'];
		}

		$first = strtok( trim( $path, '/' ), '/' );
		$key   = false !== $first ? array_search( $first, $routes, true ) : false;

		return false === $key ? '' : (string) $key;
	}

	/**
	 * Transient key for a request context.
	 *
	 * @param array<string, mixed> $context Request context.
	 * @return string
	 */
	private static function cache_key( $context ) {
		$token_hash = hash( 'sha256', (string) $context['token'] );
		return 'c7wp_seo_' . self::CACHE_VERSION . '_' . md5( $context['tenant'] . '|' . $context['path'] . '|' . $context['page'] . '|' . $context['type'] . '|' . $context['site'] . '|' . $token_hash );
	}

	/**
	 * Signed GET to the Worker.
	 *
	 * @param array<string, mixed> $context Request context.
	 * @return array<string, mixed>|null
	 */
	private static function fetch( $context ) {
		$timestamp = time();
		// Sign the decoded values. add_query_arg encodes them once for the query string.
		$payload   = implode(
			'|',
			array(
				$context['tenant'],
				$context['path'],
				$context['page'],
				$context['type'],
				$timestamp,
				$context['site'],
			)
		);
		$signature = hash_hmac( 'sha256', $payload, $context['token'] );

		$response = wp_remote_get(
			add_query_arg(
				array(
					'tenant' => $context['tenant'],
					'path'   => $context['path'],
					'page'   => $context['page'],
					'type'   => $context['type'],
					'ts'     => $timestamp,
					'site'   => $context['site'],
					'sig'    => $signature,
				),
				self::worker_url()
			),
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			self::remember_failure( $response );
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BODY ) {
			return null;
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			self::remember_failure( $response );
			return null;
		}

		self::forget_failure();

		return array(
			'stored_at'   => time(),
			'title'       => self::plain_text( $data['title'] ?? '', 180 ),
			'description' => self::plain_text( $data['description'] ?? '', 320 ),
			'head'        => self::sanitize_head( isset( $data['head'] ) ? (string) $data['head'] : '' ),
			'list'        => self::sanitize_list( isset( $data['list'] ) ? (string) $data['list'] : '' ),
		);
	}

	/**
	 * Remember a refused request so wp-admin can show it.
	 *
	 * The same code and status are written at most once every five minutes.
	 *
	 * @param array<string, mixed>|WP_Error $response HTTP response or error.
	 * @return void
	 */
	private static function remember_failure( $response ) {
		$status = 0;
		$code   = '';
		if ( ! is_wp_error( $response ) ) {
			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = wp_remote_retrieve_body( $response );
			$data   = is_string( $body ) ? json_decode( $body, true ) : null;
			if ( is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ) {
				$code = substr( (string) preg_replace( '/[^a-z_]/', '', $data['code'] ), 0, 40 );
			}
		}

		$existing = get_option( self::FAILURE_OPTION );
		if (
			is_array( $existing )
			&& (string) ( $existing['code'] ?? '' ) === $code
			&& (int) ( $existing['status'] ?? 0 ) === $status
			&& (int) ( $existing['at'] ?? 0 ) > time() - 5 * MINUTE_IN_SECONDS
		) {
			return;
		}

		update_option(
			self::FAILURE_OPTION,
			array(
				'code'   => $code,
				'status' => $status,
				'at'     => time(),
			),
			false
		);
	}

	/**
	 * Clear a stored refusal after a page is accepted.
	 *
	 * @return void
	 */
	private static function forget_failure() {
		delete_option( self::FAILURE_OPTION );
	}

	/**
	 * Plain-language notice for a stored refusal.
	 *
	 * @param string $code Machine code from the app, when present.
	 * @param int    $status HTTP status, when the app sent no code.
	 * @return string
	 */
	private static function failure_message( $code, $status ) {
		if ( 'clock_skew' === $code ) {
			return __( 'AI SEO Boost rejected a page request because this site\'s clock is more than two minutes off. Ask your host to correct the server time.', 'wp-commerce7' );
		}
		if ( 'not_entitled' === $code ) {
			return __( 'AI SEO Boost is not active for this Commerce7 account. Open the app in Commerce7 to see why.', 'wp-commerce7' );
		}
		if ( in_array( $code, array( 'signature_mismatch', 'token_revoked' ), true ) || 401 === $status ) {
			return __( 'AI SEO Boost refused the site token. In Commerce7, open AI SEO Boost, copy the current site token, and paste it into SEO site token.', 'wp-commerce7' );
		}
		if ( 403 === $status ) {
			return __( 'AI SEO Boost refused a page request. Open the app in Commerce7 and check the WordPress connection.', 'wp-commerce7' );
		}
		return __( 'AI SEO Boost could not load page data. Open the app in Commerce7 and check the WordPress connection.', 'wp-commerce7' );
	}

	/**
	 * Tell a site administrator when the storefront was refused.
	 *
	 * @return void
	 */
	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) || is_network_admin() ) {
			return;
		}

		$options = c7wp_get_settings();
		if ( 'yes' !== ( $options['c7wp_enable_seo_bridge'] ?? 'no' ) ) {
			return;
		}

		$failure = get_option( self::FAILURE_OPTION );
		if ( ! is_array( $failure ) ) {
			return;
		}
		$at = isset( $failure['at'] ) ? (int) $failure['at'] : 0;
		if ( $at < time() - DAY_IN_SECONDS ) {
			return;
		}

		$code         = isset( $failure['code'] ) ? (string) $failure['code'] : '';
		$status       = isset( $failure['status'] ) ? (int) $failure['status'] : 0;
		$settings_url = admin_url( 'admin.php?page=commerce7' );
		$message      = self::failure_message( $code, $status );
		?>
		<div class="notice notice-error">
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: refusal explanation, 2: plugin settings URL */
						__( '%1$s <a href="%2$s">Open the Commerce7 settings</a>.', 'wp-commerce7' ),
						esc_html( $message ),
						esc_url( $settings_url )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Single-line plain text with a maximum length.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $length Maximum length.
	 * @return string
	 */
	private static function plain_text( $value, $length ) {
		$text = sanitize_text_field( (string) $value );
		if ( strlen( $text ) > $length ) {
			$text = substr( $text, 0, $length );
		}
		return $text;
	}

	/**
	 * Keep only canonical, meta, and JSON-LD tags.
	 *
	 * @param string $html Raw head fragment.
	 * @return string
	 */
	private static function sanitize_head( $html ) {
		if ( '' === $html ) {
			return '';
		}
		if ( strlen( $html ) > self::MAX_BODY ) {
			$html = substr( $html, 0, self::MAX_BODY );
		}

		$out    = '';
		$offset = 0;
		$length = strlen( $html );

		while ( $offset < $length && preg_match( '/<\s*(link|meta|script)\b([^>]*?)>/i', $html, $matches, PREG_OFFSET_CAPTURE, $offset ) ) {
			$tag     = strtolower( $matches[1][0] );
			$tag_end = $matches[0][1] + strlen( $matches[0][0] );
			$inner   = '';

			if ( 'script' === $tag ) {
				$close = stripos( $html, '</script>', $tag_end );
				if ( false === $close ) {
					break;
				}
				$inner  = substr( $html, $tag_end, $close - $tag_end );
				$offset = $close + strlen( '</script>' );
			} else {
				$offset = $tag_end;
			}

			$piece = self::sanitize_head_tag( $tag, self::parse_attrs( $matches[2][0] ), $inner );
			if ( '' !== $piece ) {
				$out .= $piece;
			}
			if ( strlen( $out ) > self::MAX_BODY ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Rebuild one allowed head tag.
	 *
	 * @param string               $tag Tag name.
	 * @param array<string,string> $attrs Attributes.
	 * @param string               $inner Script body.
	 * @return string
	 */
	private static function sanitize_head_tag( $tag, $attrs, $inner ) {
		if ( 'link' === $tag ) {
			$rel  = isset( $attrs['rel'] ) ? strtolower( $attrs['rel'] ) : '';
			$href = isset( $attrs['href'] ) ? $attrs['href'] : '';
			if ( 'canonical' !== $rel || ! self::is_safe_href( $href ) ) {
				return '';
			}
			return '<link rel="canonical" href="' . esc_url( $href ) . '">';
		}

		if ( 'meta' === $tag ) {
			$name     = isset( $attrs['name'] ) ? strtolower( $attrs['name'] ) : '';
			$property = isset( $attrs['property'] ) ? strtolower( $attrs['property'] ) : '';
			$content  = isset( $attrs['content'] ) ? self::plain_text( $attrs['content'], 2000 ) : '';
			if ( '' === $content ) {
				return '';
			}

			if ( 'robots' === $name ) {
				if ( ! preg_match( '/^(noindex|nofollow|index|follow|none|all)(,\s*(noindex|nofollow|index|follow|none|all))*$/', $content ) ) {
					return '';
				}
				return '<meta name="robots" content="' . esc_attr( $content ) . '">';
			}

			if ( 'description' === $name ) {
				return '<meta name="description" content="' . esc_attr( $content ) . '">';
			}

			if ( 0 === strpos( $name, 'twitter:' ) && preg_match( '/^twitter:[a-z0-9_:-]+$/', $name ) ) {
				return '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $content ) . '">';
			}

			if ( 0 === strpos( $property, 'og:' ) && preg_match( '/^og:[a-z0-9_:-]+$/', $property ) ) {
				return '<meta property="' . esc_attr( $property ) . '" content="' . esc_attr( $content ) . '">';
			}

			return '';
		}

		if ( 'script' === $tag ) {
			$type = isset( $attrs['type'] ) ? strtolower( trim( $attrs['type'] ) ) : '';
			if ( 'application/ld+json' !== $type ) {
				return '';
			}
			$json = json_decode( $inner, true );
			if ( ! is_array( $json ) ) {
				return '';
			}
			return '<script type="application/ld+json">' . wp_json_encode( $json ) . '</script>';
		}

		return '';
	}

	/**
	 * Keep the crawler block: a heading, paragraphs, and a same-site wine list.
	 *
	 * @param string $html Raw list fragment.
	 * @return string
	 */
	private static function sanitize_list( $html ) {
		if ( '' === $html ) {
			return '';
		}

		$html = wp_kses(
			$html,
			array(
				'div' => array(
					'class' => true,
				),
				'h1'  => array(),
				'h2'  => array(),
				'p'   => array(),
				'ul'  => array(
					'class' => true,
				),
				'li'  => array(),
				'a'   => array(
					'href' => true,
				),
			)
		);

		$cleaned_class = preg_replace_callback(
			'/ class=(["\'])(.*?)\1/i',
			static function ( $matches ) {
				return 'c7wp-seo-wines' === $matches[2] ? ' class="c7wp-seo-wines"' : '';
			},
			$html
		);
		if ( is_string( $cleaned_class ) ) {
			$html = $cleaned_class;
		}

		$clean = preg_replace_callback(
			'/href=(["\'])(.*?)\1/i',
			static function ( $matches ) {
				$href = html_entity_decode( $matches[2], ENT_QUOTES );
				if ( ! self::is_safe_href( $href ) ) {
					return 'href="#"';
				}
				return 'href="' . esc_url( $href ) . '"';
			},
			$html
		);

		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Relative path or same host as the site.
	 *
	 * @param string $href URL.
	 * @return bool
	 */
	private static function is_safe_href( $href ) {
		if ( '' === $href || '#' === $href[0] ) {
			return false;
		}
		if ( '/' === $href[0] ) {
			return ! isset( $href[1] ) || '/' !== $href[1];
		}

		$host = wp_parse_url( $href, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && is_string( $home ) && strtolower( $host ) === strtolower( $home );
	}

	/**
	 * Parse a tag's attributes. Event-handler attributes are dropped.
	 *
	 * @param string $raw Raw attribute string.
	 * @return array<string, string>
	 */
	private static function parse_attrs( $raw ) {
		$attrs = array();
		if ( ! preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/', $raw, $found, PREG_SET_ORDER ) ) {
			return $attrs;
		}

		foreach ( $found as $attr ) {
			$name = strtolower( $attr[1] );
			if ( 0 === strpos( $name, 'on' ) ) {
				continue;
			}
			$value = '' !== $attr[2] ? $attr[2] : ( '' !== $attr[3] ? $attr[3] : $attr[4] );
			$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES );
		}

		return $attrs;
	}

	/**
	 * Core also prints a robots tag. Remove it when the service sent one.
	 */
	private static function suppress_core_robots() {
		if ( self::head_contains( 'name="robots"' ) ) {
			remove_action( 'wp_head', 'wp_robots', 1 );
		}
	}
}
