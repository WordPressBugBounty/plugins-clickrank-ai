<?php
/**
 * Edits a piece of HTML with DOMDocument and gives back the same piece.
 *
 * @package ClickRank_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wraps DOMDocument so that what comes out has the shape of what went in.
 *
 * DOMDocument::loadHTML() was built for whole documents. Fed a block of post content
 * with the usual '<?xml encoding="UTF-8">' prefix and LIBXML_HTML_NOIMPLIED, saveHTML()
 * gives the prefix back inside the content (3.2.1 to 3.4.0 did this on every page), and
 * NOIMPLIED wraps leading text in a <p> of its own. Here a fragment is parsed inside a
 * body of our own, the encoding hint is removed again, and only the body's children are
 * written back: no doctype, html, head or body that were not there before.
 */
class ClickRank_AI_Html_Fragment {

	/**
	 * Runs $edit over $html and returns the edited HTML.
	 *
	 * A fragment comes back as a fragment and a whole document as a whole document.
	 * When $edit changes nothing, or the HTML cannot be parsed safely, $html comes back
	 * byte for byte.
	 *
	 * @param string   $html    The HTML to edit.
	 * @param callable $edit    Receives the DOMDocument (always UTF-8) and a function that turns a
	 *                          string in $charset into UTF-8 for it; returns true when it changed something.
	 * @param string   $charset The charset $html is written in (the site's blog_charset).
	 * @return string
	 */
	public static function edit( $html, callable $edit, $charset = 'UTF-8' ) {
		if ( ! is_string( $html ) || '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}

		$charset = self::charset( $charset );
		$to_utf8 = function ( $value ) {
			return $value;
		};

		// The DOM works in UTF-8: a site in another charset is converted there and back.
		if ( 'UTF-8' !== $charset ) {
			if ( ! function_exists( 'mb_convert_encoding' ) || ! in_array( strtolower( $charset ), array_map( 'strtolower', mb_list_encodings() ), true ) ) {
				return $html;
			}
			$to_utf8 = function ( $value ) use ( $charset ) {
				return is_string( $value ) ? mb_convert_encoding( $value, 'UTF-8', $charset ) : $value;
			};
		}

		$utf8 = $to_utf8( $html );

		// libxml stops at the first invalid byte, so the rest of the page would be lost.
		if ( ! preg_match( '//u', $utf8 ) ) {
			return $html;
		}

		$is_document = self::is_document( $utf8 );
		$hint        = '<?xml encoding="UTF-8">';
		$source      = $is_document ? $hint . $utf8 : $hint . '<html><body>' . $utf8 . '</body></html>';

		$previous_errors = libxml_use_internal_errors( true );
		$dom             = new DOMDocument();
		$loaded          = $dom->loadHTML( $source, LIBXML_HTML_NODEFDTD | LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );

		if ( ! $loaded ) {
			return $html;
		}

		self::remove_encoding_hint( $dom );

		if ( ! $edit( $dom, $to_utf8 ) ) {
			return $html;
		}

		$output = $is_document ? self::save_document( $dom ) : self::save_body_children( $dom );

		if ( null === $output || '' === trim( $output ) ) {
			return $html;
		}

		return 'UTF-8' === $charset ? $output : mb_convert_encoding( $output, $charset, 'UTF-8' );
	}

	/**
	 * Whether $html is a whole document rather than a piece of one.
	 *
	 * @param string $html The HTML.
	 * @return bool
	 */
	public static function is_document( $html ) {
		return (bool) preg_match( '/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*)*(?:<!doctype\s|<html[\s>])/is', $html );
	}

	/**
	 * A charset name libxml can be given, defaulting to UTF-8.
	 *
	 * @param string $charset The charset.
	 * @return string
	 */
	private static function charset( $charset ) {
		$charset = is_string( $charset ) ? trim( $charset ) : '';

		if ( '' === $charset || ! preg_match( '/^[A-Za-z0-9._:-]+$/', $charset ) || in_array( strtolower( $charset ), [ 'utf8', 'utf-8' ], true ) ) {
			return 'UTF-8';
		}

		return $charset;
	}

	/**
	 * Removes the '<?xml encoding>' hint we put in front.
	 *
	 * libxml keeps it as a processing instruction (older versions) or as a comment
	 * (versions with the HTML5 tokenizer), at the top or inside the first element.
	 *
	 * @param DOMDocument $dom The document.
	 * @return void
	 */
	private static function remove_encoding_hint( DOMDocument $dom ) {
		$xpath = new DOMXPath( $dom );
		$hint  = '?xml encoding="UTF-8"';
		$nodes = [];

		foreach ( $xpath->query( '//processing-instruction("xml")' ) as $node ) {
			$nodes[] = $node;
		}
		foreach ( $xpath->query( '//comment()' ) as $node ) {
			if ( in_array( trim( $node->data ), [ $hint, $hint . '?' ], true ) ) {
				$nodes[] = $node;
			}
		}

		foreach ( $nodes as $node ) {
			$node->parentNode->removeChild( $node );
		}
	}

	/**
	 * Writes the body's children: the fragment that went in.
	 *
	 * @param DOMDocument $dom The document.
	 * @return string|null
	 */
	private static function save_body_children( DOMDocument $dom ) {
		$body = $dom->getElementsByTagName( 'body' )->item( 0 );
		if ( ! $body ) {
			return null;
		}

		$output = '';
		foreach ( $body->childNodes as $node ) {
			$output .= $dom->saveHTML( $node );
		}

		return $output;
	}

	/**
	 * Writes a whole document node by node, so libxml adds no meta tag of its own.
	 *
	 * @param DOMDocument $dom The document.
	 * @return string
	 */
	private static function save_document( DOMDocument $dom ) {
		$output = '';
		foreach ( $dom->childNodes as $node ) {
			if ( XML_DOCUMENT_TYPE_NODE === $node->nodeType ) {
				$output .= self::doctype( $node ) . "\n";
				continue;
			}
			$output .= $dom->saveHTML( $node );
		}

		return $output;
	}

	/**
	 * The doctype as it was written (saveHTML() gives nothing for a doctype node).
	 *
	 * @param DOMDocumentType $doctype The doctype.
	 * @return string
	 */
	private static function doctype( DOMDocumentType $doctype ) {
		$output = '<!DOCTYPE ' . $doctype->name;
		if ( '' !== (string) $doctype->publicId ) {
			$output .= ' PUBLIC "' . $doctype->publicId . '"';
			if ( '' !== (string) $doctype->systemId ) {
				$output .= ' "' . $doctype->systemId . '"';
			}
		} elseif ( '' !== (string) $doctype->systemId ) {
			$output .= ' SYSTEM "' . $doctype->systemId . '"';
		}

		return $output . '>';
	}
}
