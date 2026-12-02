<?php

declare(strict_types=1);

namespace WpmlContentMcp;

final class StructureGuard {
	/** @return array<string,mixed> */
	public function snapshot( string $content ): array {
		return array(
			'blocks' => $this->blocks( parse_blocks( $content ) ),
			'shortcodes' => $this->shortcodes( $content ),
			'html' => $this->html( $content ),
			'urls' => $this->matches( '#https?://[^\s"\'<>\]]+#u', $content ),
			'placeholders' => $this->matches( '/\{\{[^{}]+\}\}|%(?:\d+\$)?[sd]|:[a-zA-Z][a-zA-Z0-9_]*/u', $content ),
		);
	}

	/** @return string[] */
	public function compare( string $source, string $candidate ): array {
		$before = $this->snapshot( $source );
		$after = $this->snapshot( $candidate );
		$warnings = array();
		foreach ( $before as $kind => $value ) {
			if ( $value !== $after[ $kind ] ) {
				/* translators: %s: protected structure kind, such as blocks or URLs. */
				$warnings[] = sprintf( __( 'Protected %s structure changed.', 'wpml-content-mcp' ), $kind );
			}
		}
		return $warnings;
	}

	/** @param array<int,array<string,mixed>> $blocks @return array<int,array<string,mixed>> */
	private function blocks( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				continue;
			}
			$protected = array();
			foreach ( (array) $block['attrs'] as $key => $value ) {
				if ( preg_match( '/(?:id|url|href|src|class|style|media|ref)/i', (string) $key ) ) {
					$protected[ $key ] = $value;
				}
			}
			ksort( $protected );
			$keys = array_keys( (array) $block['attrs'] );
			sort( $keys );
			$out[] = array( 'name' => $block['blockName'], 'attr_keys' => $keys, 'protected' => $protected, 'inner_blocks' => $this->blocks( (array) $block['innerBlocks'] ) );
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
	private function shortcodes( string $content ): array {
		$tags = array_keys( $GLOBALS['shortcode_tags'] ?? array() );
		if ( ! $tags ) {
			return array();
		}
		preg_match_all( '/' . get_shortcode_regex( $tags ) . '/s', $content, $matches, PREG_SET_ORDER );
		$out = array();
		foreach ( $matches as $match ) {
			$attributes = shortcode_parse_atts( $match[3] ) ?: array();
			$protected = array();
			foreach ( $attributes as $key => $value ) {
				if ( is_string( $key ) && preg_match( '/(?:id|url|href|src|class|style|sku|product)/i', $key ) ) {
					$protected[ $key ] = $value;
				}
			}
			ksort( $protected );
			$keys = array_keys( $attributes );
			sort( $keys );
			$out[] = array( 'tag' => $match[2], 'closing' => '' !== $match[4], 'attr_keys' => $keys, 'protected' => $protected );
		}
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
	private function html( string $content ): array {
		if ( ! class_exists( '\\WP_HTML_Tag_Processor' ) ) {
			return array();
		}
		$processor = new \WP_HTML_Tag_Processor( $content );
		$out = array();
		while ( $processor->next_tag() ) {
			$protected = array();
			foreach ( array( 'id', 'class', 'href', 'src', 'style' ) as $attribute ) {
				$value = $processor->get_attribute( $attribute );
				if ( null !== $value ) {
					$protected[ $attribute ] = $value;
				}
			}
			$out[] = array( 'tag' => $processor->get_tag(), 'protected' => $protected );
		}
		return $out;
	}

	/** @return string[] */
	private function matches( string $pattern, string $content ): array {
		preg_match_all( $pattern, $content, $matches );
		return array_values( $matches[0] ?? array() );
	}
}
