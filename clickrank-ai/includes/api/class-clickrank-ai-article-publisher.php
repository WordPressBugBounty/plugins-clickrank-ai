<?php
/**
 * Publishes ClickRank articles as WordPress posts.
 *
 * Route: POST /wp-json/clickrank-ai/v1/publish, next to update-post and
 * guarded the same way (the site's ClickRank key as a Bearer token, the
 * same rate limit). It only ever updates posts it created itself.
 *
 * Body {"action":"ping"} answers whether this site can publish.
 * Body {"action":"publish", ...} creates or updates one post:
 *   post_id      the post made last time, or null to create
 *   status       publish | draft
 *   id           ClickRank's article id: a create with an id already on
 *                this site updates that post instead, so a retried send
 *                never makes a second post
 *   title, html, slug, excerpt, meta_title, meta_description,
 *   tags (list of names), cover_image (https URL), schema (JSON-LD object),
 *   faq, keyword, language
 * Answers {"success":true,"post_id":123,"url":"https://…"}; 404 when post_id
 * names a post that no longer exists (ClickRank then creates a new one).
 *
 * @package    ClickRank_AI
 * @subpackage ClickRank_AI/includes/api
 * @since      3.4.0
 */
class ClickRank_AI_Article_Publisher {

	/** Post meta that ties a post to its ClickRank article. */
	const ARTICLE_META = '_clickrank_ai_article_id';

	/** Post meta holding the cover URL the featured image was made from. */
	const COVER_META = '_clickrank_ai_cover_source';

	/** @var ClickRank_AI_Webhook_Handler */
	private $guard;

	public function __construct( ClickRank_AI_Webhook_Handler $guard ) {
		$this->guard = $guard;
	}

