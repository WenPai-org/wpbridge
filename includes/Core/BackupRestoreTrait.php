<?php
/**
 * 备份压缩与原子回滚 Trait
 *
 * @package WPBridge
 */

namespace WPBridge\Core;

// 防止直接访问
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 备份 ZIP 打包与同文件系统原子恢复方法集
 */
trait BackupRestoreTrait {

	/**
	 * 创建 ZIP 文件
	 *
	 * @param string $source_path 源路径
	 * @param string $zip_path    ZIP 路径
	 * @return bool
	 */
	private function create_zip( string $source_path, string $zip_path ): bool {
		if ( ! class_exists( 'ZipArchive' ) ) {
			Logger::error( 'ZipArchive class not available' );
			return false;
		}

		$zip = new \ZipArchive();

		if ( $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) !== true ) {
			return false;
		}

		if ( is_file( $source_path ) ) {
			// 单文件
			$zip->addFile( $source_path, basename( $source_path ) );
		} else {
			// 目录
			$this->add_dir_to_zip( $zip, $source_path, basename( $source_path ) );
		}

		return $zip->close();
	}

	/**
	 * 递归添加目录到 ZIP
	 *
	 * @param \ZipArchive $zip     ZIP 对象
	 * @param string      $dir     目录路径
	 * @param string      $zip_dir ZIP 内目录名
	 */
	private function add_dir_to_zip( \ZipArchive $zip, string $dir, string $zip_dir ): void {
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $files as $file ) {
			$file_path     = $file->getRealPath();
			$relative_path = $zip_dir . '/' . substr( $file_path, strlen( $dir ) + 1 );

			if ( $file->isDir() ) {
				$zip->addEmptyDir( $relative_path );
			} else {
				$zip->addFile( $file_path, $relative_path );
			}
		}
	}

	/**
	 * 回滚到指定备份
	 *
	 * @param string $item_key  项目键
	 * @param string $backup_id 备份 ID
	 * @return bool|\WP_Error
	 */
	public function rollback( string $item_key, string $backup_id ) {
		$item_backups = $this->get_item_backups( $item_key );

		// 查找备份
		$backup = null;
		foreach ( $item_backups as $b ) {
			if ( $b['id'] === $backup_id ) {
				$backup = $b;
				break;
			}
		}

		if ( ! $backup ) {
			return new \WP_Error( 'backup_not_found', __( '备份不存在', 'wpbridge' ) );
		}

		$backup_path = $this->get_backup_dir() . '/' . $backup['filename'];

		if ( ! file_exists( $backup_path ) ) {
			return new \WP_Error( 'backup_file_missing', __( '备份文件不存在', 'wpbridge' ) );
		}

		// 确定目标路径。备份只能替换其原始插件或主题，不能解压到共同父目录。
		if ( strpos( $item_key, 'plugin:' ) === 0 ) {
			$plugin_file = substr( $item_key, 7 );
			$target_path = '.' === dirname( $plugin_file )
				? WP_PLUGIN_DIR . '/' . $plugin_file
				: WP_PLUGIN_DIR . '/' . dirname( $plugin_file );
		} elseif ( strpos( $item_key, 'theme:' ) === 0 ) {
			$theme_slug  = substr( $item_key, 6 );
			$target_path = get_theme_root() . '/' . $theme_slug;
		} else {
			return new \WP_Error( 'invalid_item', __( '无效的项目', 'wpbridge' ) );
		}

		$result = $this->atomic_restore( $backup_path, $target_path );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		Logger::info( "Rollback completed: {$item_key} to v{$backup['version']}" );

		return true;
	}

	/**
	 * Extract into a same-filesystem staging directory, then atomically swap it in.
	 *
	 * @param string $zip_path    Backup archive.
	 * @param string $target_path Plugin file/directory or theme directory.
	 * @return bool|\WP_Error
	 */
	private function atomic_restore( string $zip_path, string $target_path ) {
		$parent = dirname( $target_path );
		if ( ! is_dir( $parent ) ) {
			return new \WP_Error( 'invalid_target', __( '回滚目标目录不存在。', 'wpbridge' ) );
		}

		$suffix       = str_replace( '-', '', wp_generate_uuid4() );
		$staging_dir  = $parent . '/.wpbridge-restore-' . $suffix;
		$previous     = $parent . '/.wpbridge-previous-' . $suffix;
		$expected     = $staging_dir . '/' . basename( $target_path );
		$target_moved = false;

		if ( ! wp_mkdir_p( $staging_dir ) ) {
			return new \WP_Error( 'restore_staging_failed', __( '无法创建回滚暂存目录。', 'wpbridge' ) );
		}

		$result = $this->extract_zip( $zip_path, $staging_dir, basename( $target_path ) );
		if ( is_wp_error( $result ) ) {
			$this->delete_path( $staging_dir );
			return $result;
		}

		if ( ! file_exists( $expected ) ) {
			$this->delete_path( $staging_dir );
			return new \WP_Error( 'invalid_backup_archive', __( '备份文件缺少预期的插件或主题目录。', 'wpbridge' ) );
		}

		if ( file_exists( $target_path ) ) {
			if ( ! $this->atomic_rename( $target_path, $previous ) ) {
				$this->delete_path( $staging_dir );
				return new \WP_Error( 'restore_swap_failed', __( '无法暂存当前版本，回滚未执行。', 'wpbridge' ) );
			}
			$target_moved = true;
		}

		if ( ! $this->atomic_rename( $expected, $target_path ) ) {
			$restored = ! $target_moved || $this->atomic_rename( $previous, $target_path );
			$this->delete_path( $staging_dir );
			if ( ! $restored ) {
				return new \WP_Error( 'restore_recovery_failed', __( '回滚替换失败，且无法恢复原版本。', 'wpbridge' ) );
			}
			return new \WP_Error( 'restore_swap_failed', __( '回滚替换失败，原版本已恢复。', 'wpbridge' ) );
		}

		$this->delete_path( $staging_dir );
		if ( $target_moved ) {
			$this->delete_path( $previous );
		}

		return true;
	}

	/**
	 * Rename within one filesystem. The filter exists to inject deterministic failures in tests.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private function atomic_rename( string $from, string $to ): bool {
		$override = apply_filters( 'wpbridge_atomic_rename', null, $from, $to );
		if ( is_bool( $override ) ) {
			return $override;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-filesystem rename is the atomic primitive required here.
		return @rename( $from, $to );
	}

	/**
	 * 解压 ZIP 文件
	 *
	 * @param string $zip_path     ZIP 路径
	 * @param string $target_dir   暂存目录.
	 * @param string $expected_top 唯一允许的顶层文件或目录名.
	 * @return bool|\WP_Error
	 */
	private function extract_zip( string $zip_path, string $target_dir, string $expected_top ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new \WP_Error( 'no_zip', __( 'ZipArchive 不可用', 'wpbridge' ) );
		}

		$zip = new \ZipArchive();

		if ( $zip->open( $zip_path ) !== true ) {
			return new \WP_Error( 'zip_open_failed', __( '无法打开备份文件', 'wpbridge' ) );
		}

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry      = (string) $zip->getNameIndex( $i );
			$normalized = str_replace( '\\', '/', $entry );
			$segments   = explode( '/', trim( $normalized, '/' ) );
			$unsafe     = '' === $entry
				|| 0 === strpos( $normalized, '/' )
				|| (bool) preg_match( '/^[A-Za-z]:/', $normalized )
				|| in_array( '..', $segments, true )
				|| ( $segments[0] ?? '' ) !== $expected_top;

			$attributes = 0;
			$opsys      = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attributes ) && 3 === $opsys ) {
				$unsafe = $unsafe || ( ( ( $attributes >> 16 ) & 0170000 ) === 0120000 );
			}

			if ( $unsafe ) {
				$zip->close();
				return new \WP_Error(
					'invalid_backup_archive',
					sprintf( /* translators: %s: unsafe archive entry path */ __( '备份文件包含非法路径: %s', 'wpbridge' ), $entry )
				);
			}
		}

		$extracted = $zip->extractTo( $target_dir );
		$zip->close();

		return $extracted ? true : new \WP_Error( 'zip_extract_failed', __( '无法解压备份文件。', 'wpbridge' ) );
	}

	/**
	 * Remove a file or directory created by this restore transaction.
	 *
	 * @param string $path Path.
	 */
	private function delete_path( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			wp_delete_file( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup is limited to transaction-owned directories.
				@rmdir( $item->getPathname() );
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup is limited to a transaction-owned directory.
		@rmdir( $path );
	}
}
