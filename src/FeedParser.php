<?php
/**
 * Reads Google product feeds: RSS 2.0 / Atom XML with the g: namespace, CSV and TSV.
 *
 * @package FeedMismatchChecker
 */

namespace RSFMC;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams large local temp files line by line; WP_Filesystem has no streaming read API.

/**
 * Streaming parser. XML is read with XMLReader so large feeds do not load into memory,
 * and the network and entity loading are disabled.
 */
final class FeedParser {

	const MAX_ITEMS = 200000;

	/** @var \DateTimeZone Store timezone, used for sale dates without an offset. */
	private $tz;

	/** @var string Currency used when a price has none. */
	private $defaultCurrency;

	/** @var string[] Problems found while parsing (not per-item issues). */
	public $warnings = array();

	/** @var string Detected format: xml, csv, tsv. */
	public $format = '';

	/**
	 * @param \DateTimeZone $tz              Store timezone.
	 * @param string        $defaultCurrency Store currency.
	 */
	public function __construct( \DateTimeZone $tz, $defaultCurrency = '' ) {
		$this->tz              = $tz;
		$this->defaultCurrency = $defaultCurrency;
	}

	/**
	 * Parse a feed file.
	 *
	 * @param string $path File path.
	 * @return FeedItem[]
	 * @throws \RuntimeException When the file is not a readable feed.
	 */
	public function parseFile( $path ) {
		return iterator_to_array( $this->items( $path ), false );
	}

	public $offset = 0;
	public $position = 0;
	public $warningCount = 0;

	private function warn( $message ) {
		++$this->warningCount;
		if ( count( $this->warnings ) < 20 ) {
			$this->warnings[] = $message;
		}
	}

	/** Stream valid items for consumers that do not need a resumable cursor. */
	public function items( $path ) {
		$count = 0;
		foreach ( $this->rows( $path ) as $item ) {
			if ( $item ) {
				if ( ++$count > self::MAX_ITEMS ) {
					$this->warn( sprintf( 'Only the first %d items were read.', self::MAX_ITEMS ) );
					break;
				}
				yield $item;
			}
		}
	}

	/** Yield a record or null for a skipped row, so even invalid rows count towards a batch. */
	public function rows( $path, $position = 0, $offset = 0 ) {
		$this->position = $position;
		$this->offset = $offset;
		$this->warnings = array();
		$this->warningCount = 0;
		$fh = @fopen( $path, 'rb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'The feed file could not be opened.' );
		}
		$head = (string) fread( $fh, 4096 );
		fclose( $fh );
		$head = preg_replace( '/^\xEF\xBB\xBF/', '', $head );
		$trim = ltrim( $head );
		if ( '' === $trim ) {
			throw new \RuntimeException( 'The feed is empty.' );
		}
		if ( '<' === $trim[0] ) {
			if ( preg_match( '/<html[\s>]|<!doctype html/i', $trim ) ) {
				throw new \RuntimeException( 'The URL returned a web page, not a feed. Check the feed URL (a login page or an error page?).' );
			}
			$this->format = 'xml';
			yield from $this->parseXml( $path );
			return;
		}
		$firstLine    = strtok( $head, "\n" );
		$this->format = substr_count( $firstLine, "\t" ) > substr_count( $firstLine, ',' ) ? 'tsv' : 'csv';
		yield from $this->parseDelimited( $path, 'tsv' === $this->format ? "\t" : ',' );
	}

