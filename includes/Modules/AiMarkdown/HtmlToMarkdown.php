<?php
/**
 * Local HTML to markdown conversion of the AI Markdown module.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiMarkdown;

defined( 'ABSPATH' ) || exit;

/**
 * Converts post content to markdown without any external service or PHP extension.
 *
 * The input is scanned tag by tag into a small tree (no regular expression ever spans an element, so broken or huge
 * markup cannot cause catastrophic backtracking) and the tree is rendered. Plain text keeps its line breaks, because
 * classic editor content uses them as paragraph breaks. Shortcodes are left as they are (nothing is executed).
 */
final class HtmlToMarkdown {

	/** Deeper nesting is flattened into the parent element. */
	private const MAX_DEPTH = 80;

	/** Stands for one level of list indentation until the output is finished. */
	private const INDENT = "\x01";

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	/** Elements dropped together with their content. */
	private const DROPPED = array( 'script', 'style', 'template', 'noscript', 'svg' );

	private const BLOCKS = array( 'address', 'article', 'aside', 'body', 'caption', 'center', 'dd', 'details', 'dialog', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'header', 'html', 'main', 'nav', 'p', 'section', 'summary' );

	/** @var array<int, string> Fenced code blocks, put back at the end so no cleanup touches them. */
	private array $code = array();

	/**
	 * Convert an HTML fragment.
	 *
	 * @param string $html HTML.
	 * @return string Markdown without a trailing newline.
	 */
	public static function convert( string $html ): string {
		$converter = new self();
		$html      = str_replace( array( "\x00", "\x01", "\r\n", "\r" ), array( '', '', "\n", "\n" ), $html );
		return $converter->finish( $converter->render_children( $converter->parse( $html ) ) );
	}

	/* ---------------------------------------------------------------- parsing */

	/**
	 * Build a tree of the markup. A node is a text string or an array {tag, attrs, children}.
	 *
	 * @param string $html HTML.
	 * @return array<string, mixed> Root node.
	 */
	private function parse( string $html ): array {
		$stack  = array( array( 'tag' => '', 'attrs' => '', 'children' => array() ) );
		$length = strlen( $html );
		$pos    = 0;
		$text   = '';

		while ( $pos < $length ) {
			$next = strpos( $html, '<', $pos );
			if ( false === $next ) {
				$text .= substr( $html, $pos );
				break;
			}
			$text .= substr( $html, $pos, $next - $pos );
			$pos   = $next;

			if ( 0 === substr_compare( $html, '<!--', $pos, 4 ) ) {
				$end = strpos( $html, '-->', $pos + 4 );
				$pos = false === $end ? $length : $end + 3;
				continue;
			}
			$after = $html[ $pos + 1 ] ?? '';
			if ( '!' === $after || '?' === $after ) {
				$end = strpos( $html, '>', $pos );
				$pos = false === $end ? $length : $end + 1;
				continue;
			}
			// Quoted attribute values may contain ">"; the second pattern catches a tag with an unbalanced quote.
			if ( ! preg_match( '/\G<(\/?)([a-zA-Z][a-zA-Z0-9:-]*+)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/', $html, $m, 0, $pos )
				&& ! preg_match( '/\G<(\/?)([a-zA-Z][a-zA-Z0-9:-]*+)([^<>]*+)>/', $html, $m, 0, $pos ) ) {
				$text .= '<';
				++$pos;
				continue;
			}
			$pos += strlen( $m[0] );
			$tag  = strtolower( $m[2] );

			if ( '' !== $text ) {
				$stack[ count( $stack ) - 1 ]['children'][] = $text;
				$text                                       = '';
			}

			if ( '/' === $m[1] ) {
				$this->close( $stack, $tag );
				continue;
			}
			if ( in_array( $tag, self::DROPPED, true ) ) {
				if ( ! str_ends_with( $m[3], '/' ) ) {
					$end = stripos( $html, '</' . $tag, $pos );
					$gt  = false === $end ? false : strpos( $html, '>', $end );
					$pos = false === $gt ? $length : $gt + 1;
				}
				continue;
			}
			$this->auto_close( $stack, $tag );
			$node = array( 'tag' => $tag, 'attrs' => $m[3], 'children' => array() );
			if ( in_array( $tag, self::VOID, true ) || str_ends_with( $m[3], '/' ) ) {
				$stack[ count( $stack ) - 1 ]['children'][] = $node;
			} elseif ( count( $stack ) < self::MAX_DEPTH ) {
				$stack[] = $node;
			}
		}

		if ( '' !== $text ) {
			$stack[ count( $stack ) - 1 ]['children'][] = $text;
		}
		while ( count( $stack ) > 1 ) {
			$this->pop( $stack );
		}
		return $stack[0];
	}

