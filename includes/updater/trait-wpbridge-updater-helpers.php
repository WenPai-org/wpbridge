<?php
/**
 * WPBridge 自更新器辅助方法 Trait（字段解析、公钥环、日志、弹窗构建与 Markdown 渲染）
 *
 * @package WPBridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( trait_exists( 'WPBridge_Updater_Helpers_Trait' ) ) {
	return;
}

/**
 * WPBridge 自更新器辅助方法集。
 */
trait WPBridge_Updater_Helpers_Trait {

	/**
	 * 读取 sha256 / checksum_sha256.
	 *
	 * 缺失、null 或空串按没给处理；给了但不是字符串（数组、数字、对象）、格式不对，
	 * 或两个字段都有效但不一致，都算格式错误。无效字段不会被另一个有效字段盖掉.
	 *
	 * @param array $data 响应数据.
	 * @return array{0: string, 1: bool, 2: bool} [有效的小写摘要或空串, 是否有格式错误, 两个有效摘要是否不一致].
	 */
	private static function sha256_fields( array $data ): array {
		$sha256   = '';
		$invalid  = false;
		$mismatch = false;
		foreach ( [ 'sha256', 'checksum_sha256' ] as $field ) {
			if ( ! isset( $data[ $field ] ) ) {
				continue;
			}
			if ( ! is_string( $data[ $field ] ) ) {
				$invalid = true;
				continue;
			}
			$value = strtolower( trim( sanitize_text_field( $data[ $field ] ) ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $value ) ) {
				$invalid = true;
				continue;
			}
			if ( '' !== $sha256 && $sha256 !== $value ) {
				$mismatch = true;
				continue;
			}
			$sha256 = $value;
		}
		return [ $sha256, $invalid, $mismatch ];
	}

	/**
	 * 读取响应里的字符串字段；不是字符串（数组、数字、null）时按没给处理.
	 *
	 * @param array  $data 响应数据.
	 * @param string $key  字段名.
	 * @return string
	 */
	private static function string_field( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : '';
	}

	/**
	 * 记录完整性相关日志.
	 *
	 * 检查更新阶段的日志和警告按插件、版本、事件每天最多一条；下载、安装阶段的
	 * 校验错误传 $dedupe = false，每次都记.
	 *
	 * WP-CLI 和 cron 进程里 Logger 往往还没被加载（后台页面会先加载）。磁盘上的插件
	 * 文件就是当前运行的版本时，这里主动自动加载 Logger 和 Settings；文件切换中途
	 * 不自动加载，避免混入另一个版本的类。仍然拿不到 Logger 时写 error_log 兜底，
	 * 不静默丢弃。Logger 可用但该级别不落库（warning 只在调试模式下记）时不写
	 * 去重 transient，与版本号守卫的日志一致.
	 *
	 * @param string $level   error 或 warning.
	 * @param string $event   事件标识，参与去重.
	 * @param string $message 日志内容.
	 * @param array  $context 上下文，version 参与去重.
	 * @param bool   $dedupe  是否每天去重.
	 */
	private function log_integrity_event( string $level, string $event, string $message, array $context, bool $dedupe = true ): void {
		if ( ! $dedupe && 'error' === $level ) {
			$this->reject_logged = true;
		}
		$ready = $this->integrity_logger_ready();
		if ( $ready && ! \WPBridge\Core\Logger::is_enabled( $level ) ) {
			return;
		}
		if ( $dedupe ) {
			$key = 'wpbridge_updater_integ_' . md5( $this->plugin_file . '|' . (string) ( $context['version'] ?? '' ) . '|' . $event );
			if ( false !== get_transient( $key ) ) {
				return;
			}
			set_transient( $key, 1, DAY_IN_SECONDS );
		}
		if ( ! $ready ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logger 不可用时的兜底，安全相关事件不能静默丢弃.
			error_log( sprintf( '[WPBridge] %s %s: %s %s', $level, $event, $message, (string) wp_json_encode( $context ) ) );
			return;
		}
		if ( 'error' === $level ) {
			\WPBridge\Core\Logger::error( $message, $context );
			return;
		}
		\WPBridge\Core\Logger::warning( $message, $context );
	}

