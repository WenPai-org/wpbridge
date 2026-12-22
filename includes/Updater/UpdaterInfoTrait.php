<?php
/**
 * WPBridge 插件详情弹窗、版本守卫与更新日志渲染 Trait.
 *
 * @package WPBridge\Updater
 */

namespace WPBridge\Updater;

use stdClass;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 插件详情弹窗、磁盘版本读取、API 请求与 Markdown 渲染.
 */
trait UpdaterInfoTrait {

	/**
	 * 插件详情弹窗数据。
	 *
	 * 当用户在 WP 后台点击"查看详情"时触发。
	 *
	 * @param false|object|array $result 当前结果.
	 * @param string             $action API 动作.
	 * @param object             $args   请求参数.
	 * @return false|object 插件信息或 false。
	 */
	public function plugin_info( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( ! isset( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}

		// 与 check_update() 相同的版本号守卫：插件文件已被替换或插件头损坏时，
		// 内存中的更新器不得再发网络请求，直接走下面的本地兜底.
		$plugin_path  = WP_PLUGIN_DIR . '/' . $this->plugin_file;
		$disk_version = $this->disk_version( $plugin_path );
		$response     = null;
		if ( '' !== $disk_version && $disk_version === $this->version ) {
			$response = $this->api_request( "plugins/{$this->slug}/info" );
		} else {
			$this->log_version_guard_skip( $disk_version, 'plugin_info' );
		}

		if ( is_array( $response ) && ! isset( $response['error'] ) && ! empty( $response['name'] ) ) {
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

		// API 不可用、版本号守卫拦截或插件未注册时，用本地插件头信息兜底.
		if ( ! file_exists( $plugin_path ) ) {
			return $result;
		}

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
	 * 读取磁盘上插件主文件头部的版本号.
	 *
	 * 只解析文件头，不翻译、不加标记，也不加载任何类.
	 *
	 * @param string $plugin_path 插件主文件绝对路径.
	 * @return string 版本号；文件不存在或版本号为空时返回空字符串.
	 */
	private function disk_version( string $plugin_path ): string {
		if ( ! file_exists( $plugin_path ) ) {
			return '';
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugin_data = get_plugin_data( $plugin_path, false, false );
		return sanitize_text_field( (string) ( $plugin_data['Version'] ?? '' ) );
	}

	/**
	 * 版本号守卫跳过网络请求时记一条 debug 日志，同一对版本号每天最多一条.
	 *
	 * 只使用本次请求里已经加载的 Logger 和 Settings（class_exists 第二个参数为
	 * false，不触发自动加载），避免在插件文件切换期间从磁盘加载另一个版本的类：
	 * Logger 在 $settings 为空时会 new Settings()，所以两个类都要先确认已加载.
	 * 调试日志关闭时直接返回，不写去重 transient，这样当天打开调试模式后
	 * 第一次跳过就能记下日志.
	 *
	 * 读版本的来源有意不同：check_update() 用 WordPress 传入的 $plugin_data
	 * （get_plugins 缓存），plugin_info() 和 Site Health 直接读磁盘文件头，
	 * 缓存过期前两者可能短暂不一致.
	 *
	 * @param string $disk_version 磁盘上插件头的版本号（可能为空）.
	 * @param string $context      触发位置：check_update 或 plugin_info.
	 */
	private function log_version_guard_skip( string $disk_version, string $context ): void {
		if ( ! class_exists( '\\WPBridge\\Core\\Logger', false ) || ! class_exists( '\\WPBridge\\Core\\Settings', false ) ) {
			return;
		}
		if ( ! method_exists( '\\WPBridge\\Core\\Logger', 'is_enabled' ) || ! \WPBridge\Core\Logger::is_enabled( 'debug' ) ) {
			return;
		}

		$key = 'wpbridge_updater_vguard_' . md5( $this->plugin_file . '|' . $disk_version . '|' . $this->version );
		if ( false !== get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );

		\WPBridge\Core\Logger::debug(
			'自更新器版本号不一致，已跳过云桥自身的更新请求',
			[
				'plugin'         => $this->plugin_file,
				'header_version' => '' === $disk_version ? '(empty)' : $disk_version,
				'loaded_version' => $this->version,
				'context'        => $context,
			]
		);
	}

	/**
	 * 向云桥 API 发送请求。
	 *
	 * @param string     $endpoint API 端点（不含 /api/v1/ 前缀）.
	 * @param array|null $body     POST 请求体（null 则用 GET）.
	 * @return array|\WP_Error 解码后的响应或错误。
	 */
	private function api_request( string $endpoint, ?array $body = null ) {
		if ( ! class_exists( '\\WPBridge\\Security\\SafeHttpClient' ) ) {
			return new WP_Error(
				'wpbridge_http_client_unavailable',
				'WPBridge HTTP client is unavailable during the plugin file transition.'
			);
		}

		$url = self::API_URL . '/' . ltrim( $endpoint, '/' );

		$args = [
			'timeout' => 10,
			'headers' => [
				'Accept' => 'application/json',
			],
		];

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			$args['method']                  = 'POST';
			$response                        = \WPBridge\Security\SafeHttpClient::request( $url, $args );
		} else {
			$args['method'] = 'GET';
			$response       = \WPBridge\Security\SafeHttpClient::request( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'wenpai_bridge_error',
				sprintf( 'WenPai Bridge API returned %d', $code )
			);
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error(
				'wenpai_bridge_parse_error',
				'Invalid JSON response from WenPai Bridge'
			);
		}

		return $data;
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