	/**
	 * @param array<int, array<string, mixed>> $stack Open elements.
	 */
	private function pop( array &$stack ): void {
		$node                                       = array_pop( $stack );
		$stack[ count( $stack ) - 1 ]['children'][] = $node;
	}

	/**
	 * Close the nearest open element of the tag (and everything opened inside it); a stray closing tag is ignored.
	 *
	 * @param array<int, array<string, mixed>> $stack Open elements.
	 */
	private function close( array &$stack, string $tag ): void {
		for ( $i = count( $stack ) - 1; $i > 0; $i-- ) {
			if ( $stack[ $i ]['tag'] === $tag ) {
				while ( count( $stack ) > $i ) {
					$this->pop( $stack );
				}
				return;
			}
		}
	}

	/**
	 * Implied end tags: <li>one<li>two, <tr><td>a<td>b, <p>a<p>b.
	 *
	 * @param array<int, array<string, mixed>> $stack Open elements.
	 */
	private function auto_close( array &$stack, string $tag ): void {
		$rules = array(
			'li' => array( array( 'li' ), array( 'ul', 'ol' ) ),
			'tr' => array( array( 'tr' ), array( 'table' ) ),
			'td' => array( array( 'td', 'th' ), array( 'tr', 'table' ) ),
			'th' => array( array( 'td', 'th' ), array( 'tr', 'table' ) ),
		);
		if ( isset( $rules[ $tag ] ) ) {
			[ $same, $boundary ] = $rules[ $tag ];
			for ( $i = count( $stack ) - 1; $i > 0; $i-- ) {
				if ( in_array( $stack[ $i ]['tag'], $boundary, true ) ) {
					return;
				}
				if ( in_array( $stack[ $i ]['tag'], $same, true ) ) {
					while ( count( $stack ) > $i ) {
						$this->pop( $stack );
					}
					return;
				}
			}
		} elseif ( 'p' === $stack[ count( $stack ) - 1 ]['tag'] && ( in_array( $tag, self::BLOCKS, true ) || in_array( $tag, array( 'ul', 'ol', 'table', 'pre', 'blockquote', 'hr' ), true ) || preg_match( '/^h[1-6]$/', $tag ) ) ) {
			$this->pop( $stack );
		}
	}

	/* ---------------------------------------------------------------- rendering */

	/**
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open ("**", "*", "a").
	 */
	private function render_children( array $node, array $in = array() ): string {
		$out = '';
		foreach ( $node['children'] as $child ) {
			$out .= is_string( $child ) ? $this->text( $child ) : $this->render( $child, $in );
		}
		return $out;
	}

	private function text( string $raw ): string {
		$text = self::decode( $raw );
		return (string) preg_replace( array( '/[ \t]*+\n[ \t]*+/', '/[ \t]{2,}+/' ), array( "\n", ' ' ), $text );
	}

