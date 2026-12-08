<?php

namespace Media_Usage_Finder;

defined( 'ABSPATH' ) || exit;

final class Usage_Matcher {
	private int $id;
	private int $attachment_parent;
	private string $mime_type;
	private array $urls = array();
	private array $upload_alias = array();

	private const BLOCK_IDS = array(
		'core/image' => 'id',
		'core/gallery' => 'ids',
		'core/cover' => 'id',
		'core/media-text' => 'mediaId',
		'core/audio' => 'id',
		'core/video' => 'id',
		'core/file' => 'id',
	);

	private const BLOCK_URLS = array(
		'core/image' => array( 'url', 'href' ),
		'core/cover' => array( 'url' ),
		'core/media-text' => array( 'mediaUrl' ),
		'core/audio' => array( 'src' ),
		'core/video' => array( 'src', 'poster' ),
		'core/file' => array( 'href' ),
		'core/embed' => array( 'url' ),
	);

	private const HTML_URLS = array(
		'A' => array( 'href' ),
		'IMG' => array( 'src' ),
		'VIDEO' => array( 'src', 'poster' ),
		'AUDIO' => array( 'src' ),
		'SOURCE' => array( 'src' ),
		'TRACK' => array( 'src' ),
		'IFRAME' => array( 'src' ),
		'EMBED' => array( 'src' ),
		'OBJECT' => array( 'data' ),
	);

	public function __construct( int $id ) {
		$this->id = $id;
		$attachment = get_post( $id );
		$this->attachment_parent = (int) $attachment->post_parent;
		$this->mime_type = (string) $attachment->post_mime_type;
		$file = wp_get_attachment_url( $id );
		$metadata = wp_get_attachment_metadata( $id );
		if ( $file ) {
			$this->set_upload_alias();
			$this->add_url( $file );
			$this->add_url( wp_get_original_image_url( $id ) );
			$directory = strrpos( strtok( $file, '?#' ), '/' );
			foreach ( $metadata['sizes'] ?? array() as $name => $size ) {
				if ( empty( $size['file'] ) ) {
					continue;
				}
				$image = wp_get_attachment_image_src( $id, $name );
				if ( $image ) {
					$this->add_url( $image[0] );
				}
				// Size metadata can outlive a registered thumbnail size.
				if ( false !== $directory ) {
					$this->add_url( substr( $file, 0, $directory + 1 ) . rawurlencode( $size['file'] ) );
				}
			}
		}

		$this->add_url( get_attachment_link( $id ) );
		$this->add_url( add_query_arg( 'attachment_id', $id, home_url( '/' ) ) );
	}

	private function set_upload_alias(): void {
		if ( ! is_multisite() || is_subdomain_install() || is_main_site() ) {
			return;
		}

		// A subdirectory site's default uploads are also served from the network root.
		$path = 'wp-content/uploads/sites/' . get_current_blog_id();
		$source = $this->url_identity( get_site_url( null, $path ) );
		$root = $this->url_identity( get_site_url( get_main_site_id(), $path ) );
		$uploads = $this->url_identity( wp_get_upload_dir()['baseurl'] );
		if ( $source && $root && $uploads && $source['key'] === $uploads['key'] && $root['key'] !== $source['key'] ) {
			$this->upload_alias = array( $source['key'] . '/', $root['key'] . '/' );
		}
	}

	private function add_url( $url ): void {
		$identity = is_string( $url ) ? $this->url_identity( $url ) : array();
		if ( $identity ) {
			$this->urls[ $identity['key'] ][] = $identity['query'];
			if ( $this->upload_alias && 0 === strpos( $identity['key'], $this->upload_alias[0] ) ) {
				$alias = $this->upload_alias[1] . substr( $identity['key'], strlen( $this->upload_alias[0] ) );
				$this->urls[ $alias ][] = $identity['query'];
			}
		}
	}

	public function matches_post( \WP_Post $post, bool $local ): bool {
		if ( $local && $this->id === (int) get_post_thumbnail_id( $post ) ) {
			return true;
		}

		$seen = array();
		return $this->matches_content( $post->post_content, $post, $local, $seen );
	}

