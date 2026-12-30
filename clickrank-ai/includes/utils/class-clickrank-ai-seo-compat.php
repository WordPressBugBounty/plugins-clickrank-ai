<?php
/**
 * Handles compatibility with popular SEO plugins.
 *
 * @link       https://clickrank.ai/
 * @since      3.1.0
 *
 * @package    ClickRank_AI
 * @subpackage ClickRank_AI/includes/utils
 */
class ClickRank_AI_SEO_Compat {

	private static $wp_hook_added = false;
	private static $master_instance = null;
	private $homepage_description = '';
	private $homepage_title = '';

	public function __construct() {
		// Only add the wp hook once to prevent duplicate overrides
		if ( ! self::$wp_hook_added ) {
			// Store the first instance as the master instance
			self::$master_instance = $this;
			// Add hook using the master instance
			add_action( 'wp', [ self::$master_instance, 'init_overrides' ], 1 );
			self::$wp_hook_added = true;
		}
	}

	/**
	 * Initialize SEO overrides
	 */
	public function init_overrides() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		// Improved homepage detection
		$current_url = home_url( $_SERVER['REQUEST_URI'] ?? '' );
		$home_url = home_url();
		$is_homepage = ( rtrim( $current_url, '/' ) === rtrim( $home_url, '/' ) );

		// Homepage overrides - improved detection
		if ( is_front_page() || is_home() || $is_homepage ) {
			$this->setup_homepage_overrides();
		}