	/**
	 * Logger 和 Settings 是否可用；必要时按上面的条件自动加载.
	 *
	 * @return bool
	 */
	private function integrity_logger_ready(): bool {
		$loaded = class_exists( '\\WPBridge\\Core\\Logger', false ) && class_exists( '\\WPBridge\\Core\\Settings', false );
		if ( ! $loaded ) {
			$plugin_dir = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '';
			if ( '' === $plugin_dir || $this->version !== $this->disk_version( $plugin_dir . '/' . $this->plugin_file ) ) {
				return false;
			}
			$loaded = class_exists( '\\WPBridge\\Core\\Logger' ) && class_exists( '\\WPBridge\\Core\\Settings' );
		}
		return $loaded && method_exists( '\\WPBridge\\Core\\Logger', 'is_enabled' );
	}

	/**
	 * 是否处于严格模式：只要定义了 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS 就是.
	 *
	 * @return bool
	 */
	private function strict_mode(): bool {
		return defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' );
	}

	/**
	 * 自更新专用公钥（严格模式），来自 wp-config.php 的 WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS.
	 *
	 * 插件不自带默认公钥。只返回格式有效的公钥；常量不是数组、为空或没有一个
	 * 有效公钥时返回空数组，严格模式下这会让自更新 fail closed.
	 *
	 * @return array
	 */
	private function self_update_public_keys(): array {
		if ( ! defined( 'WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS' ) || ! is_array( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS ) || ! class_exists( '\\WPBridge\\Security\\PackageIntegrityVerifier' ) ) {
			return [];
		}
		return \WPBridge\Security\PackageIntegrityVerifier::trusted_keys( WPBRIDGE_SELF_UPDATE_PUBLIC_KEYS );
	}

	/**
	 * Shared artifact trust roots configured by deployment, indexed by key id.
	 *
	 * 来自 wp-config.php 的 WPBRIDGE_ARTIFACT_PUBLIC_KEYS，主要给商业源和
	 * Hub-Spoke 用。自更新只在响应带签名时用它验证，不据此强制要求签名.
	 *
	 * @return array
	 */
	private function artifact_public_keys(): array {
		if ( ! defined( 'WPBRIDGE_ARTIFACT_PUBLIC_KEYS' ) || ! is_array( WPBRIDGE_ARTIFACT_PUBLIC_KEYS ) ) {
			return [];
		}
		return WPBRIDGE_ARTIFACT_PUBLIC_KEYS;
	}

	/**
	 * 从云桥 API 响应构建插件详情对象。
	 *
	 * @param array $response 解码后的 API 响应.
	 * @return stdClass
	 */
	private function build_remote_plugin_info( array $response ): stdClass {
		$info                = new stdClass();
		$info->name          = $response['name'];
		$info->slug          = $response['slug'] ?? $this->slug;
		$info->version       = $response['version'] ?? '';
		$info->author        = $response['author'] ?? '';
		$info->homepage      = $response['homepage'] ?? '';
		$info->download_link = $response['download_link'] ?? '';
		$info->requires      = $response['requires'] ?? '';
		$info->tested        = $response['tested'] ?? '';
		$info->requires_php  = $response['requires_php'] ?? '';
		$info->last_updated  = $response['last_updated'] ?? '';
		$info->icons         = $response['icons'] ?? [];
		$info->banners       = $response['banners'] ?? [];
		$info->sections      = array_map( [ $this, 'markdown_to_html' ], $response['sections'] ?? [] );
		$info->external      = true;

		return $info;
	}