	private function matches_content( string $content, \WP_Post $post, bool $local, array &$seen ): bool {
		return '' !== $content && (
			$this->matches_blocks( parse_blocks( $content ), $post, $local, $seen ) ||
			$this->matches_html( $content, $post, $local ) ||
			$this->matches_shortcodes( $content, $post, $local )
		);
	}

	private function matches_blocks( array $blocks, \WP_Post $post, bool $local, array &$seen ): bool {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'];
			$attrs = $block['attrs'];

			if ( $local && isset( self::BLOCK_IDS[ $name ] ) && $this->contains_id( $attrs[ self::BLOCK_IDS[ $name ] ] ?? array() ) ) {
				return true;
			}

			foreach ( self::BLOCK_URLS[ $name ] ?? array() as $attribute ) {
				if ( $this->matches_url( $attrs[ $attribute ] ?? null, $post ) ) {
					return true;
				}
			}

			if ( 'core/block' === $name && ! empty( $attrs['ref'] ) && is_numeric( $attrs['ref'] ) ) {
				$ref = (int) $attrs['ref'];
				if ( ! isset( $seen[ $ref ] ) ) {
					$seen[ $ref ] = true;
					$reusable = get_post( $ref );
					if ( $reusable && 'wp_block' === $reusable->post_type && 'publish' === $reusable->post_status &&
						$this->matches_content( $reusable->post_content, $post, $local, $seen ) ) {
						return true;
					}
				}
			}

			if ( $block['innerBlocks'] && $this->matches_blocks( $block['innerBlocks'], $post, $local, $seen ) ) {
				return true;
			}
		}

