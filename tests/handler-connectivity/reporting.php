<?php
/**
 * CLI output and summary reporting helpers for HandlerConnectivityTest.
 *
 * @package WPBridge
 */

trait HandlerConnectivityReportingTrait {
	/**
	 * 打印测试结果
	 */
	private function print_test_result( array $result ): void {
		$status_icons = [
			'pass'    => '✅',
			'partial' => '⚠️',
			'fail'    => '❌',
			'error'   => '💥',
			'skipped' => '⏭️',
		];

		$icon = $status_icons[ $result['status'] ] ?? '❓';
		echo "│  {$icon} 结果: {$result['status']}\n";
	}

	/**
	 * 打印头部
	 */
	private function print_header(): void {
		echo "\n";
		echo "╔═══════════════════════════════════════════════════════════╗\n";
		echo "║       WPBridge Handler 连通性测试                         ║\n";
		echo "║       测试各更新源 Handler 的云桥转接能力                  ║\n";
		echo "╚═══════════════════════════════════════════════════════════╝\n";
		echo "\n";
		echo "测试时间: " . date( 'Y-m-d H:i:s' ) . "\n";
		echo "Handler 数量: " . count( $this->test_cases ) . "\n";
	}

	/**
	 * 打印汇总
	 */
	private function print_summary(): void {
		echo "\n";
		echo "╔═══════════════════════════════════════════════════════════╗\n";
		echo "║                      测试汇总                             ║\n";
		echo "╚═══════════════════════════════════════════════════════════╝\n";
		echo "\n";

		$stats = [
			'pass'    => 0,
			'partial' => 0,
			'fail'    => 0,
			'error'   => 0,
			'skipped' => 0,
		];

		echo "┌────────────────────┬──────────┬────────┬──────────┬──────────┐\n";
		echo "│ Handler            │ 状态     │ 连接   │ 更新检查 │ 信息获取 │\n";
		echo "├────────────────────┼──────────┼────────┼──────────┼──────────┤\n";

		foreach ( $this->results as $key => $result ) {
			$stats[ $result['status'] ]++;

			$name   = str_pad( mb_substr( $result['name'], 0, 18 ), 18 );
			$status = $this->format_status( $result['status'] );

			if ( $result['status'] === 'skipped' ) {
				$conn  = '  -   ';
				$check = '   -    ';
				$info  = '   -    ';
			} else {
				$conn  = ( $result['connection'] ?? false ) ? '  ✅  ' : '  ❌  ';
				$check = ( $result['check_update'] ?? false ) ? '   ✅   ' : '   ❌   ';
				$info  = ( $result['get_info'] ?? false ) ? '   ✅   ' : '   ❌   ';
			}

			echo "│ {$name} │ {$status} │{$conn}│{$check}│{$info}│\n";
		}

		echo "└────────────────────┴──────────┴────────┴──────────┴──────────┘\n";

		echo "\n统计:\n";
		echo "  ✅ 通过: {$stats['pass']}\n";
		echo "  ⚠️  部分: {$stats['partial']}\n";
		echo "  ❌ 失败: {$stats['fail']}\n";
		echo "  💥 错误: {$stats['error']}\n";
		echo "  ⏭️  跳过: {$stats['skipped']}\n";

		$total    = array_sum( $stats );
		$executed = $total - $stats['skipped'];
		$success  = $stats['pass'] + $stats['partial'];

		if ( $executed > 0 ) {
			$rate = round( ( $success / $executed ) * 100, 1 );
			echo "\n执行率: {$executed}/{$total} ({$rate}% 成功)\n";
		}

		// 云桥转接能力评估
		echo "\n";
		echo "╔═══════════════════════════════════════════════════════════╗\n";
		echo "║                   云桥转接能力评估                        ║\n";
		echo "╚═══════════════════════════════════════════════════════════╝\n";

		if ( $stats['pass'] > 0 ) {
			echo "\n✅ 以下 Handler 已验证可正常转接到云桥:\n";
			foreach ( $this->results as $result ) {
				if ( $result['status'] === 'pass' ) {
					echo "   • {$result['name']} ({$result['handler']})\n";
				}
			}
		}

		if ( $stats['skipped'] > 0 ) {
			echo "\n⏭️  以下 Handler 需要配置后测试:\n";
			foreach ( $this->results as $result ) {
				if ( $result['status'] === 'skipped' ) {
					echo "   • {$result['name']}: {$result['reason']}\n";
				}
			}
		}

		echo "\n";
	}

	/**
	 * 格式化状态
	 */
	private function format_status( string $status ): string {
		$map = [
			'pass'    => ' ✅通过 ',
			'partial' => ' ⚠️部分 ',
			'fail'    => ' ❌失败 ',
			'error'   => ' 💥错误 ',
			'skipped' => ' ⏭️跳过 ',
		];

		return $map[ $status ] ?? ' ❓未知 ';
	}
}
