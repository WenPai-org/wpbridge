<?php
/**
 * 更新源页模板（合并原授权商城与开源/自定义更新源为上下双卡片）
 *
 * @package WPBridge
 * @since 1.4.0
 */

use WPBridge\Admin\AdminPage;
use WPBridge\Commercial\Vendors\PresetRegistry;
use WPBridge\Core\Settings;
use WPBridge\UpdateSource\PresetSources;
use WPBridge\UpdateSource\SourceManager;
use WPBridge\UpdateSource\SourceModel;
use WPBridge\UpdateSource\SourceType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$wpbridge_settings       = new Settings();
$wpbridge_source_manager = new SourceManager( $wpbridge_settings );
$wpbridge_stored_sources = $wpbridge_source_manager->get_all();
$wpbridge_vendors        = $wpbridge_settings->get( 'vendors', [] );
$wpbridge_vendors        = is_array( $wpbridge_vendors ) ? $wpbridge_vendors : [];
$wpbridge_mall_presets   = PresetRegistry::get_presets();
$wpbridge_type_labels    = SourceType::get_labels();

$wpbridge_head_actions = \Wenpai_Admin_UI::button_html(
	[
		'label'   => __( '添加自定义商城', 'wpbridge' ),
		'variant' => 'secondary',
		'attrs'   => [
			'data-wpbridge-toggle-panel' => 'wpbridge-add-mall-panel',
			'aria-controls'              => 'wpbridge-add-mall-panel',
			'aria-expanded'              => 'false',
		],
	]
) . \Wenpai_Admin_UI::button_html(
	[
		'label'   => __( '添加自定义源', 'wpbridge' ),
		'variant' => 'primary',
		'attrs'   => [
			'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel',
			'aria-controls'              => 'wpbridge-add-source-panel',
			'aria-expanded'              => 'false',
		],
	]
);