	public function register_routes() {
		register_rest_route( 'clickrank-ai/v1', '/publish', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle_request' ],
			'permission_callback' => [ $this, 'permissions_check' ],
		] );
	}

	/** The same checks as update-post: rate limit and the site's ClickRank key. */
	public function permissions_check( WP_REST_Request $request ) {
		return $this->guard->permissions_check( $request );
	}

	public function handle_request( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return $this->error( 'Invalid request data', 400 );
		}

		$action = isset( $params['action'] ) ? sanitize_key( $params['action'] ) : '';
		if ( 'ping' === $action ) {
			return new WP_REST_Response( [ 'success' => true, 'ok' => true, 'version' => CLICKRANK_AI_VERSION, 'can_publish' => true ], 200 );
		}
		if ( 'publish' !== $action ) {
			return $this->error( 'Unknown action', 400 );
		}

		$title = isset( $params['title'] ) ? sanitize_text_field( (string) $params['title'] ) : '';
		$html  = isset( $params['html'] ) ? (string) $params['html'] : '';
		if ( '' === $title || '' === trim( $html ) ) {
			return $this->error( 'An article needs a title and a body', 422 );
		}

		$article_id = isset( $params['id'] ) ? sanitize_text_field( (string) $params['id'] ) : '';
		$post_id    = isset( $params['post_id'] ) && '' !== (string) $params['post_id'] ? absint( $params['post_id'] ) : 0;

		if ( $post_id ) {
			// Only a post ClickRank made may be updated through this route.
			$post = get_post( $post_id );
			if ( ! $post || 'trash' === $post->post_status || 'post' !== $post->post_type
				|| '' === $article_id || get_post_meta( $post_id, self::ARTICLE_META, true ) !== $article_id ) {
				return $this->error( 'The post no longer exists', 404 );
			}
		} elseif ( '' !== $article_id ) {
			// A send whose answer was lost already made the post: update it, never make a second.
			$post_id = $this->post_for_article( $article_id );
		}

		$postarr = [
			'post_type'    => 'post',
			'post_title'   => $title,
			'post_content' => wp_kses_post( $html ),
			'post_excerpt' => isset( $params['excerpt'] ) ? sanitize_textarea_field( (string) $params['excerpt'] ) : '',
			'post_status'  => ( isset( $params['status'] ) && 'draft' === $params['status'] ) ? 'draft' : 'publish',
		];
		if ( ! empty( $params['slug'] ) ) {
			// WordPress makes the slug unique itself (wp_unique_post_slug).
			$postarr['post_name'] = sanitize_title( (string) $params['slug'] );
		}

		$created = ! $post_id;
		if ( $created ) {
			$postarr['post_author'] = $this->author_id();
			$post_id                = wp_insert_post( wp_slash( $postarr ), true );
		} else {
			$postarr['ID'] = $post_id;
			$post_id       = wp_update_post( wp_slash( $postarr ), true );
		}

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return $this->error( 'WordPress could not save the post: ' . ( is_wp_error( $post_id ) ? $post_id->get_error_message() : 'unknown error' ), 500 );
		}

		if ( '' !== $article_id ) {
			update_post_meta( $post_id, self::ARTICLE_META, $article_id );
		}

		if ( isset( $params['tags'] ) && is_array( $params['tags'] ) ) {
			wp_set_post_tags( $post_id, array_values( array_filter( array_map( 'sanitize_text_field', $params['tags'] ) ) ), false );
		}

		$this->save_seo( $post_id, $params );

		$cover_note = '';
		if ( ! empty( $params['cover_image'] ) ) {
			$cover_note = $this->set_cover( $post_id, (string) $params['cover_image'], $title );
		}

		if ( ! empty( $params['language'] ) && function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $post_id, sanitize_key( (string) $params['language'] ) );
		}

		if ( ! $created ) {
			ClickRank_AI_SEO_Compat::purge_caches( $post_id );
		}

		ClickRank_AI_Logger::info( ( $created ? 'Published article as post ' : 'Updated article post ' ) . $post_id . ( $cover_note ? ' (' . $cover_note . ')' : '' ) );

		return new WP_REST_Response( array_filter( [
			'success' => true,
			'post_id' => (int) $post_id,
			'url'     => get_permalink( $post_id ),
			'created' => $created,
			'warning' => $cover_note ?: null,
		], function ( $value ) {
			return null !== $value;
		} ), $created ? 201 : 200 );
	}

	/** The post an article was published as before, or 0. */
	private function post_for_article( $article_id ) {
		$ids = get_posts( [
			'post_type'        => 'post',
			'post_status'      => [ 'publish', 'draft', 'future', 'pending', 'private' ],
			'meta_key'         => self::ARTICLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'       => $article_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'           => 'ids',
			'posts_per_page'   => 1,
			'suppress_filters' => true,
		] );

		return $ids ? (int) $ids[0] : 0;
	}

	/** Title, description and JSON-LD where the site's SEO plugin and ClickRank's own output read them. */
	private function save_seo( $post_id, $params ) {
		$compat = new ClickRank_AI_SEO_Compat();

		if ( ! empty( $params['meta_title'] ) ) {
			update_post_meta( $post_id, $compat->get_seo_meta_key( 'title' ), sanitize_text_field( (string) $params['meta_title'] ) );
		}
		if ( ! empty( $params['meta_description'] ) ) {
			update_post_meta( $post_id, $compat->get_seo_meta_key( 'description' ), sanitize_textarea_field( (string) $params['meta_description'] ) );
		}
		if ( ! empty( $params['keyword'] ) ) {
			$keyword = sanitize_text_field( (string) $params['keyword'] );
			if ( defined( 'WPSEO_VERSION' ) ) {
				update_post_meta( $post_id, '_yoast_wpseo_focuskw', $keyword );
			} elseif ( defined( 'RANK_MATH_VERSION' ) ) {
				update_post_meta( $post_id, 'rank_math_focus_keyword', $keyword );
			}
		}

		// Stored as JSON, as update-post stores it; printed in <head> when schema output is on.
		if ( ! empty( $params['schema'] ) && is_array( $params['schema'] ) ) {
			update_post_meta( $post_id, '_clickrank_ai_page_schema', wp_slash( wp_json_encode( $params['schema'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		} else {
			delete_post_meta( $post_id, '_clickrank_ai_page_schema' );
		}
	}

	/**
	 * Sideloads the cover into the media library as the featured image,
	 * only when it changed. A failed download does not fail the article.
	 *
	 * @return string a warning, or '' when the cover is in place
	 */
	private function set_cover( $post_id, $url, $alt ) {
		$url = esc_url_raw( $url, [ 'https' ] );
		if ( '' === $url ) {
			return 'cover skipped: not an https address';
		}
		if ( get_post_meta( $post_id, self::COVER_META, true ) === $url && has_post_thumbnail( $post_id ) ) {
			return '';
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_sideload_image( $url, $post_id, $alt, 'id' );
		if ( is_wp_error( $attachment_id ) ) {
			ClickRank_AI_Logger::warning( 'Cover could not be downloaded for post ' . $post_id . ': ' . $attachment_id->get_error_message() );
			return 'cover not downloaded: ' . $attachment_id->get_error_message();
		}

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		set_post_thumbnail( $post_id, $attachment_id );
		update_post_meta( $post_id, self::COVER_META, $url );

		return '';
	}

	/** The site's first administrator writes ClickRank's posts. */
	private function author_id() {
		$admins = get_users( [ 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ] );

		return $admins ? (int) $admins[0] : 0;
	}

	private function error( $message, $status ) {
		ClickRank_AI_Logger::warning( 'Publish: ' . $message );
		return new WP_REST_Response( [ 'success' => false, 'message' => $message ], $status );
	}
}
