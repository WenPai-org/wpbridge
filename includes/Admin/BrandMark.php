<?php
/**
 * 文派云桥随包圆角品牌标 SVG 安全加载器。
 *
 * @package WPBridge
 */

namespace WPBridge\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BrandMark {

	private static ?string $svg_cache = null;

	/**
	 * 读取并清洗随包分发的文派云桥圆角品牌标 SVG（带按请求缓存）。
	 */
	public static function svg(): string {
		if ( null !== self::$svg_cache ) {
			return self::$svg_cache;
		}

		$path = defined( 'WPBRIDGE_PATH' )
			? WPBRIDGE_PATH . 'assets/icons/wpbridge-rounded.svg'
			: dirname( __DIR__, 2 ) . '/assets/icons/wpbridge-rounded.svg';

		$svg = '';
		if ( is_readable( $path ) ) {
			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local bundled static SVG asset.
			if ( is_string( $raw ) && '' !== $raw ) {
				$cleaned = (string) preg_replace( '/<\?xml[^>]*\?>\s*/i', '', $raw );
				$cleaned = (string) preg_replace( '/<!--.*?-->/s', '', $cleaned );
				$cleaned = trim( $cleaned );
				if ( 0 === strpos( $cleaned, '<svg' ) ) {
					$cleaned = (string) preg_replace(
						'/<svg\b/',
						'<svg class="wpbridge-brand-mark-svg" aria-hidden="true" focusable="false"',
						$cleaned,
						1
					);
					if ( class_exists( '\Wenpai_Admin_UI', false ) && function_exists( 'wp_kses' ) ) {
						$cleaned = (string) \Wenpai_Admin_UI::kses( $cleaned, 'svg' );
					}
					$svg = $cleaned;
				}
			}
		}

		if ( '' === $svg && class_exists( '\Wenpai_Admin_Icons', false ) ) {
			$svg = (string) \Wenpai_Admin_Icons::svg( 'cloud' );
		}

		self::$svg_cache = $svg;
		return self::$svg_cache;
	}
}