		return false;
	}

	private function matches_html( string $content, \WP_Post $post, bool $local ): bool {
		$html = new \WP_HTML_Tag_Processor( $content );
		while ( $html->next_tag() ) {
			$tag = $html->get_tag();
			foreach ( self::HTML_URLS[ $tag ] ?? array() as $attribute ) {
				if ( $this->matches_url( $html->get_attribute( $attribute ), $post ) ) {
					return true;
				}
			}

			$style = $html->get_attribute( 'style' );
			if ( is_string( $style ) && $this->matches_inline_style( $style, $post ) ) {
				return true;
			}

			if ( 'IMG' === $tag || 'SOURCE' === $tag ) {
				$srcset = $html->get_attribute( 'srcset' );
				if ( is_string( $srcset ) ) {
					// A URL may contain commas. Read the URL first, then its descriptor.
					preg_match_all( '/(?:^|,)[\x20\t\n\r\f]*([^\x20\t\n\r\f]+?)(?=,\s|\s|$)(?:\s+[^,]*)?/', $srcset, $candidates );
					foreach ( $candidates[1] as $url ) {
						if ( $this->matches_url( rtrim( $url, ',' ), $post ) ) {
							return true;
						}
					}
				}
			}

			if ( $local && ( 'IMG' === $tag || 'A' === $tag ) ) {
				$class = $html->get_attribute( 'class' );
				$reference = ( 'IMG' === $tag ? 'wp-image-' : 'wp-att-' ) . $this->id;
				if ( is_string( $class ) && in_array( $reference, preg_split( '/[\x20\t\n\r\f]+/', $class ), true ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function matches_inline_style( string $style, \WP_Post $post ): bool {
		if ( false === stripos( $style, 'url(' ) ) {
			return false;
		}

		// Skip CSS comments and quoted text outside of url() functions.
		$pattern = <<<'REGEX'
~
	/\* .*? (?: \*/ | \z ) (*SKIP)(*F)
	| "(?: \\. | [^"\\] )*" (*SKIP)(*F)
	| '(?: \\. | [^'\\] )*' (*SKIP)(*F)
	| (?<![\w-]) url\( \s*
		(?|
			"((?: \\. | [^"\\] )*)"
			| '((?: \\. | [^'\\] )*)'
			| ((?: \\. | [^\s"'()\\] )+)
		)
	\s* \)
~isx
REGEX;
		preg_match_all( $pattern, $style, $matches );
		foreach ( $matches[1] ?? array() as $url ) {
			if ( $this->matches_url( preg_replace( '~\\\\([^a-f0-9\r\n\f])~i', '$1', $url ), $post ) ) {
				return true;
			}
		}

		return false;
	}

	private function matches_shortcodes( string $content, \WP_Post $post, bool $local ): bool {
		if ( false === strpos( $content, '[' ) ) {
			return false;
		}

		$shortcodes = array( 'gallery', 'playlist', 'caption', 'wp_caption', 'audio', 'video' );
		preg_match_all( '/' . get_shortcode_regex( $shortcodes ) . '/s', $content, $matches, PREG_SET_ORDER );
		foreach ( $matches as $shortcode ) {
			if ( '[' === $shortcode[1] && ']' === $shortcode[6] ) {
				continue;
			}

			$tag = $shortcode[2];
			$attrs = shortcode_parse_atts( $shortcode[3] );
			if ( ! is_array( $attrs ) ) {
				$attrs = array();
			}

			if ( 'audio' === $tag || 'video' === $tag ) {
				$extensions = 'audio' === $tag ? wp_get_audio_extensions() : wp_get_video_extensions();
				foreach ( array_merge( array( 'src', 'poster' ), $extensions ) as $attribute ) {
					if ( $this->matches_url( $attrs[ $attribute ] ?? null, $post ) ) {
						return true;
					}
				}
			}

			if ( ! $local ) {
				continue;
			}

			if ( 'caption' === $tag || 'wp_caption' === $tag ) {
				if ( 'attachment_' . $this->id === ( $attrs['id'] ?? '' ) ) {
					return true;
				}
			} elseif ( 'gallery' === $tag || 'playlist' === $tag ) {
				$ids = ! empty( $attrs['ids'] ) ? $attrs['ids'] : ( $attrs['include'] ?? '' );
				if ( '' !== $ids ) {
					if ( $this->contains_id( $ids ) ) {
						return true;
					}
					continue;
				}

				$media_type = 'gallery' === $tag ? 'image' : ( $attrs['type'] ?? 'audio' );
				$parent = (int) ( $attrs['id'] ?? $post->ID );
				if ( $parent > 0 && $parent === $this->attachment_parent &&
					strpos( $this->mime_type, $media_type . '/' ) === 0 &&
					! $this->contains_id( $attrs['exclude'] ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function contains_id( $ids ): bool {
		if ( is_int( $ids ) ) {
			return $this->id === $ids;
		}
		if ( is_string( $ids ) ) {
			$ids = preg_split( '/[\s,]+/', $ids, -1, PREG_SPLIT_NO_EMPTY );
		}
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) && $this->id === (int) $id ) {
				return true;
			}
		}
		return false;
	}

	private function matches_url( $url, \WP_Post $post ): bool {
		if ( ! is_string( $url ) || '' === trim( $url ) || '#' === ltrim( $url )[0] ) {
			return false;
		}

		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( 0 === strpos( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( '/' === $url[0] ) {
			$url = \WP_Http::make_absolute_url( $url, home_url( '/' ) );
		} elseif ( ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $url ) ) {
			$url = \WP_Http::make_absolute_url( $url, get_permalink( $post ) ?: home_url( '/' ) );
		}

		$identity = $this->url_identity( $url );
		if ( ! $identity ) {
			return false;
		}

		foreach ( $this->urls[ $identity['key'] ] ?? array() as $query ) {
			if ( $this->query_matches( $query, $identity['query'] ) ) {
				return true;
			}
		}

		return false;
	}

	private function query_matches( array $required, array $actual ): bool {
		foreach ( $required as $key => $value ) {
			if ( ! isset( $actual[ $key ] ) || $value !== $actual[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	private function url_identity( string $url ): array {
		$parts = wp_parse_url( $url );
		$scheme = strtolower( $parts['scheme'] ?? '' );
		if ( ! in_array( $scheme, array( 'https', 'http' ), true ) || empty( $parts['host'] ) ) {
			return array();
		}

		$port = $parts['port'] ?? 0;
		$host = strtolower( $parts['host'] );
		if ( $port && ( 'https' === $scheme ? 443 : 80 ) !== $port ) {
			$host .= ':' . $port;
		}

		parse_str( $parts['query'] ?? '', $query );
		return array(
			'key' => $host . rtrim( rawurldecode( $parts['path'] ?? '/' ), '/' ),
			'query' => $query,
		);
	}
}