	/**
	 * @param string $path File path.
	 * @return \Generator
	 * @throws \RuntimeException On invalid XML.
	 */
	private function parseXml( $path ) {
		$prev   = libxml_use_internal_errors( true );
		$reader = new \XMLReader();
		if ( ! $reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			libxml_use_internal_errors( $prev );
			throw new \RuntimeException( 'The feed is not valid XML.' );
		}
		$line = 0;
		$skip = $this->position;
		$valid = false;
		libxml_clear_errors();
		try {
			$ok = @$reader->read();
			while ( $ok ) {
				$name = strtolower( (string) $reader->localName );
				if ( \XMLReader::ELEMENT !== $reader->nodeType || ( 'item' !== $name && 'entry' !== $name ) ) {
					$ok = @$reader->read();
					continue;
				}
				// Advance past completed elements without expanding or re-parsing their DOM.
				if ( ++$line <= $skip ) {
					$ok = @$reader->next();
					continue;
				}
				$this->position = $line;
				$xml = $reader->readOuterXml();
				$ok = @$reader->next();
				$fields = '' === $xml ? null : $this->xmlFields( $xml );
				if ( null === $fields ) {
					$this->warn( sprintf( 'Item %d could not be read and was skipped.', $line ) );
					yield null;
				} else {
					$item = $this->build( $fields, $line );
					$valid = $valid || null !== $item;
					yield $item;
				}
			}
			$errors = libxml_get_errors();
			libxml_clear_errors();
			if ( ! $valid && ! empty( $errors ) ) {
				throw new \RuntimeException( 'The feed is not valid XML: ' . trim( $errors[0]->message ) );
			}
			if ( ! empty( $errors ) ) {
				$this->warn( 'The feed has XML errors; items after the first error may be missing.' );
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
		}
	}

	/**
	 * Flatten one <item>/<entry> into lower-case field => value, namespace prefixes dropped.
	 *
	 * @param string $xml Item XML.
	 * @return array<string,string>|null
	 */
	private function xmlFields( $xml ) {
		// The item is re-parsed alone; declare the common prefixes so g: works even when
		// the namespace was declared on the root only.
		$wrapped = '<fmc xmlns:g="http://base.google.com/ns/1.0" xmlns:c="http://base.google.com/cns/1.0" xmlns:atom="http://www.w3.org/2005/Atom">' . $xml . '</fmc>';
		$doc     = new \DOMDocument();
		if ( ! @$doc->loadXML( $wrapped, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT ) ) {
			// Undeclared prefixes appear when the item copied its own xmlns already; try raw.
			if ( ! @$doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT ) ) {
				return null;
			}
			$root = $doc->documentElement;
		} else {
			$root = $doc->documentElement->firstChild;
			while ( $root && XML_ELEMENT_NODE !== $root->nodeType ) {
				$root = $root->nextSibling;
			}
		}
		if ( ! $root ) {
			return null;
		}
		$out = array();
		foreach ( $root->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			$key = strtolower( $child->localName );
			// Atom links carry the URL in href.
			if ( 'link' === $key && $child->hasAttribute( 'href' ) && '' === trim( $child->textContent ) ) {
				$val = $child->getAttribute( 'href' );
			} else {
				$val = trim( $child->textContent );
			}
			// Google namespace wins over a plain RSS element of the same name.
			$isGoogle = 0 === strpos( (string) $child->namespaceURI, 'http://base.google.com/' );
			if ( 'additional_image_link' === $key && isset( $out[ $key ] ) && '' !== $val ) {
				$out[ $key ] .= "\n" . $val;
				continue;
			}
			if ( ! isset( $out[ $key ] ) || ( $isGoogle && '' !== $val ) ) {
				$out[ $key ] = $val;
			}
		}
		return $out;
	}

