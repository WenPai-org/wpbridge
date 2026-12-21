<?php
/**
 * 更新源页按需展开抽屉模板（预设商城授权表单 / 自定义商城管理 / 添加商城 / 添加自定义源）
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
			]
		);
		?>
		<form class="wpbridge-form-grid" data-wpbridge-form="activate-preset">
			<input type="hidden" name="preset_id" value="<?php echo esc_attr( $wpbridge_mp['pid'] ); ?>" />
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="<?php echo esc_attr( $wpbridge_eid ); ?>"><?php esc_html_e( '购买邮箱', 'wpbridge' ); ?></label>
				<input type="email" id="<?php echo esc_attr( $wpbridge_eid ); ?>" name="email" class="regular-text" value="<?php echo esc_attr( $wpbridge_mp['email'] ); ?>" placeholder="name@domain.com" required />
			</div>
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="<?php echo esc_attr( $wpbridge_kid ); ?>"><?php esc_html_e( '授权密钥', 'wpbridge' ); ?></label>
				<input type="password" id="<?php echo esc_attr( $wpbridge_kid ); ?>" name="license_key" class="regular-text" placeholder="xxxx-xxxx-xxxx-xxxx" required />
			</div>
			<div class="wpbridge-field wpbridge-field--full wenpai-row wenpai-row--tight">
				<button type="submit" class="btn btn-primary btn-sm"><?php echo esc_html( $wpbridge_mp['connected'] ? __( '更新授权', 'wpbridge' ) : __( '验证并连接', 'wpbridge' ) ); ?></button>
				<?php if ( $wpbridge_mp['connected'] ) : ?>
					<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-action="sync-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( $wpbridge_mp['pid'] ); ?>"><?php esc_html_e( '同步产品', 'wpbridge' ); ?></button>
					<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="test-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( $wpbridge_mp['pid'] ); ?>"><?php esc_html_e( '测试连接', 'wpbridge' ); ?></button>
					<button type="button" class="btn btn-danger btn-sm" data-wpbridge-action="deactivate-preset" data-wpbridge-preset-id="<?php echo esc_attr( $wpbridge_mp['pid'] ); ?>"><?php esc_html_e( '断开连接', 'wpbridge' ); ?></button>
				<?php endif; ?>
				<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-toggle-panel="<?php echo esc_attr( $wpbridge_mp['id'] ); ?>"><?php esc_html_e( '收起', 'wpbridge' ); ?></button>
			</div>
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
		?>
		<div class="wenpai-row wenpai-row--tight">
			<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-action="sync-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( (string) $wpbridge_vid ); ?>"><?php esc_html_e( '同步产品', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="test-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( (string) $wpbridge_vid ); ?>"><?php esc_html_e( '测试连接', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="toggle-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( (string) $wpbridge_vid ); ?>" data-wpbridge-enabled="<?php echo $wpbridge_venabled ? '0' : '1'; ?>">
				<?php echo esc_html( $wpbridge_venabled ? __( '暂停商城', 'wpbridge' ) : __( '启用商城', 'wpbridge' ) ); ?>
			</button>
			<button type="button" class="btn btn-danger btn-sm" data-wpbridge-action="remove-vendor" data-wpbridge-vendor-id="<?php echo esc_attr( (string) $wpbridge_vid ); ?>"><?php esc_html_e( '移除商城', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-toggle-panel="<?php echo esc_attr( $wpbridge_vpanel ); ?>"><?php esc_html_e( '收起', 'wpbridge' ); ?></button>
		</div>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>
	<?php
endforeach;
?>

<div id="wpbridge-add-mall-panel" hidden>
	<?php
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '添加自定义商城', 'wpbridge' ),
			'icon'  => 'server',
			'tip'   => __( '支持标准 WooCommerce 授权商城与标准 JSON 商城目录协议。', 'wpbridge' ),
		]
	);
	?>
	<form class="wpbridge-form-grid" data-wpbridge-form="add-vendor">
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-mall-name"><?php esc_html_e( '商城名称', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-mall-name" name="name" class="regular-text" placeholder="<?php esc_attr_e( '例如：企业扩展商城', 'wpbridge' ); ?>" />
		</div>
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-mall-type"><?php esc_html_e( '商城协议', 'wpbridge' ); ?></label>
			<select id="wpbridge-mall-type" name="type" data-wpbridge-mall-type>
				<option value="wc_am"><?php esc_html_e( 'WooCommerce 授权商城', 'wpbridge' ); ?></option>
				<option value="json_mall"><?php esc_html_e( '标准 JSON 商城', 'wpbridge' ); ?></option>
				<option value="woocommerce"><?php esc_html_e( 'WooCommerce 接口密钥', 'wpbridge' ); ?></option>
			</select>
		</div>
		<div class="wpbridge-field wpbridge-field--full">
			<label class="wpbridge-form-label" for="wpbridge-mall-url"><?php esc_html_e( '商城地址', 'wpbridge' ); ?></label>
			<input type="url" id="wpbridge-mall-url" name="api_url" class="large-text" placeholder="https://mall.example.org" required />
		</div>
		<div class="wpbridge-field" data-wpbridge-mall-field="wc_am">
			<label class="wpbridge-form-label" for="wpbridge-mall-email"><?php esc_html_e( '购买邮箱', 'wpbridge' ); ?></label>
			<input type="email" id="wpbridge-mall-email" name="email" class="regular-text" autocomplete="email" />
		</div>
		<div class="wpbridge-field" data-wpbridge-mall-field="wc_am">
			<label class="wpbridge-form-label" for="wpbridge-mall-license"><?php esc_html_e( '授权密钥', 'wpbridge' ); ?></label>
			<input type="password" id="wpbridge-mall-license" name="license_key" class="regular-text" autocomplete="new-password" />
		</div>
		<div class="wpbridge-field wpbridge-field--full" data-wpbridge-mall-field="json_mall" hidden>
			<label class="wpbridge-form-label" for="wpbridge-mall-apikey"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
			<input type="password" id="wpbridge-mall-apikey" name="api_key" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( '公开目录可留空', 'wpbridge' ); ?>" />
		</div>
		<div class="wpbridge-field" data-wpbridge-mall-field="woocommerce" hidden>
			<label class="wpbridge-form-label" for="wpbridge-mall-ck"><?php esc_html_e( '消费公钥', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-mall-ck" name="consumer_key" class="regular-text" placeholder="ck_..." />
		</div>
		<div class="wpbridge-field" data-wpbridge-mall-field="woocommerce" hidden>
			<label class="wpbridge-form-label" for="wpbridge-mall-cs"><?php esc_html_e( '消费密钥', 'wpbridge' ); ?></label>
			<input type="password" id="wpbridge-mall-cs" name="consumer_secret" class="regular-text" autocomplete="new-password" placeholder="cs_..." />
		</div>
		<div class="wpbridge-field wpbridge-field--full wenpai-row wenpai-row--tight">
			<button type="submit" class="btn btn-primary btn-sm"><?php esc_html_e( '验证并连接', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-toggle-panel="wpbridge-add-mall-panel"><?php esc_html_e( '收起', 'wpbridge' ); ?></button>
		</div>
	</form>
	<?php \Wenpai_Admin_UI::card_close(); ?>
</div>
<?php
endif;

if ( 'sources' === $wpbridge_scope || 'all' === $wpbridge_scope ) :
?>

<div id="wpbridge-add-source-panel" hidden>
	<?php
	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '添加自定义更新源', 'wpbridge' ),
			'icon'  => 'cloud',
			'tip'   => __( '粘贴仓库或清单地址即可自动识别协议类型。', 'wpbridge' ),
		]
	);
	?>
	<form class="wpbridge-form-grid" data-wpbridge-form="add-source">
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-newsrc-name"><?php esc_html_e( '显示名称', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-newsrc-name" name="name" class="regular-text" placeholder="<?php esc_attr_e( '可选，留空自动识别', 'wpbridge' ); ?>" />
		</div>
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-newsrc-type"><?php esc_html_e( '协议类型', 'wpbridge' ); ?></label>
			<select id="wpbridge-newsrc-type" name="type">
				<option value=""><?php esc_html_e( '自动识别', 'wpbridge' ); ?></option>
				<?php foreach ( $wpbridge_type_labels as $wpbridge_tk => $wpbridge_tl ) : ?>
					<option value="<?php echo esc_attr( (string) $wpbridge_tk ); ?>"><?php echo esc_html( (string) $wpbridge_tl ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="wpbridge-field wpbridge-field--full">
			<label class="wpbridge-form-label" for="wpbridge-newsrc-url"><?php esc_html_e( '源地址', 'wpbridge' ); ?></label>
			<input type="url" id="wpbridge-newsrc-url" name="api_url" class="large-text" placeholder="https://feicode.com/team/my-plugin" required />
		</div>
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-newsrc-slug"><?php esc_html_e( '目录名称', 'wpbridge' ); ?></label>
			<input type="text" id="wpbridge-newsrc-slug" name="slug" class="regular-text" placeholder="<?php esc_attr_e( '可选，绑定单个扩展时填写', 'wpbridge' ); ?>" />
		</div>
		<div class="wpbridge-field">
			<label class="wpbridge-form-label" for="wpbridge-newsrc-token"><?php esc_html_e( '访问令牌', 'wpbridge' ); ?></label>
			<input type="password" id="wpbridge-newsrc-token" name="auth_token" class="regular-text" autocomplete="new-password" placeholder="<?php esc_attr_e( '可选，私有仓库填写', 'wpbridge' ); ?>" />
		</div>
		<div class="wpbridge-field wpbridge-field--full wenpai-row wenpai-row--tight">
			<button type="submit" class="btn btn-primary btn-sm"><?php esc_html_e( '保存更新源', 'wpbridge' ); ?></button>
			<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-toggle-panel="wpbridge-add-source-panel"><?php esc_html_e( '收起', 'wpbridge' ); ?></button>
		</div>
	</form>
	<?php \Wenpai_Admin_UI::card_close(); ?>
</div>
<?php endif; ?>
