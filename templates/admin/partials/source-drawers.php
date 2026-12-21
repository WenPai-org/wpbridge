<?php
/**
 * 更新源页按需展开抽屉模板（100% wenpai-admin-ui 标准水平行 + card_foot 风格）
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
/** @var array<string, string> $wpbridge_type_labels */
/** @var string $wpbridge_drawer_scope */
$wpbridge_scope = isset( $wpbridge_drawer_scope ) ? (string) $wpbridge_drawer_scope : 'all';

if ( 'malls' === $wpbridge_scope || 'all' === $wpbridge_scope ) :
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
						'control_html' => '<input type="email" id="' . esc_attr( $wpbridge_eid ) . '" name="email" value="' . esc_attr( $wpbridge_mp['email'] ) . '" placeholder="name@domain.com" aria-labelledby="' . esc_attr( $wpbridge_eid . '-lbl' ) . '" required />',
					]
				);
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '授权密钥', 'wpbridge' ),
						'title_id'     => $wpbridge_kid . '-lbl',
						'desc'         => $wpbridge_mp['connected'] ? __( '留空表示不修改已保存的密钥。', 'wpbridge' ) : '',
						'control_html' => '<input type="password" id="' . esc_attr( $wpbridge_kid ) . '" name="license_key" placeholder="xxxx-xxxx-xxxx-xxxx" autocomplete="new-password" aria-labelledby="' . esc_attr( $wpbridge_kid . '-lbl' ) . '" ' . ( $wpbridge_mp['connected'] ? '' : 'required' ) . ' />',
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
							'data-wpbridge-action'    => 'deactivate-preset',
							'data-wpbridge-preset-id' => $wpbridge_mp['pid'],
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
						[ 'label' => __( '移除商城', 'wpbridge' ), 'variant' => 'danger', 'attrs' => [ 'data-wpbridge-action' => 'remove-vendor', 'data-wpbridge-vendor-id' => (string) $wpbridge_vid ] ],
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
	?>

	<div id="wpbridge-add-mall-panel" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '添加自定义商业商城', 'wpbridge' ),
				'icon'  => 'server',
				'tip'   => __( '支持标准 WooCommerce 授权商城与标准 JSON 商城目录协议。', 'wpbridge' ),
			]
		);
		?>
		<form data-wpbridge-form="add-vendor">
			<?php
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '商城名称', 'wpbridge' ),
					'title_id'     => 'wpbridge-mall-name-lbl',
					'control_html' => '<input type="text" id="wpbridge-mall-name" name="name" placeholder="' . esc_attr__( '例如：企业扩展商城', 'wpbridge' ) . '" aria-labelledby="wpbridge-mall-name-lbl" />',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '商城协议', 'wpbridge' ),
					'title_id'     => 'wpbridge-mall-type-lbl',
					'control_html' => '<select id="wpbridge-mall-type" name="type" data-wpbridge-mall-type aria-labelledby="wpbridge-mall-type-lbl">'
						. '<option value="wc_am">' . esc_html__( 'WooCommerce 授权商城', 'wpbridge' ) . '</option>'
						. '<option value="json_mall">' . esc_html__( '标准 JSON 商城', 'wpbridge' ) . '</option>'
						. '<option value="woocommerce">' . esc_html__( 'WooCommerce 接口密钥', 'wpbridge' ) . '</option>'
						. '</select>',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '商城地址', 'wpbridge' ),
					'title_id'     => 'wpbridge-mall-url-lbl',
					'control_html' => '<input type="url" id="wpbridge-mall-url" name="api_url" placeholder="https://mall.weixiaoduo.com" aria-labelledby="wpbridge-mall-url-lbl" required />',
				]
			);
			?>
			<div data-wpbridge-mall-field="wc_am">
				<?php
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '购买邮箱', 'wpbridge' ),
						'title_id'     => 'wpbridge-mall-email-lbl',
						'control_html' => '<input type="email" id="wpbridge-mall-email" name="email" autocomplete="email" aria-labelledby="wpbridge-mall-email-lbl" />',
					]
				);
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '授权密钥', 'wpbridge' ),
						'title_id'     => 'wpbridge-mall-license-lbl',
						'control_html' => '<input type="password" id="wpbridge-mall-license" name="license_key" autocomplete="new-password" aria-labelledby="wpbridge-mall-license-lbl" />',
					]
				);
				?>
			</div>
			<div data-wpbridge-mall-field="json_mall" hidden>
				<?php
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '访问令牌', 'wpbridge' ),
						'title_id'     => 'wpbridge-mall-apikey-lbl',
						'control_html' => '<input type="password" id="wpbridge-mall-apikey" name="api_key" autocomplete="new-password" placeholder="' . esc_attr__( '公开目录可留空', 'wpbridge' ) . '" aria-labelledby="wpbridge-mall-apikey-lbl" />',
					]
				);
				?>
			</div>
			<div data-wpbridge-mall-field="woocommerce" hidden>
				<?php
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '消费公钥', 'wpbridge' ),
						'title_id'     => 'wpbridge-mall-ck-lbl',
						'control_html' => '<input type="text" id="wpbridge-mall-ck" name="consumer_key" placeholder="ck_..." aria-labelledby="wpbridge-mall-ck-lbl" />',
					]
				);
				\Wenpai_Admin_UI::row(
					[
						'title'        => __( '消费密钥', 'wpbridge' ),
						'title_id'     => 'wpbridge-mall-cs-lbl',
						'control_html' => '<input type="password" id="wpbridge-mall-cs" name="consumer_secret" autocomplete="new-password" placeholder="cs_..." aria-labelledby="wpbridge-mall-cs-lbl" />',
					]
				);
				?>
			</div>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '仅支持 HTTPS 地址，凭据加密存储', 'wpbridge' ),
					'actions' => [
						[ 'label' => __( '收起', 'wpbridge' ), 'variant' => 'ghost', 'attrs' => [ 'data-wpbridge-toggle-panel' => 'wpbridge-add-mall-panel' ] ],
						[ 'label' => __( '验证并连接', 'wpbridge' ), 'type' => 'submit', 'variant' => 'primary' ],
					],
					'start'   => true,
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>
<?php
endif;