	/**
	 * @param string $path      File path.
	 * @param string $delimiter Field delimiter.
	 * @return \Generator
	 * @throws \RuntimeException When there is no id column.
	 */
	private function parseDelimited( $path, $delimiter ) {
		$fh = fopen( $path, 'rb' );
		$header = fgetcsv( $fh, 0, $delimiter, '"', '' );
		if ( ! is_array( $header ) ) {
			fclose( $fh );
			throw new \RuntimeException( 'The feed has no header row.' );
		}
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header[0] );
		$cols      = array();
		foreach ( $header as $i => $h ) {
			$h = strtolower( trim( (string) $h ) );
			$h = preg_replace( '/^g:/', '', $h );
			$h = str_replace( ' ', '_', $h );
			$cols[ $i ] = $h;
		}
		if ( ! in_array( 'id', $cols, true ) ) {
			fclose( $fh );
			throw new \RuntimeException( 'The feed has no "id" column.' );
		}
		try {
			if ( $this->offset && 0 !== fseek( $fh, $this->offset ) ) {
				throw new \RuntimeException( 'Could not resume the feed.' );
			}
			while ( ( $row = fgetcsv( $fh, 0, $delimiter, '"', '' ) ) !== false ) {
				++$this->position;
				$this->offset = ftell( $fh );
				if ( array( null ) === $row ) {
					yield null;
					continue;
				}
				$fields = array();
				foreach ( $cols as $i => $name ) {
					$fields[ $name ] = isset( $row[ $i ] ) ? trim( (string) $row[ $i ] ) : '';
				}
				yield $this->build( $fields, $this->position + 1 );
			}
		} finally {
			fclose( $fh );
		}
	}

	/**
	 * @param array<string,string> $f    Fields.
	 * @param int                  $line Position.
	 * @return FeedItem|null
	 */
	private function build( array $f, $line ) {
		$id = isset( $f['id'] ) ? trim( $f['id'] ) : '';
		if ( '' === $id ) {
			$this->warn( sprintf( 'Item %d has no id and was skipped.', $line ) );
			return null;
		}
		$item                  = new FeedItem();
		$item->id              = $id;
		$item->line            = $line;
		$item->groupId         = isset( $f['item_group_id'] ) ? $f['item_group_id'] : '';
		$item->title           = isset( $f['title'] ) ? $f['title'] : '';
		$item->link            = isset( $f['link'] ) ? $f['link'] : '';
		$item->price           = isset( $f['price'] ) ? Money::parse( $f['price'], $this->defaultCurrency ) : null;
		$item->salePrice       = isset( $f['sale_price'] ) ? Money::parse( $f['sale_price'], $this->defaultCurrency ) : null;
		$item->availabilityRaw = isset( $f['availability'] ) ? $f['availability'] : '';
		$item->availability    = FeedItem::normalizeAvailability( $item->availabilityRaw );
		$item->sku             = isset( $f['sku'] ) ? $f['sku'] : '';
		$item->image           = isset( $f['image_link'] ) ? trim( $f['image_link'] ) : '';
		if ( ! empty( $f['additional_image_link'] ) ) {
			$extra = preg_split( '/\s*\n\s*|\s*,\s*(?=https?:)/i', trim( $f['additional_image_link'] ) );
			$item->additionalImages = array_slice( array_values( array_filter( array_map( 'trim', $extra ) ) ), 0, 10 );
		}
		if ( ! empty( $f['sale_price_effective_date'] ) ) {
			$item->saleWindow = $this->parseWindow( $f['sale_price_effective_date'] );
		}
		return $item;
	}

	/**
	 * Parse "start/end" ISO 8601 (either side may be empty). Dates without an offset are in
	 * the store timezone.
	 *
	 * @param string $raw Raw value.
	 * @return array{0:int,1:int}|null
	 */
	public function parseWindow( $raw ) {
		$parts = explode( '/', trim( $raw ), 2 );
		if ( count( $parts ) !== 2 ) {
			$this->warn( sprintf( 'Unreadable sale_price_effective_date "%s".', $raw ) );
			return null;
		}
		$out = array();
		foreach ( $parts as $p ) {
			$p = trim( $p );
			if ( '' === $p ) {
				$out[] = 0;
				continue;
			}
			try {
				$d = new \DateTimeImmutable( $p, $this->tz );
			} catch ( \Exception $e ) {
				$this->warn( sprintf( 'Unreadable sale_price_effective_date "%s".', $raw ) );
				return null;
			}
			$out[] = $d->getTimestamp();
		}
		return array( $out[0], $out[1] );
	}
}
