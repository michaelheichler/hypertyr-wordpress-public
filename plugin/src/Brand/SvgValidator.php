<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SvgValidator {

	private const SVG_NS             = 'http://www.w3.org/2000/svg';
	private const XML_NS             = 'http://www.w3.org/XML/1998/namespace';
	private const MAX_DEPTH          = 16;
	private const MAX_NODES          = 4096;
	private const NUMBER_PATTERN     = '/\A[+-]?(?:\d+(?:\.\d+)?|\.\d+)\z/';
	private const NONNEG_PATTERN     = '/\A\+?(?:\d+(?:\.\d+)?|\.\d+)\z/';
	private const VIEWBOX_PATTERN    = '/\A([+-]?(?:\d+(?:\.\d+)?|\.\d+))[\s,]+([+-]?(?:\d+(?:\.\d+)?|\.\d+))[\s,]+([+-]?(?:\d+(?:\.\d+)?|\.\d+))[\s,]+([+-]?(?:\d+(?:\.\d+)?|\.\d+))\z/';
	private const COLOR_PATTERN      = '/\A(?:#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})|rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(?:\s*,\s*(?:0|1|0?\.\d+))?\s*\)|none|currentColor|[a-z]{3,20})\z/';
	private const TRANSFORM_PATTERN  = '/\A(?:(?:translate|scale|rotate|matrix)\(\s*[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[\s,]+[+-]?(?:\d+(?:\.\d+)?|\.\d+))*\s*\)\s*)+\z/';
	private const PATH_DATA_PATTERN  = '/\A[MmZzLlHhVvCcSsQqTtAa0-9eE.,+\-\s]+\z/';
	private const POINTS_PATTERN     = '/\A[0-9eE.,+\-\s]+\z/';
	private const ID_PATTERN         = '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/';
	private const UNSAFE_VALUE_REGEX = '/(?:url\s*\(|javascript\s*:|vbscript\s*:|data\s*:|https?:\/\/|\/\/|expression\s*\(|@import|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F])/i';
	private const ALLOWED_ATTRIBUTES = array(
		'svg'     => array( 'viewBox', 'width', 'height', 'role', 'aria-label', 'aria-hidden', 'fill', 'fill-rule' ),
		'g'       => array( 'id', 'fill', 'transform' ),
		'path'    => array( 'd', 'fill', 'fill-rule' ),
		'polygon' => array( 'points', 'fill' ),
		'rect'    => array( 'x', 'y', 'width', 'height', 'rx', 'fill', 'fill-opacity', 'stroke', 'stroke-width' ),
	);
	private const VALUE_PATTERNS     = array(
		'viewBox'      => self::VIEWBOX_PATTERN,
		'width'        => self::NONNEG_PATTERN,
		'height'       => self::NONNEG_PATTERN,
		'rx'           => self::NONNEG_PATTERN,
		'stroke-width' => self::NONNEG_PATTERN,
		'x'            => self::NUMBER_PATTERN,
		'y'            => self::NUMBER_PATTERN,
		'fill'         => self::COLOR_PATTERN,
		'stroke'       => self::COLOR_PATTERN,
		'id'           => self::ID_PATTERN,
		'transform'    => self::TRANSFORM_PATTERN,
		'd'            => self::PATH_DATA_PATTERN,
		'points'       => self::POINTS_PATTERN,
	);

	private int $node_count = 0;

	public function validate( string $bytes ): void {
		$this->assert_safe_raw_xml( $bytes );
		$dom = $this->load_dom( $bytes );
		$this->assert_document_structure( $dom );
		$root = $dom->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( ! $root instanceof \DOMElement ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG document has no root element.' );
		}
		$this->validate_root_dimensions( $root );
		$this->node_count = 0;
		$this->walk_element( $root, new \DOMXPath( $dom ), 0 );
	}

	private function assert_safe_raw_xml( string $bytes ): void {
		if ( '' === $bytes || str_contains( $bytes, "\0" ) || 1 !== preg_match( '//u', $bytes ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG must be valid non-empty UTF-8 without NUL bytes.' );
		}
		if ( str_contains( $bytes, '<?' ) || 1 === preg_match( '/<!(?!\-\-)/', $bytes ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG contains disallowed document type, entity, CDATA, or processing instruction.' );
		}
	}

	private function load_dom( string $bytes ): \DOMDocument {
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();
		try {
			$dom    = new \DOMDocument();
			$loaded = $dom->loadXML( $bytes, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
			$errors = libxml_get_errors();
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors( $previous );
		}
		if ( true !== $loaded || array() !== $errors || null !== $dom->doctype ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG XML parsing failed or contained a document type.' );
		}
		return $dom;
	}

	private function assert_document_structure( \DOMDocument $dom ): void {
		$root = $dom->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		foreach ( $dom->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$node_type = $child->nodeType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( XML_COMMENT_NODE === $node_type ) {
				continue;
			}
			if ( XML_ELEMENT_NODE === $node_type && $child === $root ) {
				continue;
			}
			throw new BrandVerificationException( 'invalid_svg', 'SVG document contains disallowed top-level nodes.' );
		}
		if ( ! $root instanceof \DOMElement || 'svg' !== $root->localName || self::SVG_NS !== $root->namespaceURI ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new BrandVerificationException( 'invalid_svg', 'SVG root element or namespace is invalid.' );
		}
	}

	private function validate_root_dimensions( \DOMElement $root ): void {
		if ( ! $root->hasAttribute( 'viewBox' ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG root must declare a viewBox.' );
		}
		$viewbox = trim( $root->getAttribute( 'viewBox' ) );
		if ( 1 !== preg_match( self::VIEWBOX_PATTERN, $viewbox, $matches ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG viewBox format is invalid.' );
		}
		$this->assert_positive_bounds( (float) $matches[3], (float) $matches[4] );
		$width  = $root->hasAttribute( 'width' ) ? $this->parse_positive_axis( $root->getAttribute( 'width' ) ) : null;
		$height = $root->hasAttribute( 'height' ) ? $this->parse_positive_axis( $root->getAttribute( 'height' ) ) : null;
		if ( null !== $width && null !== $height ) {
			$this->assert_positive_bounds( $width, $height );
		}
	}

	private function parse_positive_axis( string $raw ): float {
		$trimmed = trim( $raw );
		if ( 1 !== preg_match( self::NUMBER_PATTERN, $trimmed ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG dimension must be a plain decimal number.' );
		}
		$value = (float) $trimmed;
		if ( ! is_finite( $value ) || $value <= 0.0 || $value > (float) PackLimits::MAX_IMAGE_AXIS ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG dimension is outside allowed bounds.' );
		}
		return $value;
	}

	private function assert_positive_bounds( float $width, float $height ): void {
		$invalid = ! is_finite( $width )
			|| ! is_finite( $height )
			|| $width <= 0.0
			|| $height <= 0.0
			|| $width > (float) PackLimits::MAX_IMAGE_AXIS
			|| $height > (float) PackLimits::MAX_IMAGE_AXIS
			|| ( $width * $height ) > (float) PackLimits::MAX_IMAGE_PIXELS;
		if ( $invalid ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG viewBox or dimensions exceed allowed pixel bounds.' );
		}
	}

	private function walk_element( \DOMElement $element, \DOMXPath $xpath, int $depth ): void {
		++$this->node_count;
		if ( $depth > self::MAX_DEPTH || $this->node_count > self::MAX_NODES ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG exceeds allowed element depth or node count.' );
		}
		$tag = $element->localName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( ( $depth > 0 && 'svg' === $tag ) || self::SVG_NS !== $element->namespaceURI || ! isset( self::ALLOWED_ATTRIBUTES[ $tag ] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new BrandVerificationException( 'invalid_svg', 'SVG contains a disallowed element or namespace.' );
		}
		$this->assert_allowed_namespaces( $element, $xpath );
		$this->assert_allowed_attributes( $element, self::ALLOWED_ATTRIBUTES[ $tag ] );
		$this->walk_children( $element, $xpath, $depth );
	}

	private function assert_allowed_namespaces( \DOMElement $element, \DOMXPath $xpath ): void {
		$namespaces = $xpath->query( 'namespace::*', $element );
		if ( false === $namespaces ) {
			throw new BrandVerificationException( 'invalid_svg', 'Unable to inspect SVG namespaces.' );
		}
		foreach ( $namespaces as $ns_node ) {
			$uri = (string) $ns_node->nodeValue; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( self::SVG_NS !== $uri && self::XML_NS !== $uri ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG declares a disallowed XML namespace.' );
			}
		}
	}

	/**
	 * @param list<string> $allowed
	 */
	private function assert_allowed_attributes( \DOMElement $element, array $allowed ): void {
		foreach ( $element->attributes as $attr ) {
			if ( ! $attr instanceof \DOMAttr ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG attribute node is invalid.' );
			}
			$attr_ns = $attr->namespaceURI; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( null !== $attr_ns && '' !== $attr_ns ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG namespaced attributes are not allowed.' );
			}
			$name  = $attr->name;
			$value = $attr->value;
			if ( ! in_array( $name, $allowed, true ) || 1 === preg_match( self::UNSAFE_VALUE_REGEX, $value ) ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG contains a disallowed attribute or unsafe value.' );
			}
			if ( ! $this->is_valid_attribute_value( $name, $value ) ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG attribute value failed static profile validation.' );
			}
		}
	}

	private function is_valid_attribute_value( string $name, string $value ): bool {
		$pattern = self::VALUE_PATTERNS[ $name ] ?? null;
		if ( null !== $pattern ) {
			$target = in_array( $name, array( 'd', 'points', 'id' ), true ) ? $value : trim( $value );
			return 1 === preg_match( $pattern, $target );
		}
		return match ( $name ) {
			'fill-opacity' => $this->is_unit_interval( $value ),
			'fill-rule'    => in_array( $value, array( 'evenodd', 'nonzero' ), true ),
			'role'         => 'img' === $value,
			'aria-hidden'  => in_array( $value, array( 'true', 'false' ), true ),
			'aria-label'   => '' !== trim( $value ) && strlen( $value ) <= 64 && ! str_contains( $value, '<' ) && ! str_contains( $value, '>' ),
			default        => false,
		};
	}

	private function is_unit_interval( string $raw ): bool {
		$trimmed = trim( $raw );
		if ( 1 !== preg_match( self::NUMBER_PATTERN, $trimmed ) ) {
			return false;
		}
		$value = (float) $trimmed;
		return is_finite( $value ) && $value >= 0.0 && $value <= 1.0;
	}

	private function walk_children( \DOMElement $element, \DOMXPath $xpath, int $depth ): void {
		foreach ( $element->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( $child instanceof \DOMElement ) {
				$this->walk_element( $child, $xpath, $depth + 1 );
				continue;
			}
			$node_type = $child->nodeType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( XML_COMMENT_NODE === $node_type ) {
				continue;
			}
			if ( XML_TEXT_NODE === $node_type && '' === trim( (string) $child->nodeValue ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				continue;
			}
			throw new BrandVerificationException( 'invalid_svg', 'SVG contains disallowed text, CDATA, entity, or active node.' );
		}
	}
}
