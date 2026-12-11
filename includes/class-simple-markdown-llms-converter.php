<?php
/**
 * Turns post HTML into Markdown.
 *
 * Paragraphs, headings, lists, links, emphasis, images, quotes, code and tables
 * become their Markdown forms. Classes, styles and other attributes are dropped.
 * Wrappers such as div and span are removed and their contents kept.
 *
 * @package Simple_Markdown_LLMS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Simple_Markdown_LLMS_Converter {

	/** Elements that start a new block. Anything else is treated as inline. */
	const BLOCKS = [
		'address', 'article', 'aside', 'audio', 'blockquote', 'dd', 'details', 'div', 'dl', 'dt', 'embed',
		'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
		'hr', 'iframe', 'li', 'main', 'nav', 'object', 'ol', 'p', 'pre', 'section', 'summary', 'table',
		'ul', 'video',
	];

	/** Elements dropped with everything inside them. */
	const DROPPED = [ 'script', 'style', 'noscript', 'template', 'head', 'title', 'meta', 'link', 'svg', 'button', 'input', 'select', 'textarea' ];

	/** @var string Address that relative links are resolved against. */
	private $base;

	/**
	 * Convert HTML to Markdown.
	 *
	 * @param string $html HTML fragment.
	 * @param string $base Address of the page, used to make relative links absolute.
	 * @return string Markdown, or the HTML unchanged when PHP's DOM extension is missing.
	 */
	public static function convert( $html, $base = '' ) {
		$html = (string) $html;
		if ( '' === trim( $html ) || ! class_exists( 'DOMDocument' ) ) {
			return $html;
		}

		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadHTML(
			'<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>'
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$body = $loaded ? $doc->getElementsByTagName( 'body' )->item( 0 ) : null;
		if ( ! $body ) {
			return $html;
		}

		$converter       = new self();
		$converter->base = (string) $base;

		$markdown = implode( "\n\n", $converter->blocks( $body ) );
		$markdown = preg_replace( "/[ \t]+\n/", "\n", $markdown );
		$markdown = preg_replace( "/\n{3,}/", "\n\n", $markdown );

		return trim( $markdown );
	}

	/* ---------------------------------------------------------------------
	 * Blocks
	 * ------------------------------------------------------------------ */

	/**
	 * The Markdown blocks inside a node. Runs of text and inline elements
	 * between block elements become paragraphs.
	 *
	 * @param DOMNode $parent Node.
	 * @param string  $skip   Tag name of child elements to leave out.
	 * @return string[]
	 */
	private function blocks( DOMNode $parent, $skip = '' ) {
		$out    = [];
		$inline = '';

		foreach ( $parent->childNodes as $child ) {
			if ( '' !== $skip && $child instanceof DOMElement && strtolower( $child->nodeName ) === $skip ) {
				continue;
			}
			if ( $child instanceof DOMElement && in_array( strtolower( $child->nodeName ), self::BLOCKS, true ) ) {
				$this->flush( $inline, $out );
				foreach ( $this->block( $child ) as $block ) {
					if ( '' !== trim( $block ) ) {
						$out[] = $block;
					}
				}
			} else {
				$inline .= $this->inline_node( $child );
			}
		}
		$this->flush( $inline, $out );

		return $out;
	}

	/** Add buffered inline content to the blocks as a paragraph. */
	private function flush( &$inline, array &$out ) {
		$text = $this->paragraph( $inline );
		if ( '' !== $text ) {
			$out[] = $text;
		}
		$inline = '';
	}

	/**
	 * Convert one block element.
	 *
	 * @param DOMElement $el Element.
	 * @return string[]
	 */
	private function block( DOMElement $el ) {
		$tag = strtolower( $el->nodeName );

		switch ( $tag ) {
			case 'p':
			case 'address':
				return [ $this->paragraph( $this->inline( $el ) ) ];

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$text = $this->one_line( $this->inline( $el ) );
				return '' === $text ? [] : [ str_repeat( '#', (int) $tag[1] ) . ' ' . $text ];

			case 'ul':
			case 'ol':
				return [ $this->list_block( $el ) ];

			case 'li':
				// A list item outside a list.
				return [ $this->item( $el, '- ' ) ];

			case 'blockquote':
				$inner = implode( "\n\n", $this->blocks( $el ) );
				return '' === $inner ? [] : [ preg_replace( '/^/m', '> ', $inner ) ];

			case 'pre':
				return [ $this->code_block( $el ) ];

			case 'hr':
				return [ '---' ];

			case 'table':
				return [ $this->table( $el ) ];

			case 'figure':
				return $this->figure( $el );

			case 'figcaption':
				$text = $this->one_line( $this->inline( $el ) );
				return '' === $text ? [] : [ $this->wrap( $text, '*' ) ];

			case 'dt':
			case 'summary':
				$text = $this->one_line( $this->inline( $el ) );
				return '' === $text ? [] : [ $this->wrap( $text, '**' ) ];

			case 'iframe':
			case 'video':
			case 'audio':
			case 'embed':
			case 'object':
				return $this->media( $el );
		}

		// div, section, figure and other wrappers: keep what's inside.
		return $this->blocks( $el );
	}

	/**
	 * A figure: its content, then its caption in italics. Under an image, link or
	 * embed the caption sits on the very next line; under anything longer (a
	 * table, a quote) it is a paragraph of its own, so it can't be read as part of it.
	 */
	private function figure( DOMElement $figure ) {
		$out     = $this->blocks( $figure, 'figcaption' );
		$caption = [];
		foreach ( $figure->childNodes as $child ) {
			if ( $child instanceof DOMElement && 'figcaption' === strtolower( $child->nodeName ) ) {
				$text = $this->one_line( $this->inline( $child ) );
				if ( '' !== $text ) {
					$caption[] = $this->wrap( $text, '*' );
				}
			}
		}
		if ( ! $caption ) {
			return $out;
		}

		$caption = implode( ' ', $caption );
		$last    = count( $out ) - 1;
		if ( $last >= 0 && false === strpos( $out[ $last ], "\n" ) && preg_match( '/^(!?\[|<)/', $out[ $last ] ) ) {
			$out[ $last ] .= "\n" . $caption;
		} else {
			$out[] = $caption;
		}
		return $out;
	}

	/** A bulleted or numbered list. */
	private function list_block( DOMElement $list ) {
		$ordered = 'ol' === strtolower( $list->nodeName );
		$number  = $ordered && '' !== $list->getAttribute( 'start' ) ? (int) $list->getAttribute( 'start' ) : 1;
		$items   = [];
		$loose   = false;

		foreach ( $list->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			$marker = $ordered ? $number . '. ' : '- ';
			if ( 'li' === strtolower( $child->nodeName ) ) {
				$item = $this->item( $child, $marker );
			} else {
				// Stray content in a list: keep it as its own item.
				$inner = implode( "\n\n", $this->block_or_inline( $child ) );
				$item  = '' === $inner ? '' : $this->indent( $inner, $marker );
			}
			if ( '' === $item ) {
				continue;
			}
			$loose   = $loose || false !== strpos( $item, "\n\n" );
			$items[] = $item;
			++$number;
		}

		return implode( $loose ? "\n\n" : "\n", $items );
	}

	/** One list item, with nested lists and extra paragraphs indented under it. */
	private function item( DOMElement $li, $marker ) {
		$blocks = $this->blocks( $li );
		if ( ! $blocks ) {
			return '';
		}

		// A nested list sits directly under the item's text, with no blank line.
		$inner = array_shift( $blocks );
		foreach ( $blocks as $block ) {
			$inner .= ( preg_match( '/^(- |\d+\. )/', $block ) ? "\n" : "\n\n" ) . $block;
		}

		return $this->indent( $inner, $marker );
	}

	/** Put a marker on the first line and line up the rest under it. */
	private function indent( $text, $marker ) {
		$pad   = str_repeat( ' ', strlen( $marker ) );
		$lines = explode( "\n", $text );
		foreach ( $lines as $i => $line ) {
			$lines[ $i ] = 0 === $i ? $marker . $line : ( '' === $line ? '' : $pad . $line );
		}
		return implode( "\n", $lines );
	}

	private function block_or_inline( DOMElement $el ) {
		if ( in_array( strtolower( $el->nodeName ), self::BLOCKS, true ) ) {
			return $this->block( $el );
		}
		$text = $this->paragraph( $this->inline_node( $el ) );
		return '' === $text ? [] : [ $text ];
	}

	/** A fenced code block. The language is read from a language-xxx class when there is one. */
	private function code_block( DOMElement $pre ) {
		$code = trim( str_replace( [ "\r\n", "\r" ], "\n", $pre->textContent ), "\n" );
		$lang = '';

		foreach ( [ $pre, $pre->getElementsByTagName( 'code' )->item( 0 ) ] as $node ) {
			if ( $node && preg_match( '/(?:^|\s)lang(?:uage)?-([A-Za-z0-9_+#.-]+)/', $node->getAttribute( 'class' ), $m ) ) {
				$lang = $m[1];
				break;
			}
		}

		$fence = '```';
		while ( false !== strpos( $code, $fence ) ) {
			$fence .= '`';
		}

		return $fence . $lang . "\n" . $code . "\n" . $fence;
	}

	/** A table, in the pipe format most Markdown readers understand. */
	private function table( DOMElement $table ) {
		$rows = [];
		foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
			// Skip rows that belong to a table nested inside this one.
			for ( $up = $tr->parentNode; $up && ! $up->isSameNode( $table ); $up = $up->parentNode ) {
				if ( 'table' === strtolower( $up->nodeName ) ) {
					continue 2;
				}
			}
			$cells = [];
			foreach ( $tr->childNodes as $cell ) {
				if ( $cell instanceof DOMElement && in_array( strtolower( $cell->nodeName ), [ 'td', 'th' ], true ) ) {
					$text    = trim( implode( '<br>', $this->blocks( $cell ) ) );
					$text    = str_replace( [ "\\\n", "\n" ], [ '<br>', ' ' ], $text );
					$cells[] = str_replace( '|', '\\|', $text );
				}
			}
			if ( $cells ) {
				$rows[] = $cells;
			}
		}
		if ( ! $rows ) {
			return '';
		}

		$width = max( array_map( 'count', $rows ) );
		$lines = [];
		foreach ( $rows as $i => $cells ) {
			$lines[] = '| ' . implode( ' | ', array_pad( $cells, $width, '' ) ) . ' |';
			if ( 0 === $i ) {
				$lines[] = '|' . str_repeat( ' --- |', $width );
			}
		}

		$caption = $table->getElementsByTagName( 'caption' )->item( 0 );
		$caption = $caption ? $this->one_line( $this->inline( $caption ) ) : '';

		return implode( "\n", $lines ) . ( '' === $caption ? '' : "\n\n" . $this->wrap( $caption, '*' ) );
	}

	/** Embedded media: Markdown can't play it, so link to it. */
	private function media( DOMElement $el ) {
		$src = $el->getAttribute( 'src' );
		if ( '' === $src ) {
			$src = $el->getAttribute( 'data' );
		}
		if ( '' === $src ) {
			$source = $el->getElementsByTagName( 'source' )->item( 0 );
			$src    = $source ? $source->getAttribute( 'src' ) : '';
		}
		if ( '' === $src ) {
			return [];
		}
		$title = trim( $el->getAttribute( 'title' ) );
		$url   = $this->url( $src );
		return [ '' === $title ? '<' . $url . '>' : '[' . $this->escape( $title ) . '](' . $url . ')' ];
	}

	/* ---------------------------------------------------------------------
	 * Inline content
	 * ------------------------------------------------------------------ */

	/** The inline Markdown for everything inside a node. */
	private function inline( DOMNode $parent ) {
		$out = '';
		foreach ( $parent->childNodes as $child ) {
			$out .= $this->inline_node( $child );
		}
		return $out;
	}

	private function inline_node( DOMNode $node ) {
		if ( $node instanceof DOMText ) {
			return $this->text( $node->nodeValue );
		}
		if ( ! $node instanceof DOMElement ) {
			return ''; // Comments and the like.
		}

		$tag = strtolower( $node->nodeName );
		if ( in_array( $tag, self::DROPPED, true ) ) {
			return '';
		}

		switch ( $tag ) {
			case 'br':
				return "\x01"; // Placeholder for a line break; paragraph() writes the real one.

			case 'strong':
			case 'b':
				return $this->wrap( $this->inline( $node ), '**' );

			case 'em':
			case 'i':
			case 'cite':
			case 'dfn':
			case 'var':
				return $this->wrap( $this->inline( $node ), '*' );

			case 'del':
			case 's':
			case 'strike':
				return $this->wrap( $this->inline( $node ), '~~' );

			case 'code':
			case 'kbd':
			case 'samp':
			case 'tt':
				return $this->code( $node->textContent );

			case 'a':
				return $this->link( $node );

			case 'img':
				return $this->image( $node );

			case 'iframe':
			case 'video':
			case 'audio':
			case 'embed':
			case 'object':
				return implode( ' ', $this->media( $node ) );
		}

		// A block element inside inline content (a list in a link, say): keep it readable.
		if ( in_array( $tag, self::BLOCKS, true ) ) {
			return ' ' . str_replace( [ "\\\n", "\n" ], ' ', implode( ' ', $this->block( $node ) ) ) . ' ';
		}

		// span, mark, sub, sup, u, abbr, small, font and anything unknown: keep the text only.
		return $this->inline( $node );
	}

	/** Plain text: tidy the spaces and escape characters Markdown would read as formatting. */
	private function text( $text ) {
		$text = str_replace( "\xC2\xA0", ' ', (string) $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		if ( null === $text || '' === $text ) {
			return '';
		}

		// A web address on its own stays a clickable address.
		if ( preg_match( '~^( ?)(https?://[^\s<>]+)( ?)$~', $text, $m ) ) {
			return $m[1] . '<' . $m[2] . '>' . $m[3];
		}

		return $this->escape( $text );
	}

	private function escape( $text ) {
		$text = str_replace( [ '\\', '`', '*' ], [ '\\\\', '\\`', '\\*' ], $text );
		// Underscores only matter at the edge of a word.
		$text = preg_replace( '/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\\\_', $text );
		// Square brackets only matter when they would form a link.
		if ( false !== strpos( $text, '](' ) || false !== strpos( $text, '][' ) || preg_match( '/\[[^\]]*\]:/', $text ) ) {
			$text = str_replace( [ '[', ']' ], [ '\\[', '\\]' ], $text );
		}
		// Markdown allows HTML, so text that looks like a tag or entity must not become one.
		$text = preg_replace( '/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $text );
		$text = preg_replace( '/<(?=[A-Za-z\/!?])/', '&lt;', $text );
		return $text;
	}

	/**
	 * Wrap text in emphasis marks. Spaces at either end are moved outside the
	 * marks, because "**bold **text" does not render as bold.
	 */
	private function wrap( $inner, $mark ) {
		if ( ! preg_match( '/^(\s*)(.*?)(\s*)$/s', $inner, $m ) || '' === $m[2] ) {
			return $inner;
		}
		return $m[1] . $mark . $m[2] . $mark . $m[3];
	}

	private function code( $text ) {
		$text = trim( preg_replace( '/\s+/', ' ', (string) $text ) );
		if ( '' === $text ) {
			return '';
		}
		$ticks = '`';
		while ( false !== strpos( $text, $ticks ) ) {
			$ticks .= '`';
		}
		$pad = ( '`' === $text[0] || '`' === substr( $text, -1 ) ) ? ' ' : '';
		return $ticks . $pad . $text . $pad . $ticks;
	}

	private function link( DOMElement $a ) {
		$inner = $this->inline( $a );
		$href  = trim( $a->getAttribute( 'href' ) );

		if ( '' === $href || 0 === stripos( $href, 'javascript:' ) ) {
			return $inner;
		}
		if ( ! preg_match( '/^(\s*)(.*?)(\s*)$/s', $inner, $m ) ) {
			return $inner;
		}

		$url  = $this->url( $href );
		$text = str_replace( "\x01", ' ', $m[2] );

		// An image that links to a document (a PDF preview, say) is a link to that document.
		$file = $this->linked_file( $a, $href );
		if ( '' !== $file ) {
			return $m[1] . '[' . $this->escape( $file ) . '](' . $url . ')' . $m[3];
		}

		if ( '' === $text ) {
			return $m[1] . '<' . $url . '>' . $m[3];
		}
		// Link text that is just the address: use the short form.
		$plain = preg_replace( '/^mailto:/i', '', $href );
		if ( $text === '<' . $href . '>' || $text === $this->escape( $href ) || $text === $this->escape( $plain ) ) {
			return $m[1] . '<' . ( 0 === stripos( $href, 'mailto:' ) ? $plain : $url ) . '>' . $m[3];
		}

		return $m[1] . '[' . $text . '](' . $url . ')' . $m[3];
	}

	/**
	 * The file name a link points to, when the link holds nothing but an image
	 * and points to a document and not to a page or another image.
	 *
	 * @return string File name, or an empty string.
	 */
	private function linked_file( DOMElement $a, $href ) {
		if ( 1 !== $a->getElementsByTagName( 'img' )->length || '' !== trim( str_replace( "\xC2\xA0", ' ', $a->textContent ) ) ) {
			return '';
		}
		$path = (string) wp_parse_url( $href, PHP_URL_PATH );
		$name = rawurldecode( wp_basename( $path ) );
		if ( ! preg_match( '/\.([A-Za-z0-9]{2,5})$/', $name, $m ) ) {
			return '';
		}
		$not_documents = [ 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico', 'heic', 'html', 'htm', 'php', 'asp', 'aspx', 'jsp' ];
		return in_array( strtolower( $m[1] ), $not_documents, true ) ? '' : $name;
	}

	private function image( DOMElement $img ) {
		$src = trim( $img->getAttribute( 'src' ) );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			$src = trim( $img->getAttribute( 'data-src' ) );
		}
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			return '';
		}
		$alt = preg_replace( '/\s+/', ' ', trim( $img->getAttribute( 'alt' ) ) );
		$alt = str_replace( [ '\\', '[', ']' ], [ '\\\\', '\\[', '\\]' ], $alt );
		return '![' . $alt . '](' . $this->url( $src ) . ')';
	}

	/** Make an address absolute and safe to put between the brackets of a Markdown link. */
	private function url( $url ) {
		$url = trim( (string) $url );

		if ( '' !== $this->base && '' !== $url && '#' !== $url[0] && ! preg_match( '~^[a-z][a-z0-9+.-]*:~i', $url ) ) {
			$url = WP_Http::make_absolute_url( $url, $this->base );
		}

		return str_replace(
			[ ' ', '(', ')', '<', '>', "\n", "\t" ],
			[ '%20', '%28', '%29', '%3C', '%3E', '', '' ],
			$url
		);
	}

	/** Finish a paragraph: trim it and escape line starts Markdown would read as a heading, list or quote. */
	private function paragraph( $text ) {
		// Line breaks: a backslash at the end of the line, with none left dangling at either end.
		$text = preg_replace( '/\s*\x01\s*/', "\x01", (string) $text );
		$text = trim( preg_replace( '/\s+/', ' ', $text ), " \x01" );
		$text = str_replace( "\x01", "\\\n", preg_replace( '/\x01+/', "\x01", $text ) );
		if ( '' === $text ) {
			return '';
		}

		$lines = explode( "\n", $text );
		foreach ( $lines as $i => $line ) {
			$line        = preg_replace( '/^(#{1,6}(?:\s|$)|>|[-+](?:\s|$)|(?:=+|-{3,})\s*$)/', '\\\\$1', $line );
			$lines[ $i ] = preg_replace( '/^(\d+)([.)])(\s|$)/', '$1\\\\$2$3', $line );
		}
		return implode( "\n", $lines );
	}

	/** Inline content for places that must stay on one line, such as headings. */
	private function one_line( $text ) {
		return trim( preg_replace( '/\s+/', ' ', str_replace( "\x01", ' ', (string) $text ) ) );
	}
}