	/**
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open.
	 */
	private function render( array $node, array $in ): string {
		$tag = $node['tag'];
		switch ( $tag ) {
			case 'br':
				return "\n";
			case 'hr':
				return "\n\n---\n\n";
			case 'img':
				return $this->image( $node );
			case 'pre':
				return $this->pre( $node );
			case 'code':
			case 'kbd':
			case 'samp':
				return $this->inline_code( $node );
			case 'ul':
			case 'ol':
				return $this->list_block( $node, $in );
			case 'li':
				return "\n" . $this->item( '- ', $this->render_children( $node, $in ) ) . "\n";
			case 'table':
				return $this->table( $node, $in );
			case 'blockquote':
				return $this->quote( $this->render_children( $node, $in ) );
			case 'a':
				return $this->link( $node, $in );
			case 'strong':
			case 'b':
				return $this->emphasis( $node, $in, '**' );
			case 'em':
			case 'i':
				return $this->emphasis( $node, $in, '*' );
		}
		$inner = $this->render_children( $node, $in );
		if ( 2 === strlen( $tag ) && 'h' === $tag[0] && $tag[1] >= '1' && $tag[1] <= '6' ) {
			$inner = self::one_line( $inner );
			return '' === $inner ? '' : "\n\n" . str_repeat( '#', (int) $tag[1] ) . ' ' . $inner . "\n\n";
		}
		if ( in_array( $tag, self::BLOCKS, true ) ) {
			return self::is_blank( $inner ) ? "\n" : "\n\n" . self::trim_block( $inner ) . "\n\n";
		}
		// A stray table part or an unknown (inline) element: only its content.
		return $inner;
	}