if ( 'sources' === $wpbridge_scope || 'all' === $wpbridge_scope ) :
	$wpbridge_type_opts = '<option value="">' . esc_html__( '自动识别', 'wpbridge' ) . '</option>';
	foreach ( $wpbridge_type_labels as $wpbridge_tk => $wpbridge_tl ) {
		$wpbridge_type_opts .= '<option value="' . esc_attr( (string) $wpbridge_tk ) . '">' . esc_html( (string) $wpbridge_tl ) . '</option>';
	}
	?>
	<div id="wpbridge-add-source-panel" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '添加私有或自定义更新源', 'wpbridge' ),
				'icon'  => 'plug',
				'tip'   => __( '粘贴仓库或清单地址即可自动识别协议类型。', 'wpbridge' ),
			]
		);
		?>
		<form data-wpbridge-form="add-source">
			<?php
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '源地址', 'wpbridge' ),
					'title_id'     => 'wpbridge-newsrc-url-lbl',
					'control_html' => '<input type="url" id="wpbridge-newsrc-url" name="api_url" placeholder="https://feicode.com/team/my-plugin" aria-labelledby="wpbridge-newsrc-url-lbl" required />',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '显示名称', 'wpbridge' ),
					'title_id'     => 'wpbridge-newsrc-name-lbl',
					'control_html' => '<input type="text" id="wpbridge-newsrc-name" name="name" placeholder="' . esc_attr__( '可选，留空自动识别', 'wpbridge' ) . '" aria-labelledby="wpbridge-newsrc-name-lbl" />',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '协议类型', 'wpbridge' ),
					'title_id'     => 'wpbridge-newsrc-type-lbl',
					'control_html' => '<select id="wpbridge-newsrc-type" name="type" aria-labelledby="wpbridge-newsrc-type-lbl">' . $wpbridge_type_opts . '</select>',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '目录名称', 'wpbridge' ),
					'title_id'     => 'wpbridge-newsrc-slug-lbl',
					'control_html' => '<input type="text" id="wpbridge-newsrc-slug" name="slug" placeholder="' . esc_attr__( '可选，绑定单个扩展时填写', 'wpbridge' ) . '" aria-labelledby="wpbridge-newsrc-slug-lbl" />',
				]
			);
			\Wenpai_Admin_UI::row(
				[
					'title'        => __( '访问令牌', 'wpbridge' ),
					'title_id'     => 'wpbridge-newsrc-token-lbl',
					'control_html' => '<input type="password" id="wpbridge-newsrc-token" name="auth_token" autocomplete="new-password" placeholder="' . esc_attr__( '可选，私有仓库填写', 'wpbridge' ) . '" aria-labelledby="wpbridge-newsrc-token-lbl" />',
				]
			);
			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '请仅接入受信任的团队仓库或签名清单', 'wpbridge' ),
					'actions' => [
						[ 'label' => __( '收起', 'wpbridge' ), 'variant' => 'ghost', 'attrs' => [ 'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel' ] ],
						[ 'label' => __( '保存更新源', 'wpbridge' ), 'type' => 'submit', 'variant' => 'primary' ],
					],
					'start'   => true,
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>
<?php endif; ?>
