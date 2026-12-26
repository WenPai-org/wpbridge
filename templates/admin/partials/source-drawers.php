<?php
/**
 * 商业商城按需展开抽屉模板（100% wenpai-admin-ui 标准水平行 + card_foot 风格）
 *
 * @package WPBridge
 * @since 1.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @var array<int, array<string, mixed>> $wpbridge_mall_panels */
/** @var array<string, mixed> $wpbridge_vendors */
/** @var array<string, mixed> $wpbridge_mall_presets */

foreach ( $wpbridge_mall_panels as $wpbridge_mp ) :
	$wpbridge_eid = 'wpbridge-preset-email-' . sanitize_html_class( $wpbridge_mp['pid'] );
	$wpbridge_kid = 'wpbridge-preset-key-' . sanitize_html_class( $wpbridge_mp['pid'] );
	?>
	<div id="<?php echo esc_attr( $wpbridge_mp['id'] ); ?>" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => sprintf( /* translators: %s: mall name */ __( '连接 %s', 'wpbridge' ), $wpbridge_mp['name'] ),
				'icon'  => 'server',
				'tip'   => __( '输入购买订单对应的邮箱与授权密钥，凭据将使用站点密钥本地加密保存。', 'wpbridge' ),
			]
		);
		?>
		<form data-wpbridge-form="activate-preset">
			<input type="hidden" name="preset_id" value="<?php echo esc_attr( $wpbridge_mp['pid'] ); ?>" />
			<?php
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '购买邮箱', 'wpbridge' ),
					'title_id'     => $wpbridge_eid . '-lbl',
					'control_html' => '<input type="email" id="' . esc_attr( $wpbridge_eid ) . '" name="email" value="' . esc_attr( $wpbridge_mp['email'] ) . '" placeholder="' . esc_attr__( '输入购买时使用的邮箱', 'wpbridge' ) . '" aria-labelledby="' . esc_attr( $wpbridge_eid . '-lbl' ) . '" required />',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '授权密钥', 'wpbridge' ),
					'title_id'     => $wpbridge_kid . '-lbl',
					'desc'         => $wpbridge_mp['connected'] ? __( '留空表示不修改已保存的密钥。', 'wpbridge' ) : '',
					'control_html' => '<input type="password" id="' . esc_attr( $wpbridge_kid ) . '" name="license_key" placeholder="' . esc_attr__( '输入商城后台获取的授权密钥', 'wpbridge' ) . '" autocomplete="new-password" data-wenpai-secret="1" aria-labelledby="' . esc_attr( $wpbridge_kid . '-lbl' ) . '" ' . ( $wpbridge_mp['connected'] ? '' : 'required' ) . ' />',
				]
			);

			$wpbridge_mp_actions = [
				[
					'label'   => __( '收起', 'wpbridge' ),
					'variant' => 'ghost',
					'attrs'   => [ 'data-wpbridge-toggle-panel' => $wpbridge_mp['id'] ],
				],
			];
			if ( $wpbridge_mp['connected'] ) {
				$wpbridge_mp_actions[] = [
					'label'   => __( '断开连接', 'wpbridge' ),
					'variant' => 'danger',
					'attrs'   => [
						'data-wpbridge-action'       => 'deactivate-preset',
						'data-wpbridge-preset-id'    => $wpbridge_mp['pid'],
						'data-wenpai-confirm'        => __( '确定断开该商城授权连接吗？已保存的授权凭据将被清除。', 'wpbridge' ),
						'data-wenpai-confirm-title'  => __( '断开商业商城连接', 'wpbridge' ),
						'data-wenpai-confirm-ok'     => __( '确认断开', 'wpbridge' ),
						'data-wenpai-confirm-danger' => '1',
					],
				];
				$wpbridge_mp_actions[] = [
					'label'   => __( '测试连接', 'wpbridge' ),
					'variant' => 'secondary',
					'attrs'   => [
						'data-wpbridge-action'    => 'test-vendor',
						'data-wpbridge-vendor-id' => $wpbridge_mp['pid'],
					],
				];
			}
			$wpbridge_mp_actions[] = [
				'label'   => $wpbridge_mp['connected'] ? __( '更新授权', 'wpbridge' ) : __( '验证并连接', 'wpbridge' ),
				'type'    => 'submit',
				'variant' => 'primary',
			];

			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '凭据加密保存于本站数据库，不向外共享', 'wpbridge' ),
					'actions' => $wpbridge_mp_actions,
					'start'   => true,
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>
	<?php
endforeach;

foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) :
	if ( ! is_array( $wpbridge_vcfg ) || isset( $wpbridge_mall_presets[ $wpbridge_vid ] ) ) {
		continue;
	}
	$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
	$wpbridge_vpanel   = 'wpbridge-vendor-panel-' . sanitize_html_class( (string) $wpbridge_vid );
	?>
	<div id="<?php echo esc_attr( $wpbridge_vpanel ); ?>" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => (string) ( $wpbridge_vcfg['name'] ?? $wpbridge_vid ),
				'icon'  => 'server',
			]
		);
		\Wenpai_Admin_UI::card_foot(
			[
				'meta'    => (string) ( $wpbridge_vcfg['api_url'] ?? '' ),
				'actions' => [
					[ 'label' => __( '收起', 'wpbridge' ), 'variant' => 'ghost', 'attrs' => [ 'data-wpbridge-toggle-panel' => $wpbridge_vpanel ] ],
					[
						'label'   => __( '移除商城', 'wpbridge' ),
						'variant' => 'danger',
						'attrs'   => [
							'data-wpbridge-action'       => 'remove-vendor',
							'data-wpbridge-vendor-id'    => (string) $wpbridge_vid,
							'data-wenpai-confirm'        => __( '确定移除该自定义商业商城连接吗？', 'wpbridge' ),
							'data-wenpai-confirm-title'  => __( '移除商业商城', 'wpbridge' ),
							'data-wenpai-confirm-ok'     => __( '确认移除', 'wpbridge' ),
							'data-wenpai-confirm-danger' => '1',
						],
					],
					[ 'label' => $wpbridge_venabled ? __( '暂停商城', 'wpbridge' ) : __( '启用商城', 'wpbridge' ), 'variant' => 'ghost', 'attrs' => [ 'data-wpbridge-action' => 'toggle-vendor', 'data-wpbridge-vendor-id' => (string) $wpbridge_vid, 'data-wpbridge-enabled' => $wpbridge_venabled ? '0' : '1' ] ],
					[ 'label' => __( '测试连接', 'wpbridge' ), 'variant' => 'ghost', 'attrs' => [ 'data-wpbridge-action' => 'test-vendor', 'data-wpbridge-vendor-id' => (string) $wpbridge_vid ] ],
					[ 'label' => __( '同步产品', 'wpbridge' ), 'variant' => 'secondary', 'attrs' => [ 'data-wpbridge-action' => 'sync-vendor', 'data-wpbridge-vendor-id' => (string) $wpbridge_vid ] ],
				],
				'start'   => true,
			]
		);
		\Wenpai_Admin_UI::card_close();
		?>
	</div>
	<?php
endforeach;