	/**
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open.
	 */
	private function emphasis( array $node, array $in, string $mark ): string {
		$nested      = isset( $in[ $mark ] );
		$in[ $mark ] = true;
		$inner       = $this->render_children( $node, $in );
		if ( $nested ) {
			return $inner;
		}
		// Markers must hug the text, and must be repeated on every line of a multi-line element.
		$lines = explode( "\n", $inner );
		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^([ \t\x01]*+(?:(?:- |\d++\. |#{1,6} |> )[ \t]*+)?+)(.*?)([ \t]*+)$/', $line, $m ) && ! self::is_blank( $m[2] ) && false === strpos( $m[2], "\x00" ) ) {
				$lines[ $i ] = $m[1] . $mark . $m[2] . $mark . $m[3];
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open.
	 */
	private function link( array $node, array $in ): string {
		$nested  = isset( $in['a'] );
		$in['a'] = true;
		$inner   = $this->render_children( $node, $in );
		$href    = trim( self::attr( $node, 'href' ) );
		if ( $nested || '' === $href || '#' === $href[0] || preg_match( '/^(?:javascript|data|vbscript):/i', $href ) || false !== strpos( $inner, "\x00" ) ) {
			return $inner;
		}
		$label = self::one_line( $inner );
		if ( '' === $label ) {
			return $inner;
		}
		preg_match( '/^\s*+/', $inner, $before );
		preg_match( '/\s*+$/', $inner, $after );
		return $before[0] . '[' . $label . '](' . self::url( $href ) . ')' . $after[0];
	}

	/**
	 * @param array<string, mixed> $node Element.
	 */
	private function image( array $node ): string {
		$src = trim( self::attr( $node, 'src' ) );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			$src = trim( self::attr( $node, 'data-src' ) ); // Lazy loaded images.
		}
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			return '';
		}
		$alt = str_replace( array( '[', ']' ), array( '\\[', '\\]' ), self::one_line( self::attr( $node, 'alt' ) ) );
		return '![' . $alt . '](' . self::url( $src ) . ')';
	}

	/**
	 * Raw text of an element (code): whitespace kept, markup removed, entities decoded.
	 *
	 * @param array<string, mixed> $node Element.
	 */
	private function raw_text( array $node ): string {
		$out = '';
		foreach ( $node['children'] as $child ) {
			if ( is_string( $child ) ) {
				$out .= self::decode( $child );
			} else {
				$out .= 'br' === $child['tag'] ? "\n" : $this->raw_text( $child );
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $node Element.
	 */
	private function inline_code( array $node ): string {
		$code = str_replace( "\n", ' ', $this->raw_text( $node ) );
		if ( '' === trim( $code ) ) {
			return $code;
		}
		return self::backticked( $code );
	}

	private static function backticked( string $code ): string {
		$fence = '`';
		while ( str_contains( $code, $fence ) ) {
			$fence .= '`';
		}
		$pad = '`' === $code[0] || '`' === substr( $code, -1 ) ? ' ' : '';
		return $fence . $pad . $code . $pad . $fence;
	}

	/**
	 * @param array<string, mixed> $node Element.
	 */
	private function pre( array $node ): string {
		$code = trim( $this->raw_text( $node ), "\n" );
		if ( '' === trim( $code ) ) {
			return '';
		}
		$classes = self::attr( $node, 'class' );
		foreach ( $node['children'] as $child ) {
			if ( is_array( $child ) && 'code' === $child['tag'] ) {
				$classes .= ' ' . self::attr( $child, 'class' );
			}
		}
		$language = preg_match( '/(?:^|\s)(?:language|lang)-([A-Za-z0-9_+#-]++)/', $classes, $m ) ? $m[1] : '';
		$fence    = '```';
		while ( str_contains( $code, $fence ) ) {
			$fence .= '`';
		}
		$this->code[] = $fence . $language . "\n" . $code . "\n" . $fence;
		return "\n\n\x00" . ( count( $this->code ) - 1 ) . "\x00\n\n";
	}

	/**
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open.
	 */
	private function list_block( array $node, array $in ): string {
		$ordered = 'ol' === $node['tag'];
		$start   = self::attr( $node, 'start' );
		$number  = $ordered && ctype_digit( $start ) ? (int) $start : 1;
		$lines   = array();
		$width   = 2;
		foreach ( $node['children'] as $child ) {
			if ( is_array( $child ) && 'li' === $child['tag'] ) {
				$marker = $ordered ? $number++ . '. ' : '- ';
				$width  = strlen( $marker );
				$item   = $this->item( $marker, $this->render_children( $child, $in ) );
				if ( '' !== $item ) {
					$lines[] = $item;
				}
				continue;
			}
			// A list placed directly inside a list (invalid but common) belongs under the previous item.
			$extra = self::trim_block( is_string( $child ) ? $this->text( $child ) : $this->render( $child, $in ) );
			if ( ! self::is_blank( $extra ) ) {
				$lines[] = $lines ? self::indent( $extra, $width ) : $extra;
			}
		}
		return $lines ? "\n\n" . implode( "\n", $lines ) . "\n\n" : '';
	}

	private function item( string $marker, string $inner ): string {
		$inner = (string) preg_replace( '/\n{3,}+/', "\n\n", self::trim_block( $inner ) );
		if ( '' === $inner ) {
			return '';
		}
		// A nested list follows its item text directly.
		$inner = (string) preg_replace( '/\n\n(?=\x01*+(?:- |\d++\. ))/', "\n", $inner );
		$parts = explode( "\n", $inner, 2 );
		return $marker . $parts[0] . ( isset( $parts[1] ) ? "\n" . self::indent( $parts[1], strlen( $marker ) ) : '' );
	}

	private static function indent( string $block, int $width ): string {
		return (string) preg_replace( '/^(?=.)/m', str_repeat( self::INDENT, $width ), $block );
	}

	private function quote( string $inner ): string {
		$inner = (string) preg_replace( '/\n{3,}+/', "\n\n", self::trim_block( $inner ) );
		if ( '' === $inner ) {
			return '';
		}
		$lines = array();
		foreach ( explode( "\n", $inner ) as $line ) {
			$line    = ltrim( $line, " \t" );
			$lines[] = self::is_blank( $line ) ? '>' : '> ' . $line;
		}
		return "\n\n" . implode( "\n", $lines ) . "\n\n";
	}

	/**
	 * GitHub style pipe table; the first row is the header. A one column table is layout, so only its content is kept.
	 *
	 * @param array<string, mixed> $node Element.
	 * @param array<string, bool>  $in   Formatting already open.
	 */
	private function table( array $node, array $in ): string {
		$rows    = array();
		$caption = '';
		$this->collect_rows( $node, $rows, $caption, $in );

		$columns = 0;
		foreach ( $rows as $row ) {
			$columns = max( $columns, count( $row ) );
		}
		$out = '' === $caption ? '' : "\n\n" . $caption;

		if ( $columns < 2 ) {
			foreach ( $rows as $row ) {
				$cell = self::trim_block( $row[0] ?? '' );
				if ( ! self::is_blank( $cell ) ) {
					$out .= "\n\n" . $cell;
				}
			}
			return $out . "\n\n";
		}

		$lines = array();
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $cell ) {
				$cell    = (string) preg_replace_callback(
					'/\x00(\d++)\x00/',
					fn ( array $m ): string => self::backticked( self::one_line( (string) preg_replace( '/^`++.*+\n|\n`++$/', '', $this->code[ (int) $m[1] ] ) ) ),
					$cell
				);
				$cells[] = str_replace( '|', '\\|', self::one_line( str_replace( self::INDENT, '', $cell ) ) );
			}
			if ( '' === implode( '', $cells ) ) {
				continue;
			}
			$lines[] = '| ' . implode( ' | ', array_pad( $cells, $columns, '' ) ) . ' |';
			if ( 1 === count( $lines ) ) {
				$lines[] = '|' . str_repeat( ' --- |', $columns );
			}
		}
		return $out . ( $lines ? "\n\n" . implode( "\n", $lines ) : '' ) . "\n\n";
	}

	/**
	 * Rows of one table (nested tables stay inside their cell).
	 *
	 * @param array<string, mixed>           $node    Table or row group.
	 * @param array<int, array<int, string>> $rows    Collected rows of rendered cells.
	 * @param string                         $caption Table caption.
	 * @param array<string, bool>            $in      Formatting already open.
	 */
	private function collect_rows( array $node, array &$rows, string &$caption, array $in ): void {
		$loose = array();
		foreach ( $node['children'] as $child ) {
			if ( is_string( $child ) ) {
				continue;
			}
			if ( 'td' === $child['tag'] || 'th' === $child['tag'] ) {
				$loose[] = $this->render_children( $child, $in );
				for ( $i = min( 20, (int) self::attr( $child, 'colspan' ) ); $i > 1; $i-- ) {
					$loose[] = '';
				}
			} elseif ( 'caption' === $child['tag'] ) {
				$caption = self::one_line( $this->render_children( $child, $in ) );
			} else {
				$this->collect_rows( $child, $rows, $caption, $in );
			}
		}
		if ( $loose ) {
			$rows[] = $loose;
		}
	}

	/* ---------------------------------------------------------------- helpers */

	private function finish( string $out ): string {
		$out = (string) preg_replace( '/[ \t]++$/m', '', $out );
		$out = (string) preg_replace( '/^[ \t]++/m', '', $out );
		$out = (string) preg_replace( '/^(?:\xC2\xA0|[ \t])++$/m', '', $out );
		$out = self::trim_block( (string) preg_replace( '/\n{3,}+/', "\n\n", $out ) );
		$out = str_replace( self::INDENT, ' ', $out );
		// Code goes back with the quote and list prefix of its first line carried to the other lines.
		return (string) preg_replace_callback(
			'/^([^\n\x00]*+)\x00(\d++)\x00/m',
			fn ( array $m ): string => $m[1] . str_replace( "\n", "\n" . preg_replace( '/[^>]/', ' ', $m[1] ), $this->code[ (int) $m[2] ] ),
			$out
		);
	}

	private static function decode( string $value ): string {
		return str_replace( array( "\x00", "\x01" ), '', html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @param array<string, mixed> $node Element.
	 */
	private static function attr( array $node, string $name ): string {
		// Attributes are read one after another, so a name inside another value never matches.
		preg_match_all( '/([^\s"\'=<>\/]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'<>]++)))?+/', (string) $node['attrs'], $all, PREG_SET_ORDER );
		foreach ( $all as $m ) {
			if ( 0 === strcasecmp( $m[1], $name ) ) {
				return self::decode( ( $m[2] ?? '' ) . ( $m[3] ?? '' ) . ( $m[4] ?? '' ) );
			}
		}
		return '';
	}

	private static function url( string $url ): string {
		return str_replace( array( ' ', '(', ')', "\n", "\t", '<', '>' ), array( '%20', '%28', '%29', '', '', '%3C', '%3E' ), $url );
	}

	private static function one_line( string $value ): string {
		return trim( (string) preg_replace( '/[\s\x01]++/', ' ', $value ) );
	}

	private static function is_blank( string $value ): bool {
		return 1 === preg_match( '/^(?:[\s\x01]|\xC2\xA0)*+$/', $value );
	}

	/** Trim outer blank lines and spaces, but keep the indentation markers of the first line. */
	private static function trim_block( string $value ): string {
		return trim( $value, " \t\n" );
	}
}