\Wenpai_Admin_Shell::page_head(
	__( '更新源', 'wpbridge' ),
	__( '统一管理已购商业插件与主题的商城授权通道，以及开源镜像、Git 仓库和自托管 JSON 更新源。', 'wpbridge' ),
	$wpbridge_head_actions
);
?>
<div class="wenpai-stack">
	<div id="wpbridge-add-mall-panel" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '连接自定义商业商城', 'wpbridge' ),
				'icon'  => 'server',
				'sub'   => __( '支持标准 WooCommerce API Manager（WC AM）、WooCommerce REST 与标准 JSON 商城目录协议。', 'wpbridge' ),
			]
		);
		?>
		<form class="wpbridge-form-grid" data-wpbridge-form="add-vendor">
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-mall-name"><?php esc_html_e( '商城名称', 'wpbridge' ); ?></label>
				<input type="text" id="wpbridge-mall-name" name="name" class="regular-text" placeholder="<?php esc_attr_e( '例如：企业内网扩展商城', 'wpbridge' ); ?>" />
			</div>
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-mall-type"><?php esc_html_e( '商城协议', 'wpbridge' ); ?></label>
				<select id="wpbridge-mall-type" name="type" data-wpbridge-mall-type>
					<option value="wc_am"><?php esc_html_e( 'WooCommerce API Manager（邮箱 + 授权密钥）', 'wpbridge' ); ?></option>
					<option value="json_mall"><?php esc_html_e( '标准 JSON 商城目录（Bearer / Token）', 'wpbridge' ); ?></option>
					<option value="woocommerce"><?php esc_html_e( 'WooCommerce REST（Consumer Key / Secret）', 'wpbridge' ); ?></option>
				</select>
			</div>
			<div class="wpbridge-field wpbridge-field--full">
				<label class="wpbridge-form-label" for="wpbridge-mall-url"><?php esc_html_e( '商城接口地址', 'wpbridge' ); ?></label>
				<input type="url" id="wpbridge-mall-url" name="api_url" class="large-text" placeholder="https://mall.weixiaoduo.com" required />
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
				<label class="wpbridge-form-label" for="wpbridge-mall-apikey"><?php esc_html_e( '访问令牌（可选）', 'wpbridge' ); ?></label>
				<input type="password" id="wpbridge-mall-apikey" name="api_key" class="regular-text" autocomplete="new-password" />
			</div>
			<div class="wpbridge-field" data-wpbridge-mall-field="woocommerce" hidden>
				<label class="wpbridge-form-label" for="wpbridge-mall-ck"><?php esc_html_e( 'Consumer Key', 'wpbridge' ); ?></label>
				<input type="text" id="wpbridge-mall-ck" name="consumer_key" class="regular-text" />
			</div>
			<div class="wpbridge-field" data-wpbridge-mall-field="woocommerce" hidden>
				<label class="wpbridge-form-label" for="wpbridge-mall-cs"><?php esc_html_e( 'Consumer Secret', 'wpbridge' ); ?></label>
				<input type="password" id="wpbridge-mall-cs" name="consumer_secret" class="regular-text" autocomplete="new-password" />
			</div>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '连接时将实时校验凭据并加密保存于本地数据库', 'wpbridge' ),
					'actions' => [
						[
							'label'   => __( '收起', 'wpbridge' ),
							'variant' => 'ghost',
							'attrs'   => [ 'data-wpbridge-toggle-panel' => 'wpbridge-add-mall-panel' ],
						],
						[
							'label'   => __( '验证并连接商城', 'wpbridge' ),
							'type'    => 'submit',
							'variant' => 'primary',
						],
					],
					'start'   => true,
					'class'   => 'wpbridge-field--full',
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>

	<div id="wpbridge-add-source-panel" hidden>
		<?php
		\Wenpai_Admin_UI::card_open(
			[
				'title' => __( '添加自定义更新源', 'wpbridge' ),
				'icon'  => 'cloud',
				'sub'   => __( '支持 FeiCode / GitHub / GitLab / Gitee 仓库、标准 JSON 元数据端点及 ZIP 直链包。', 'wpbridge' ),
			]
		);
		?>
		<form class="wpbridge-form-grid" data-wpbridge-form="add-source">
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-newsrc-name"><?php esc_html_e( '显示名称（可选）', 'wpbridge' ); ?></label>
				<input type="text" id="wpbridge-newsrc-name" name="name" class="regular-text" placeholder="<?php esc_attr_e( '留空则按地址自动识别', 'wpbridge' ); ?>" />
			</div>
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-newsrc-type"><?php esc_html_e( '协议类型', 'wpbridge' ); ?></label>
				<select id="wpbridge-newsrc-type" name="type">
					<option value=""><?php esc_html_e( '根据地址自动识别', 'wpbridge' ); ?></option>
					<?php foreach ( $wpbridge_type_labels as $wpbridge_tk => $wpbridge_tl ) : ?>
						<option value="<?php echo esc_attr( (string) $wpbridge_tk ); ?>"><?php echo esc_html( (string) $wpbridge_tl ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="wpbridge-field wpbridge-field--full">
				<label class="wpbridge-form-label" for="wpbridge-newsrc-url"><?php esc_html_e( '仓库或更新接口地址', 'wpbridge' ); ?></label>
				<input type="url" id="wpbridge-newsrc-url" name="api_url" class="large-text" placeholder="https://updates.wenpai.net" required />
			</div>
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-newsrc-slug"><?php esc_html_e( '目录别名（可选）', 'wpbridge' ); ?></label>
				<input type="text" id="wpbridge-newsrc-slug" name="slug" class="regular-text" placeholder="my-plugin" />
			</div>
			<div class="wpbridge-field">
				<label class="wpbridge-form-label" for="wpbridge-newsrc-token"><?php esc_html_e( '私有访问令牌（可选）', 'wpbridge' ); ?></label>
				<input type="password" id="wpbridge-newsrc-token" name="auth_token" class="regular-text" autocomplete="new-password" />
			</div>
			<?php
			\Wenpai_Admin_UI::card_foot(
				[
					'meta'    => __( '添加后可在下方列表中随时测试连通性或调整优先级', 'wpbridge' ),
					'actions' => [
						[
							'label'   => __( '收起', 'wpbridge' ),
							'variant' => 'ghost',
							'attrs'   => [ 'data-wpbridge-toggle-panel' => 'wpbridge-add-source-panel' ],
						],
						[
							'label'   => __( '保存更新源', 'wpbridge' ),
							'type'    => 'submit',
							'variant' => 'primary',
						],
					],
					'start'   => true,
					'class'   => 'wpbridge-field--full',
				]
			);
			?>
		</form>
		<?php \Wenpai_Admin_UI::card_close(); ?>
	</div>

	<?php ob_start(); ?>
	<a class="btn btn-ghost btn-sm" href="https://mall.weixiaoduo.com" target="_blank" rel="noopener"><?php esc_html_e( '前往薇晓朵商城', 'wpbridge' ); ?></a>
	<?php
	$wpbridge_mall_head_link = trim( (string) ob_get_clean() );
	\Wenpai_Admin_UI::card_open(
		[
			'title'             => __( '授权商城源', 'wpbridge' ),
			'icon'              => 'server',
			'sub'               => __( '连接商城后自动同步已购产品并与本地扩展匹配更新。', 'wpbridge' ),
			'head_control_html' => $wpbridge_mall_head_link,
		]
	);

	$wpbridge_mall_folds = [];
	foreach ( $wpbridge_mall_presets as $wpbridge_pid => $wpbridge_preset ) {
		if ( ! is_array( $wpbridge_preset ) ) {
			continue;
		}
		$wpbridge_is_coming = 'coming_soon' === ( $wpbridge_preset['status'] ?? '' );
		$wpbridge_connected = isset( $wpbridge_vendors[ $wpbridge_pid ] ) && is_array( $wpbridge_vendors[ $wpbridge_pid ] ) ? $wpbridge_vendors[ $wpbridge_pid ] : null;
		$wpbridge_p_email   = $wpbridge_connected ? (string) ( $wpbridge_connected['email'] ?? '' ) : '';
		$wpbridge_p_count   = $wpbridge_connected ? max( 0, (int) ( $wpbridge_connected['product_count'] ?? 0 ) ) : 0;

		if ( $wpbridge_is_coming ) {
			$wpbridge_pill = [ 'label' => __( '即将上线', 'wpbridge' ), 'tone' => 'mute' ];
			$wpbridge_body = '<p class="wpbridge-fold-note">' . esc_html__( '文派官方数字集市正在筹备开放，现阶段可直接连接薇晓朵商城或点击右上角添加自定义商业商城。', 'wpbridge' ) . '</p>';
		} elseif ( $wpbridge_connected ) {
			$wpbridge_pill = [
				'label' => sprintf( /* translators: %d: authorized product count */ __( '已授权 %d 款', 'wpbridge' ), $wpbridge_p_count ),
				'tone'  => 'ok',
			];
			$wpbridge_eid  = 'wpbridge-preset-email-' . sanitize_html_class( (string) $wpbridge_pid );
			$wpbridge_kid  = 'wpbridge-preset-key-' . sanitize_html_class( (string) $wpbridge_pid );
			$wpbridge_body = '<form class="wpbridge-form-grid" data-wpbridge-form="activate-preset">'
				. '<input type="hidden" name="preset_id" value="' . esc_attr( (string) $wpbridge_pid ) . '" />'
				. '<div class="wpbridge-field"><label class="wpbridge-form-label" for="' . esc_attr( $wpbridge_eid ) . '">' . esc_html__( '已绑定购买邮箱', 'wpbridge' ) . '</label>'
				. '<input type="email" id="' . esc_attr( $wpbridge_eid ) . '" name="email" class="regular-text" value="' . esc_attr( $wpbridge_p_email ) . '" required /></div>'
				. '<div class="wpbridge-field"><label class="wpbridge-form-label" for="' . esc_attr( $wpbridge_kid ) . '">' . esc_html__( '更新授权密钥', 'wpbridge' ) . '</label>'
				. '<input type="password" id="' . esc_attr( $wpbridge_kid ) . '" name="license_key" class="regular-text" placeholder="' . esc_attr__( '输入新密钥以轮换凭据', 'wpbridge' ) . '" required /></div>'
				. '<div class="wpbridge-field wpbridge-field--full wpbridge-action-bar">'
				. '<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-action="sync-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_pid ) . '">' . esc_html__( '同步已购产品', 'wpbridge' ) . '</button>'
				. '<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="test-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_pid ) . '">' . esc_html__( '测试连通', 'wpbridge' ) . '</button>'
				. '<button type="submit" class="btn btn-secondary btn-sm">' . esc_html__( '更新凭据', 'wpbridge' ) . '</button>'
				. '<button type="button" class="btn btn-danger btn-sm" data-wpbridge-action="deactivate-preset" data-wpbridge-preset-id="' . esc_attr( (string) $wpbridge_pid ) . '">' . esc_html__( '断开连接', 'wpbridge' ) . '</button>'
				. '</div></form>';
		} else {
			$wpbridge_pill = [ 'label' => __( '未连接', 'wpbridge' ), 'tone' => 'mute' ];
			$wpbridge_eid  = 'wpbridge-preset-email-' . sanitize_html_class( (string) $wpbridge_pid );
			$wpbridge_kid  = 'wpbridge-preset-key-' . sanitize_html_class( (string) $wpbridge_pid );
			$wpbridge_body = '<form class="wpbridge-form-grid" data-wpbridge-form="activate-preset">'
				. '<input type="hidden" name="preset_id" value="' . esc_attr( (string) $wpbridge_pid ) . '" />'
				. '<div class="wpbridge-field"><label class="wpbridge-form-label" for="' . esc_attr( $wpbridge_eid ) . '">' . esc_html__( '购买邮箱', 'wpbridge' ) . '</label>'
				. '<input type="email" id="' . esc_attr( $wpbridge_eid ) . '" name="email" class="regular-text" placeholder="name@domain.com" required /></div>'
				. '<div class="wpbridge-field"><label class="wpbridge-form-label" for="' . esc_attr( $wpbridge_kid ) . '">' . esc_html__( '授权密钥（API License Key）', 'wpbridge' ) . '</label>'
				. '<input type="password" id="' . esc_attr( $wpbridge_kid ) . '" name="license_key" class="regular-text" placeholder="xxxx-xxxx-xxxx-xxxx" required /></div>'
				. '<div class="wpbridge-field wpbridge-field--full wpbridge-action-bar">'
				. '<button type="submit" class="btn btn-primary btn-sm">' . esc_html__( '验证并激活商城更新', 'wpbridge' ) . '</button>'
				. '</div></form>';
		}

		$wpbridge_mall_folds[] = [
			'id'        => 'wpbridge-mall-' . sanitize_html_class( (string) $wpbridge_pid ),
			'icon'      => 'server',
			'title'     => (string) ( $wpbridge_preset['name'] ?? $wpbridge_pid ),
			'desc'      => (string) ( $wpbridge_preset['description'] ?? '' ),
			'pill'      => $wpbridge_pill,
			'open'      => 'weixiaoduo-mall' === $wpbridge_pid && ! $wpbridge_connected,
			'body_html' => $wpbridge_body,
		];
	}

	foreach ( $wpbridge_vendors as $wpbridge_vid => $wpbridge_vcfg ) {
		if ( ! is_array( $wpbridge_vcfg ) || isset( $wpbridge_mall_presets[ $wpbridge_vid ] ) ) {
			continue;
		}
		$wpbridge_venabled = ! empty( $wpbridge_vcfg['enabled'] );
		$wpbridge_pcount   = max( 0, (int) ( $wpbridge_vcfg['product_count'] ?? 0 ) );
		$wpbridge_vurl     = (string) ( $wpbridge_vcfg['api_url'] ?? '' );
		$wpbridge_body     = '<div class="wpbridge-action-bar">'
			. '<button type="button" class="btn btn-secondary btn-sm" data-wpbridge-action="sync-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_vid ) . '">' . esc_html__( '同步产品目录', 'wpbridge' ) . '</button>'
			. '<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="test-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_vid ) . '">' . esc_html__( '测试连通', 'wpbridge' ) . '</button>'
			. '<button type="button" class="btn btn-ghost btn-sm" data-wpbridge-action="toggle-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_vid ) . '" data-wpbridge-enabled="' . ( $wpbridge_venabled ? '0' : '1' ) . '">'
			. esc_html( $wpbridge_venabled ? __( '暂停此商城', 'wpbridge' ) : __( '启用此商城', 'wpbridge' ) ) . '</button>'
			. '<button type="button" class="btn btn-danger btn-sm" data-wpbridge-action="remove-vendor" data-wpbridge-vendor-id="' . esc_attr( (string) $wpbridge_vid ) . '">' . esc_html__( '移除商城', 'wpbridge' ) . '</button>'
			. '</div>';

		$wpbridge_mall_folds[] = [
			'id'        => 'wpbridge-mall-' . sanitize_html_class( (string) $wpbridge_vid ),
			'icon'      => 'server',
			'title'     => (string) ( $wpbridge_vcfg['name'] ?? $wpbridge_vid ),
			'desc'      => $wpbridge_vurl,
			'pill'      => [
				'label' => $wpbridge_venabled
					? sprintf( /* translators: %d: product count */ __( '已启用 · %d 款', 'wpbridge' ), $wpbridge_pcount )
					: __( '已暂停', 'wpbridge' ),
				'tone'  => $wpbridge_venabled ? 'ok' : 'mute',
			],
			'body_html' => $wpbridge_body,
		];
	}

	\Wenpai_Admin_UI::fold_list( [ 'items' => $wpbridge_mall_folds ] );
	\Wenpai_Admin_UI::card_close();

	\Wenpai_Admin_UI::card_open(
		[
			'title' => __( '开源与自定义源', 'wpbridge' ),
			'icon'  => 'cloud',
			'sub'   => __( '包含核心必选的文派开源更新源、联邦镜像节点及站点自行添加的 Git / JSON / ZIP 更新源。', 'wpbridge' ),
		]
	);

	$wpbridge_source_map = [];
	$wpbridge_core_tpl   = PresetSources::WENPAI_OPEN;
	$wpbridge_source_map['wenpai-open'] = SourceModel::from_array( $wpbridge_core_tpl );
	foreach ( $wpbridge_stored_sources as $wpbridge_s ) {
		if ( ! $wpbridge_s->is_inline ) {
			$wpbridge_source_map[ $wpbridge_s->id ] = $wpbridge_s;
		}
	}
	foreach ( PresetSources::get_templates() as $wpbridge_tid => $wpbridge_ttpl ) {
		if ( ! isset( $wpbridge_source_map[ $wpbridge_tid ] ) ) {
			$wpbridge_source_map[ $wpbridge_tid ] = SourceModel::from_array( $wpbridge_ttpl );
		}
	}

	foreach ( $wpbridge_source_map as $wpbridge_sid => $wpbridge_src ) {
		$wpbridge_is_core   = 'wenpai-open' === $wpbridge_sid;
		$wpbridge_is_preset = PresetSources::is_preset_id( (string) $wpbridge_sid );
		$wpbridge_enabled   = $wpbridge_is_core || ! empty( $wpbridge_src->enabled );
		$wpbridge_title_id  = 'wpbridge-src-lbl-' . sanitize_html_class( (string) $wpbridge_sid );
		$wpbridge_sw_id     = 'wpbridge-src-sw-' . sanitize_html_class( (string) $wpbridge_sid );
		$wpbridge_tname     = $wpbridge_type_labels[ $wpbridge_src->type ] ?? $wpbridge_src->type;
		$wpbridge_desc      = $wpbridge_tname . ( '' !== (string) $wpbridge_src->api_url ? ' · ' . $wpbridge_src->api_url : ' · ' . __( '需先点击编辑配置自托管服务地址', 'wpbridge' ) );

		$wpbridge_controls = '<span class="wpbridge-row-controls">';
		if ( '' !== (string) $wpbridge_src->api_url ) {
			$wpbridge_controls .= \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '测试', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-action'    => 'test-source',
						'data-wpbridge-source-id' => (string) $wpbridge_sid,
					],
				]
			);
		}
		if ( ! $wpbridge_is_core ) {
			$wpbridge_controls .= \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '编辑', 'wpbridge' ),
					'href'    => AdminPage::page_url( [ 'action' => 'edit', 'source' => (string) $wpbridge_sid ] ),
					'variant' => 'ghost',
					'size'    => 'sm',
				]
			);
		}
		if ( ! $wpbridge_is_preset ) {
			$wpbridge_controls .= \Wenpai_Admin_UI::button_html(
				[
					'label'   => __( '删除', 'wpbridge' ),
					'variant' => 'ghost',
					'size'    => 'sm',
					'attrs'   => [
						'data-wpbridge-action'    => 'delete-source',
						'data-wpbridge-source-id' => (string) $wpbridge_sid,
					],
				]
			);
		}

		$wpbridge_switch = \Wenpai_Admin_Settings::switch_html(
			[
				'id'         => $wpbridge_sw_id,
				'checked'    => $wpbridge_enabled,
				'disabled'   => $wpbridge_is_core,
				'labelledby' => $wpbridge_title_id,
			]
		);
		if ( ! $wpbridge_is_core ) {
			$wpbridge_switch = str_replace(
				'class="wenpai-switch__input"',
				'class="wenpai-switch__input" data-wpbridge-action="toggle-source" data-wpbridge-source-id="' . esc_attr( (string) $wpbridge_sid ) . '"',
				$wpbridge_switch
			);
		}
		$wpbridge_controls .= $wpbridge_switch . '</span>';

		\Wenpai_Admin_UI::row(
			[
				'icon'         => $wpbridge_is_core ? 'shield-check' : 'cloud',
				'title'        => (string) $wpbridge_src->name,
				'title_id'     => $wpbridge_title_id,
				'desc'         => $wpbridge_desc,
				'desc_is_url'  => true,
				'pill'         => [
					'text'  => $wpbridge_is_core ? __( '核心必选', 'wpbridge' ) : ( $wpbridge_enabled ? __( '已启用', 'wpbridge' ) : __( '未启用', 'wpbridge' ) ),
					'state' => $wpbridge_enabled ? 'ok' : 'mute',
				],
				'control_html' => $wpbridge_controls,
			]
		);
	}

	\Wenpai_Admin_UI::card_close();
	?>
</div>