	/**
	 * 从本地插件头构建兜底详情对象。
	 *
	 * @param string $plugin_path  插件主文件绝对路径.
	 * @param string $disk_version 磁盘上插件头的版本号.
	 * @return stdClass
	 */
	private function build_local_plugin_info( string $plugin_path, string $disk_version ): stdClass {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( $plugin_path );

		$info               = new stdClass();
		$info->name         = $plugin_data['Name'] ?? $this->slug;
		$info->slug         = $this->slug;
		$info->version      = '' !== $disk_version ? $disk_version : $this->version;
		$info->author       = $plugin_data['AuthorName'] ?? '';
		$info->homepage     = $plugin_data['PluginURI'] ?? '';
		$info->requires     = $plugin_data['RequiresWP'] ?? '';
		$info->requires_php = $plugin_data['RequiresPHP'] ?? '';
		$info->sections     = [
			'description' => $plugin_data['Description'] ?? '',
		];
		$info->external     = true;

		return $info;
	}

	/**
	 * 将 Markdown 文本转换为 HTML。
	 *
	 * 仅处理 API 返回的 changelog 中常见的 Markdown 子集：
	 * 标题、列表、加粗、斜体、行内代码、链接。
	 *
	 * @param string $text Markdown 文本.
	 * @return string HTML。
	 */
	private function markdown_to_html( string $text ): string {
		if ( empty( $text ) ) {
			return '';
		}

		if ( 0 === strpos( trim( $text ), '<' ) ) {
			return wp_kses_post( $text );
		}

		// 截断 feicode-ai 自动追加的 AI 摘要（以 HTML 注释标记为界）.
		$text = preg_replace( '/---\s*\n\s*<!--\s*feicode-ai.*$/s', '', $text );

		// 去掉 Checksums 表格（不适合在 WordPress 弹窗展示）.
		$text = preg_replace( '/^###?\s+Checksums\s*\n+(\|.*\n)+/mi', '', $text );

		// 去掉 CI 自动生成的冗余标题行（WordPress 弹窗已显示插件名和版本）.
		$text = preg_replace( '/^##\s+\S+\s+v[\d.]+\s*\n+/m', '', $text );
		$text = preg_replace( '/^###?\s+What\'s Changed\s*\n+/mi', '', $text );

		$lines = explode( "\n", $text );
		$html  = '';
		$in_ul = false;

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );

			if ( '' === $trimmed ) {
				if ( $in_ul ) {
					$html .= "</ul>\n";
					$in_ul = false;
				}
				continue;
			}

			// 标题 h2-h4.
			if ( preg_match( '/^(#{2,4})\s+(.+)$/', $trimmed, $m ) ) {
				if ( $in_ul ) {
					$html .= "</ul>\n";
					$in_ul = false;
				}
				$level = strlen( $m[1] );
				$html .= sprintf( "<h%d>%s</h%d>\n", $level, esc_html( $m[2] ), $level );
				continue;
			}

			// 无序列表.
			if ( preg_match( '/^[-*]\s+(.+)$/', $trimmed, $m ) ) {
				if ( ! $in_ul ) {
					$html .= "<ul>\n";
					$in_ul = true;
				}
				$html .= '<li>' . $this->inline_markdown( $m[1] ) . "</li>\n";
				continue;
			}

			// 普通段落.
			if ( $in_ul ) {
				$html .= "</ul>\n";
				$in_ul = false;
			}
			$html .= '<p>' . $this->inline_markdown( $trimmed ) . "</p>\n";
		}

		if ( $in_ul ) {
			$html .= "</ul>\n";
		}

		return wp_kses_post( $html );
	}

	/**
	 * 处理行内 Markdown：加粗、斜体、行内代码、链接。
	 *
	 * @param string $text 待处理的 Markdown 文本.
	 * @return string 转换后的 HTML.
	 */
	private function inline_markdown( string $text ): string {
		$text = esc_html( $text );
		$text = preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text );
		$text = preg_replace( '/\*(.+?)\*/', '<em>$1</em>', $text );
		$text = preg_replace( '/`(.+?)`/', '<code>$1</code>', $text );
		$text = preg_replace( '/\[([^\]]+)\]\(([^)]+)\)/', '<a href="$2">$1</a>', $text );

		return wp_kses_post( $text );
	}
}