		// Post overrides
		if ( is_singular() ) {
			$this->setup_post_overrides();
		}
	}

	/**
	 * Setup homepage overrides
	 */
	private function setup_homepage_overrides() {
		// Only check our ClickRank AI options - don't fallback to SEO plugin raw templates
		$title = get_option( '_clickrank_ai_homepage_title', '' );
		$description = get_option( '_clickrank_ai_homepage_description', '' );
		$schema = get_option( '_clickrank_ai_homepage_schema', '' );
		$canonical = get_option( '_clickrank_ai_homepage_canonical', '' );

		// Only override if we have actual ClickRank AI data
		// This prevents showing raw RankMath templates like %sitename% %sep%
		if ( ! empty( $title ) ) {
			// Store title for buffer processing
			$this->homepage_title = $title;
			$this->override_title( $title );
		}

		if ( ! empty( $description ) ) {
			// Store description for buffer processing
			$this->homepage_description = $description;
		}
		
		// Start output buffering if we have either title or description to process
		if ( ! empty( $title ) || ! empty( $description ) ) {
			add_action( 'template_redirect', [ $this, 'start_homepage_buffer' ], 1 );
		}

		// REMOVED: Schema output moved to end_buffer_and_clean() to avoid duplicates
		// Schema will be added through the buffer cleaning process

		if ( ! empty( $canonical ) && get_option( 'clickrank_ai_enable_canonical_opt' ) ) {
			$this->override_canonical( self::current_canonical( $canonical, home_url( '/' ) ) );
		}

		// NOTE: Schema is NOT added here to avoid duplicates
		// Schema will be added via buffer processing in end_buffer_and_clean()
	}

	/**
	 * Setup post overrides
	 */
	private function setup_post_overrides() {
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		// Check for ClickRank AI data first, then SEO plugin data (for webhook compatibility)
		// Only ClickRank's own fields: what it saved into an SEO plugin's field, that plugin
		// already prints (overriding it with itself only added a title script).
		$title       = get_post_meta( $post_id, '_clickrank_ai_seo_title', true );
		$description = get_post_meta( $post_id, '_clickrank_ai_meta_description', true );
		if ( empty( $title ) && self::is_own_key( $this->get_seo_meta_key( 'title' ) ) ) {
			$title = get_post_meta( $post_id, $this->get_seo_meta_key( 'title' ), true );
		}
		if ( empty( $description ) && self::is_own_key( $this->get_seo_meta_key( 'description' ) ) ) {
			$description = get_post_meta( $post_id, $this->get_seo_meta_key( 'description' ), true );
		}

		// Only override if we have actual content AND it doesn't contain template variables
		if ( ! empty( $title ) && ! $this->contains_template_variables( $title ) ) {
			$this->override_title( $title );
		}

		if ( ! empty( $description ) && ! $this->contains_template_variables( $description ) ) {
			$this->override_meta_description( $description );
		}
	}

	/**
	 * Check if content contains SEO plugin template variables
	 */
	private function contains_template_variables( $content ) {
		if ( empty( $content ) ) {
			return false;
		}

		// Common SEO plugin template variables
		$template_patterns = [
			'%sep%', '%sitename%', '%page%', '%title%', '%excerpt%', '%category%', '%tag%',
			'%author%', '%date%', '%modified%', '%%sitedesc%%', '%%focuskw%%', '%%primary_category%%',
			'%%term_title%%', '%%term_description%%', '%%post_title%%', '%%post_excerpt%%',
			'%%sitename%%', '%%sep%%', '%%page%%', '%siteTitle%', '%pageTitle%', '%separator%'
		];

		foreach ( $template_patterns as $pattern ) {
			if ( stripos( $content, $pattern ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gets the appropriate meta key for a given SEO field based on active plugins.
	 *
	 * @param string $type 'title' or 'description'.
	 * @return string The meta key.
	 */
	public function get_seo_meta_key( $type = 'description' ) {
		$is_title = ( 'title' === $type );

		if ( defined( 'WPSEO_VERSION' ) ) {
			return $is_title ? '_yoast_wpseo_title' : '_yoast_wpseo_metadesc';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return $is_title ? 'rank_math_title' : 'rank_math_description';
		}
		if ( function_exists( 'aioseo' ) ) {
			return $is_title ? 'aioseo_title' : 'aioseo_description';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return $is_title ? '_seopress_titles_title' : '_seopress_titles_desc';
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return $is_title ? '_genesis_title' : '_genesis_description';
		}

		// Fallback meta key.
		return $is_title ? '_clickrank_ai_seo_title' : '_clickrank_ai_meta_description';
	}

	public function override_title( $title ) {
		// Only override when we have actual content to prevent showing raw templates
		if ( empty( $title ) ) {
			return;
		}
		
		// For titles, preserve ampersands and decode any existing HTML entities
		$clean_title = html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES, 'UTF-8' );

		// Use maximum possible priority to override ALL SEO plugins
		$max_priority = PHP_INT_MAX;
		
		// Yoast SEO overrides
		if ( defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'wpseo_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'wpseo_opengraph_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'wpseo_twitter_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
		}
		
		// RankMath SEO overrides - comprehensive list
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			add_filter( 'rank_math/frontend/title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'rank_math/opengraph/facebook/title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'rank_math/opengraph/twitter/title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'rank_math_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'rank_math/head/title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
		}
		
		// All in One SEO overrides
		if ( function_exists( 'aioseo' ) ) {
			add_filter( 'aioseo_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'aioseo_facebook_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'aioseo_twitter_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
		}

		// SEOPress and The SEO Framework
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			add_filter( 'seopress_titles_title', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			add_filter( 'the_seo_framework_title_from_generation', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
			add_filter( 'the_seo_framework_title_from_custom_field', function() use ( $clean_title ) {
				return $clean_title;
			}, $max_priority );
		}

		// WordPress core title overrides with absolute maximum priority
		add_filter( 'pre_get_document_title', function() use ( $clean_title ) {
			return $clean_title;
		}, $max_priority );
		
		add_filter( 'wp_title', function() use ( $clean_title ) {
			return $clean_title;
		}, $max_priority );
		
		add_filter( 'document_title_parts', function( $parts ) use ( $clean_title ) {
			$parts['title'] = $clean_title;
			return $parts;
		}, $max_priority );
		
		add_filter( 'wp_get_document_title', function() use ( $clean_title ) {
			return $clean_title;
		}, $max_priority );

		// Additional JavaScript override for persistent SEO plugins
		if ( ! empty( $clean_title ) ) {
			add_action( 'wp_head', function() use ( $clean_title ) {
				?>
				<script>
				document.addEventListener('DOMContentLoaded', function() {
					document.title = <?php echo wp_json_encode( $clean_title, JSON_HEX_TAG ); ?>;
				});
				</script>
				<?php
			}, 9999 );
		}
	}

	public function override_meta_description( $description ) {
		// Only override when we have actual content to prevent showing raw templates  
		if ( empty( $description ) ) {
			return;
		}
		
		$clean_description = html_entity_decode( wp_strip_all_tags( $description ), ENT_QUOTES, 'UTF-8' );

		// Override all SEO plugin descriptions with maximum priority
		$max_priority = PHP_INT_MAX;
		
		// Yoast SEO description overrides
		if ( defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'wpseo_metadesc', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'wpseo_opengraph_desc', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'wpseo_twitter_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
		}
		
		// RankMath description overrides - comprehensive list
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			add_filter( 'rank_math/frontend/description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'rank_math/opengraph/facebook/description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'rank_math/opengraph/twitter/description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			// Additional RankMath filters
			add_filter( 'rank_math_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
		}
		
		// All in One SEO description overrides
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			add_filter( 'seopress_titles_desc', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
		}
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			add_filter( 'the_seo_framework_custom_field_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'the_seo_framework_generated_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
		}

		if ( function_exists( 'aioseo' ) ) {
			add_filter( 'aioseo_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'aioseo_facebook_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
			add_filter( 'aioseo_twitter_description', function() use ( $clean_description ) {
				return $clean_description;
			}, $max_priority );
		}

		// No additional buffering needed - direct injection above handles it
		
	}


	/**
	 * Whether ClickRank must print a meta key's value itself: its own keys, and
	 * All in One SEO's, which AIOSEO 4 never reads (it keeps its own table).
	 * Yoast, Rank Math, SEOPress and The SEO Framework print their fields
	 * themselves; printing them again only moved and duplicated their tags.
	 */
	public static function is_own_key( $meta_key ) {
		return 0 === strpos( (string) $meta_key, '_clickrank_ai_' ) || in_array( $meta_key, [ 'aioseo_title', 'aioseo_description' ], true );
	}

	/**
	 * Starts an output buffer to capture the HTML head.
	 */
	public function start_buffer() {
		ob_start();
	}

	/**
	 * Ends the wp_head buffer and swaps in ClickRank's values.
	 *
	 * The buffer holds only what wp_head printed (no <head> tags). Only a
	 * field ClickRank has a value for is touched: its duplicates are removed
	 * and ClickRank's tag is added. Everything else the site and its SEO
	 * plugin print stays as it was: og:image, twitter:image, and every
	 * JSON-LD block whose @type ClickRank's schema does not replace
	 * (3.3.5 stripped them all, even with nothing to put back).
	 *
	 * @param string $our_schema JSON-LD as stored (a JSON string).
	 */
	public function end_buffer_and_clean( $our_schema, $our_description = '', $our_canonical = '', $our_title = '' ) {
		if ( ob_get_level() < 1 ) {
			return;
		}
		$html     = (string) ob_get_clean();
		$original = $html;

		$schema = '';
		$types  = [];
		if ( ! empty( $our_schema ) ) {
			$decoded = json_decode( (string) $our_schema, true );
			if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) {
				$schema = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
				$types  = self::schema_types( $decoded );
			}
		}

		$tags = '';

		if ( '' !== $schema ) {
			// Drop only the blocks describing what ours describes (same @type), keep the rest.
			$html  = preg_replace_callback( '/<script\b[^>]*type\s*=\s*["\']application\/ld\+json["\'][^>]*>([\s\S]*?)<\/script>/i', function ( $m ) use ( $types ) {
				if ( false !== strpos( $m[0], 'data-source="clickrank-ai"' ) ) {
					return '';
				}
				$theirs = json_decode( trim( $m[1] ), true );
				if ( ! is_array( $theirs ) || ! array_intersect( self::schema_types( $theirs ), $types ) ) {
					return $m[0];
				}
				// A graph (Yoast, Rank Math) keeps its other nodes: Organization, WebSite, breadcrumbs.
				if ( isset( $theirs['@graph'] ) && is_array( $theirs['@graph'] ) ) {
					$kept = array_values( array_filter( $theirs['@graph'], function ( $node ) use ( $types ) {
						return ! array_intersect( self::schema_types( $node ), $types );
					} ) );
					if ( $kept ) {
						$theirs['@graph'] = $kept;
						// Plain concatenation: JSON as a regex replacement would read "$1" in it as a back-reference.
						return substr( $m[0], 0, strpos( $m[0], '>' ) + 1 ) . wp_json_encode( $theirs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . '</script>';
					}
				}
				return '';
			}, $html );
			$tags .= '<script type="application/ld+json" class="clickrank-ai-schema" data-source="clickrank-ai">' . $schema . '</script>' . "\n";
		}

		if ( ! empty( $our_description ) ) {
			$desc  = esc_attr( html_entity_decode( wp_strip_all_tags( $our_description ), ENT_QUOTES, 'UTF-8' ) );
			$html  = self::drop_meta( $html, [ 'name="description"', 'property="og:description"', 'name="twitter:description"' ] );
			$tags .= '<meta name="description" content="' . $desc . '">' . "\n"
				. '<meta property="og:description" content="' . $desc . '">' . "\n"
				. '<meta name="twitter:description" content="' . $desc . '">' . "\n";
		}

		if ( ! empty( $our_canonical ) ) {
			$canonical = esc_url( $our_canonical );
			$html      = is_string( $html ) ? preg_replace( '/<link\b[^>]*rel\s*=\s*["\']canonical["\'][^>]*>\s*/i', '', $html ) : $html;
			$html      = self::drop_meta( $html, [ 'property="og:url"' ] );
			$tags     .= '<link rel="canonical" href="' . $canonical . '" />' . "\n" . '<meta property="og:url" content="' . $canonical . '" />' . "\n";
		}

		if ( ! empty( $our_title ) ) {
			$title = esc_attr( html_entity_decode( wp_strip_all_tags( $our_title ), ENT_QUOTES, 'UTF-8' ) );
			$html  = self::drop_meta( $html, [ 'property="og:title"', 'name="twitter:title"' ] );
			$tags .= '<meta property="og:title" content="' . $title . '">' . "\n" . '<meta name="twitter:title" content="' . $title . '">' . "\n";
		}

		// A regex that failed (backtrack limit) returns null: print what WordPress printed.
		// The result can only lose the tags we replace, never most of the head.
		if ( ! is_string( $html ) || ( strlen( $original ) > 0 && strlen( $html ) < strlen( $original ) * 0.5 && strlen( $original ) > 2000 ) ) {
			ClickRank_AI_Logger::error( 'Head tags could not be processed; printed unchanged' );
			echo $original; // phpcs:ignore WordPress.Security.EscapeOutput -- WordPress's own head output.
			return;
		}

		echo $html . $tags; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
	}

	/**
	 * Clears a post from WordPress's object cache and from the page cache
	 * plugins most sites run, so a change shows at once instead of when the
	 * cached page expires. Each call runs only when that plugin is active.
	 *
	 * @param int $post_id 0 for the home page (the whole cache is cleared where only that is possible).
	 */
	public static function purge_caches( $post_id = 0 ) {
		$post_id = (int) $post_id;
		if ( $post_id ) {
			clean_post_cache( $post_id );
		}
		if ( function_exists( 'rocket_clean_post' ) && $post_id ) {
			rocket_clean_post( $post_id );
		} elseif ( function_exists( 'rocket_clean_home' ) ) {
			rocket_clean_home();
		}
		do_action( 'litespeed_purge_post', $post_id ); // LiteSpeed Cache.
		if ( function_exists( 'w3tc_flush_post' ) && $post_id ) {
			w3tc_flush_post( $post_id );
		}
		if ( function_exists( 'wp_cache_post_change' ) && $post_id ) {
			wp_cache_post_change( $post_id ); // WP Super Cache.
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) && $post_id ) {
			wpfc_clear_post_cache_by_id( $post_id ); // WP Fastest Cache.
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $post_id ? get_permalink( $post_id ) : home_url( '/' ) ); // SiteGround.
		}
		do_action( 'cache_enabler_clear_page_cache_by_post', $post_id ); // Cache Enabler.
	}

	/**
	 * Every @type in a JSON-LD value, through @graph and lists.
	 *
	 * @return string[]
	 */
	private static function schema_types( $node ) {
		$types = [];
		if ( ! is_array( $node ) ) {
			return $types;
		}
		if ( isset( $node['@type'] ) ) {
			foreach ( (array) $node['@type'] as $type ) {
				if ( is_string( $type ) ) {
					$types[] = $type;
				}
			}
		}
		$children = isset( $node['@graph'] ) && is_array( $node['@graph'] ) ? $node['@graph'] : ( array_keys( $node ) === range( 0, count( $node ) - 1 ) ? $node : [] );
		foreach ( $children as $child ) {
			$types = array_merge( $types, self::schema_types( $child ) );
		}
		return array_values( array_unique( $types ) );
	}

	/** Removes <meta> tags carrying any of the given name/property attributes (either quote style). */
	private static function drop_meta( $html, $attributes ) {
		if ( ! is_string( $html ) ) {
			return $html;
		}
		foreach ( $attributes as $attribute ) {
			list( $key, $value ) = explode( '=', $attribute, 2 );
			$value               = trim( $value, '"' );
			if ( ! is_string( $html ) ) {
				return null;
			}
			$html                = preg_replace( '/<meta\b[^>]*\b' . $key . '\s*=\s*["\']' . preg_quote( $value, '/' ) . '["\'][^>]*>\s*/i', '', $html );
		}
		return $html;
	}

	/**
	 * Ends the buffer, removes duplicate meta descriptions, and outputs our description.
	 *
	 * @param string $our_description The description provided by ClickRank.ai.
	 */
	public function end_buffer_and_output_clean_description( $our_description ) {
		$html = ob_get_clean();

		// Always add our meta description, even if no buffer content
		$clean_description = html_entity_decode( wp_strip_all_tags( $our_description ), ENT_QUOTES, 'UTF-8' );
		
		if ( ! empty( $html ) ) {
			// Remove any existing meta description tags (including from SEO plugins)
			$html = preg_replace( '/<meta[^>]+name=["\']description["\'][^>]*>/i', '', $html );
			
			// Add our meta description
			$meta_tag = '<meta name="description" content="' . esc_attr( $clean_description ) . '">' . "\n";
			
			// Insert before closing head tag or at the end
			$pos = strripos( $html, '</head>' );
			if ( false !== $pos ) {
				$html = substr_replace( $html, $meta_tag, $pos, 0 );
			} else {
				$html .= $meta_tag;
			}
			echo $html;
		} else {
			// If no buffer content, just output our meta tag directly
			if ( ! empty( $clean_description ) ) {
				echo '<meta name="description" content="' . esc_attr( $clean_description ) . '">' . "\n";
			}
		}
	}

	/**
	 * Ends the buffer and flushes the content without modification.
	 */
	public function end_buffer_and_flush() {
		if ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
	}


	/**
	 * The canonical to print for the page being shown. ClickRank only ever
	 * points a page at itself, so a stored address that is no longer the
	 * page's own (its slug changed, the site moved to www or https) gives way
	 * to the address WordPress has now.
	 *
	 * @param string $stored  The address ClickRank saved.
	 * @param string $current The page's address now; empty when unknown.
	 * @return string
	 */
	public static function current_canonical( $stored, $current ) {
		if ( empty( $stored ) || empty( $current ) ) {
			return (string) $stored;
		}
		require_once CLICKRANK_AI_PLUGIN_DIR . 'includes/utils/class-clickrank-ai-seo-data-manager.php';

		return ClickRank_AI_SEO_Data_Manager::normalize_url( $stored ) === ClickRank_AI_SEO_Data_Manager::normalize_url( $current )
			? $stored
			: $current;
	}

	public function override_canonical( $canonical_url ) {
		if ( empty( $canonical_url ) ) {
			return;
		}

		$clean_url = esc_url( $canonical_url );

		// Override all SEO plugin canonical URLs using filters (max priority)
		$max_priority = PHP_INT_MAX;

		if ( defined( 'WPSEO_VERSION' ) ) {
			add_filter( 'wpseo_canonical', function() use ( $clean_url ) {
				return $clean_url;
			}, $max_priority );
		}

		if ( defined( 'RANK_MATH_VERSION' ) ) {
			add_filter( 'rank_math/frontend/canonical', function() use ( $clean_url ) {
				return $clean_url;
			}, $max_priority );
		}

		if ( function_exists( 'aioseo' ) ) {
			add_filter( 'aioseo_canonical_url', function() use ( $clean_url ) {
				return $clean_url;
			}, $max_priority );
		}

		// Override WordPress default canonical (for when no SEO plugin is active)
		add_filter( 'get_canonical_url', function() use ( $clean_url ) {
			return $clean_url;
		}, $max_priority );

		// REMOVED: Direct canonical tag output
		// Canonical will be added via end_buffer_and_clean() to prevent duplicates
		// This ensures only ONE canonical tag appears on the page
	}

	/**
	 * Updates the homepage title in the options of popular SEO plugins.
	 */
	public function update_homepage_title( $title ) {
		// Always store in our basic option for override system to use
		update_option( '_clickrank_ai_homepage_title', $title );
		ClickRank_AI_Logger::add( 'INFO', "Homepage title stored in database: {$title}" );
		
		// Also store in SEO plugin-specific locations for backup
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$options['title-home-wpseo'] = $title;
			update_option( 'wpseo_titles', $options );
		}
		
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			// RankMath stores homepage title differently - try multiple possible keys
			$titles_options = get_option( 'rank-math-options-titles', [] );
			$titles_options['homepage_title'] = $title;
			update_option( 'rank-math-options-titles', $titles_options );
			
			// Also try the main options
			$main_options = get_option( 'rank-math-options-general', [] );
			$main_options['homepage_title'] = $title;
			update_option( 'rank-math-options-general', $main_options );
			
			// And try RankMath's specific homepage title option
			update_option( 'rank_math_homepage_title', $title );
		}
		
		// Log the update for debugging
		ClickRank_AI_Logger::add( 'INFO', "Homepage title updated in database: $title" );
	}

	/**
	 * Updates the homepage meta description in the options of popular SEO plugins.
	 */
	public function update_homepage_description( $description ) {
		// Always store in our basic option for override system to use
		update_option( '_clickrank_ai_homepage_description', $description );
		
		// Also store in SEO plugin-specific locations for backup
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$options['metadesc-home-wpseo'] = $description;
			update_option( 'wpseo_titles', $options );
		}
		
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			// RankMath stores homepage description differently - try multiple possible keys
			$titles_options = get_option( 'rank-math-options-titles', [] );
			$titles_options['homepage_description'] = $description;
			update_option( 'rank-math-options-titles', $titles_options );
			
			// Also try the main options
			$main_options = get_option( 'rank-math-options-general', [] );
			$main_options['homepage_description'] = $description;
			update_option( 'rank-math-options-general', $main_options );
			
			// And try RankMath's specific homepage description option
			update_option( 'rank_math_homepage_description', $description );
		}
		
		// Log the update for debugging
		ClickRank_AI_Logger::add( 'INFO', "Homepage meta description updated in database: $description" );
	}

	/**
	 * Gets the homepage title from the options of popular SEO plugins.
	 */
	public function get_homepage_title() {
		$title = '';
		
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$title = $options['title-home-wpseo'] ?? '';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			// Try multiple RankMath option locations
			$titles_options = get_option( 'rank-math-options-titles', [] );
			$title = $titles_options['homepage_title'] ?? '';
			
			if ( empty( $title ) ) {
				$main_options = get_option( 'rank-math-options-general', [] );
				$title = $main_options['homepage_title'] ?? '';
			}
			
			if ( empty( $title ) ) {
				$title = get_option( 'rank_math_homepage_title', '' );
			}
			
		} else {
			$title = get_option( '_clickrank_ai_homepage_title', '' );
		}
		
		return $title;
	}

	/**
	 * Gets the homepage meta description from the options of popular SEO plugins.
	 */
	public function get_homepage_description() {
		$description = '';
		
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$description = $options['metadesc-home-wpseo'] ?? '';
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			// Try multiple RankMath option locations
			$titles_options = get_option( 'rank-math-options-titles', [] );
			$description = $titles_options['homepage_description'] ?? '';
			
			if ( empty( $description ) ) {
				$main_options = get_option( 'rank-math-options-general', [] );
				$description = $main_options['homepage_description'] ?? '';
			}
			
			if ( empty( $description ) ) {
				$description = get_option( 'rank_math_homepage_description', '' );
			}
			
		} else {
			$description = get_option( '_clickrank_ai_homepage_description', '' );
		}
		
		return $description;
	}

	/**
	 * Gets the appropriate meta key for taxonomy fields based on active plugins.
	 *
	 * @param string $type 'title' or 'description'.
	 * @param string $taxonomy The taxonomy name.
	 * @return string The meta key.
	 */
	public function get_taxonomy_meta_key( $type = 'description', $taxonomy = '' ) {
		$is_title = ( 'title' === $type );
		
		// For taxonomies, we generally use standard meta keys since most SEO plugins
		// handle taxonomy meta differently than post meta
		if ( defined( 'WPSEO_VERSION' ) ) {
			return $is_title ? 'wpseo_title' : 'wpseo_desc';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			return $is_title ? 'rank_math_title' : 'rank_math_description';
		}
		if ( function_exists( 'aioseo' ) ) {
			return $is_title ? 'aioseo_title' : 'aioseo_description';
		}
		
		// Fallback meta key
		return $is_title ? '_clickrank_ai_seo_title' : '_clickrank_ai_meta_description';
	}

	/**
	 * Updates taxonomy archive title in SEO plugin options.
	 *
	 * @param string $title The title.
	 * @param string $taxonomy The taxonomy name.
	 */
	public function update_taxonomy_archive_title( $title, $taxonomy ) {
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$options["title-tax-{$taxonomy}"] = $title;
			update_option( 'wpseo_titles', $options );
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$options = get_option( 'rank-math-options-titles', [] );
			$options["{$taxonomy}_title"] = $title;
			update_option( 'rank-math-options-titles', $options );
		} else {
			update_option( "_clickrank_ai_{$taxonomy}_archive_title", $title );
		}
	}

	/**
	 * Updates taxonomy archive meta description in SEO plugin options.
	 *
	 * @param string $description The description.
	 * @param string $taxonomy The taxonomy name.
	 */
	public function update_taxonomy_archive_description( $description, $taxonomy ) {
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			$options["metadesc-tax-{$taxonomy}"] = $description;
			update_option( 'wpseo_titles', $options );
		} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
			$options = get_option( 'rank-math-options-titles', [] );
			$options["{$taxonomy}_description"] = $description;
			update_option( 'rank-math-options-titles', $options );
		} else {
			update_option( "_clickrank_ai_{$taxonomy}_archive_description", $description );
		}
	}

	/**
	 * Gets taxonomy archive title from SEO plugin options.
	 *
	 * @param string $taxonomy The taxonomy name.
	 * @return string The title.
	 */
	public function get_taxonomy_archive_title( $taxonomy ) {
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			return $options["title-tax-{$taxonomy}"] ?? '';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$options = get_option( 'rank-math-options-titles', [] );
			return $options["{$taxonomy}_title"] ?? '';
		}
		return get_option( "_clickrank_ai_{$taxonomy}_archive_title", '' );
	}

	/**
	 * Gets taxonomy archive meta description from SEO plugin options.
	 *
	 * @param string $taxonomy The taxonomy name.
	 * @return string The description.
	 */
	public function get_taxonomy_archive_description( $taxonomy ) {
		if ( defined( 'WPSEO_VERSION' ) ) {
			$options = get_option( 'wpseo_titles', [] );
			return $options["metadesc-tax-{$taxonomy}"] ?? '';
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$options = get_option( 'rank-math-options-titles', [] );
			return $options["{$taxonomy}_description"] ?? '';
		}
		return get_option( "_clickrank_ai_{$taxonomy}_archive_description", '' );
	}

	/**
	 * Start output buffering for homepage to clean title and meta descriptions
	 */
	public function start_homepage_buffer() {
		ob_start( [ $this, 'clean_homepage_head_tags' ] );
	}

	/**
	 * Clean homepage HTML and replace title and meta description with ours
	 */
	public function clean_homepage_head_tags( $html ) {
		$has_title = ! empty( $this->homepage_title );
		$has_description = ! empty( $this->homepage_description );
		
		if ( ! $has_title && ! $has_description ) {
			return $html;
		}

		// Handle title replacement
		if ( $has_title ) {
			$clean_title = html_entity_decode( wp_strip_all_tags( $this->homepage_title ), ENT_QUOTES, 'UTF-8' );
			// Remove all existing title tags
			$html = preg_replace( '/<title[^>]*>.*?<\/title>/is', '', $html );
			// Add our title tag
			$title_tag = '<title>' . esc_attr( $clean_title ) . '</title>';
			$html = preg_replace( '/(<head[^>]*>)/i', '$1' . "\n" . $title_tag, $html );
		}

		// Handle meta description replacement  
		if ( $has_description ) {
			// Remove all existing meta description tags
			$html = preg_replace( '/<meta[^>]+name=["\']description["\'][^>]*>/i', '', $html );
			// Add our single meta description
			$clean_description = html_entity_decode( wp_strip_all_tags( $this->homepage_description ), ENT_QUOTES, 'UTF-8' );
			$meta_tag = '<meta name="description" content="' . esc_attr( $clean_description ) . '">';
			$html = preg_replace( '/(<head[^>]*>)/i', '$1' . "\n" . $meta_tag, $html );
		}
		
		return $html;
	}
}