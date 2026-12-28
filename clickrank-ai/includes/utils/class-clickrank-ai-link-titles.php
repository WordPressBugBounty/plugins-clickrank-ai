<?php
/**
 * Link titles: ClickRank switches them on for a page (`update_link_titles`), and every
 * link on it without a title gets one from its own text, as ClickRank's snippet does.
 *
 * Only the title is added: the content itself is never saved with it, so undoing is
 * switching it off again.
 *
 * @since 3.4.2
 * @package ClickRank_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ClickRank_AI_Link_Titles {

	const META_KEY   = '_clickrank_ai_link_titles_fix';
	const MAX_LENGTH = 200;

	/** What ClickRank calls this field when it undoes it (`post_content`), and its plain name. */
	const REVERT_FIELDS = [ 'post_content', 'link_titles' ];

	/**
	 * Switches link titles on for a post.
	 *
	 * @param int $post_id The post.
	 * @return bool False when link titles are off in the plugin's settings or there is no post.
	 */
	public static function turn_on( $post_id ) {
		if ( ! $post_id || ! get_option( 'clickrank_ai_enable_link_title_opt' ) ) {
			return false;
		}
		update_post_meta( $post_id, self::META_KEY, 1 );
		return true;
	}

	/**
	 * Switches link titles off for a post.
	 *
	 * @param int $post_id The post.
	 * @return bool Whether they were on.
	 */
	public static function turn_off( $post_id ) {
		if ( ! $post_id || ! self::is_on( $post_id ) ) {
			return false;
		}
		delete_post_meta( $post_id, self::META_KEY );
		return true;
	}

	/** Whether link titles are on for a post. */
	public static function is_on( $post_id ) {
		return $post_id && (bool) get_post_meta( $post_id, self::META_KEY, true );
	}

	/** The page shown as the homepage, or 0 when it lists the latest posts. */
	public static function front_page_id() {
		return (int) get_option( 'page_on_front' );
	}

	/**
	 * Gives every link without a title one from its text. Nothing else in the HTML changes:
	 * links in scripts, styles, text areas and comments are not links on the page.
	 *
	 * @param string $html The HTML.
	 * @return string
	 */
	public static function add( $html ) {
		if ( ! is_string( $html ) || false === stripos( $html, '<a' ) ) {
			return $html;
		}

		$parts = preg_split( '#(<!--.*?-->|<(script|style|textarea)\b.*?</\2\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return $html;
		}

		// Three entries a round: HTML, a block to leave alone, and (not for a comment) its tag name.
		$output = '';
		$skip   = false;
		foreach ( $parts as $part ) {
			if ( $skip ) {
				$skip = false;
				if ( in_array( strtolower( $part ), [ 'script', 'style', 'textarea' ], true ) ) {
					continue;
				}
			}
			if ( preg_match( '#^(?:<!--|<(?:script|style|textarea)\b)#i', $part ) ) {
				$output .= $part;
				$skip    = true;
				continue;
			}
			$edited  = preg_replace_callback(
				'#<a(?=\s)((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>(.*?)</a\s*>#is',
				[ __CLASS__, 'add_to_link' ],
				$part
			);
			$output .= null === $edited ? $part : $edited;
		}

		return $output;
	}

	/** One link, from preg_replace_callback(). */
	private static function add_to_link( $link ) {
		// Attribute names only: a title inside another attribute's value does not count.
		$names = preg_replace( '#"[^"]*"|\'[^\']*\'#', '""', $link[1] );
		if ( ! preg_match( '#(?:^|[\s"])href\s*=#i', $names ) || preg_match( '#(?:^|[\s"])title(?:\s*=|\s|$)#i', $names ) ) {
			return $link[0];
		}

		$title = self::text( $link[2] );
		if ( '' === $title ) {
			return $link[0];
		}

		return substr( $link[0], 0, 2 ) . ' title="' . esc_attr( $title ) . '"' . substr( $link[0], 2 );
	}

	/**
	 * A link's text as a reader sees it: no tags, no icons, one space between words.
	 *
	 * @param string $html The link's content.
	 * @return string
	 */
	public static function text( $html ) {
		$text = preg_replace( '#<(svg|script|style)\b.*?</\1\s*>#is', '', (string) $html );
		$text = html_entity_decode( strip_tags( null === $text ? '' : $text ), ENT_QUOTES | ENT_HTML5, get_bloginfo( 'charset' ) );
		$text = trim( str_replace( "\xC2\xA0", ' ', $text ) );
		$one  = preg_replace( '#\s+#u', ' ', $text );
		$text = trim( null === $one ? $text : $one );

		return mb_substr( $text, 0, self::MAX_LENGTH );
	}
}
