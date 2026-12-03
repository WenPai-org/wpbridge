/**
 * WPBridge 供应商管理操作模块（预设供应商、Bridge API、删除与测试）
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};
    var Toast = A.Toast;
    var Modal = A.Modal;
    var ajaxErrorMessage = A.ajaxErrorMessage;

    var VendorsActions = {
        bindEvents: function() {
            var self = this;

            // 预设供应商 - 激活按钮
            $(document).on('click', '.wpbridge-activate-preset-btn', function() {
                var presetId = $(this).closest('.wpbridge-vendor-preset-card').data('preset-id');
                self.showPresetModal(presetId);
            });

            // 预设供应商 - 保存
            $(document).on('click', '#wpbridge-save-preset', function() {
                self.savePreset();
            });

            // 预设供应商 - 停用
            $(document).on('click', '.wpbridge-deactivate-preset', function() {
                var presetId = $(this).data('preset-id');
                self.deactivatePreset(presetId, $(this));
            });

            // 刷新订阅状态
            $(document).on('click', '.wpbridge-refresh-subscription', function(e) {
                e.preventDefault();
                var $btn = $(this);
                if ($btn.hasClass('is-loading')) return;
                $btn.addClass('is-loading');
                $.ajax({
                    url: wpbridge.ajax_url,
                    method: 'POST',
                    data: {
                        action: 'wpbridge_refresh_subscription',
                        nonce: wpbridge.nonce
                    },
                    success: function(response) {
                        if (response.success && response.data && response.data.subscription) {
                            var sub = response.data.subscription;
                            var label = sub.label || sub.plan || 'free';
                            var isFree = sub.plan === 'free';
                            $btn.siblings('.wpbridge-subscription-badge')
                                .text(label)
                                .toggleClass('is-free', isFree);
                            Toast.success(wpbridge.i18n.subscriptionRefreshed || '订阅状态已刷新');
                        }
                    },
                    error: function(jqXHR, textStatus) {
                        Toast.error(wpbridge.i18n.subscriptionRefreshFailed || '刷新失败');
                    },
                    complete: function() {
                        $btn.removeClass('is-loading');
                    }
                });
            });

            // Bridge API - 添加按钮
            $(document).on('click', '.wpbridge-add-bridge-vendor-btn', function() {
                self.showBridgeVendorModal();
            });

            // Bridge API - 保存
            $(document).on('click', '#wpbridge-save-bridge', function() {
                self.saveBridgeVendor();
            });

            // 删除供应商
            $(document).on('click', '.wpbridge-remove-vendor', function() {
                var vendorId = $(this).data('vendor-id');
                self.removeVendor(vendorId, $(this));
            });

            // 测试供应商
            $(document).on('click', '.wpbridge-test-vendor', function() {
                var vendorId = $(this).data('vendor-id');
                self.testVendor(vendorId, $(this));
            });

            // 关闭弹窗
            $(document).on('click', '.wpbridge-modal-close, .wpbridge-modal-cancel', function() {
                $(this).closest('.wpbridge-modal').hide();
            });

            // 点击背景关闭弹窗
            $(document).on('click', '.wpbridge-modal', function(e) {
                if ($(e.target).hasClass('wpbridge-modal')) {
                    $(this).hide();
                }
            });
        },

        // === 预设供应商 ===

        showPresetModal: function(presetId) {
            var $card = $('[data-preset-id="' + presetId + '"]');
            var name = $card.find('.wpbridge-vendor-preset-name').text().trim();
            $('#wpbridge-preset-modal-title').text(name + ' — ' + (wpbridge.i18n.activate || '激活'));
            $('#wpbridge-preset-form')[0].reset();
            $('#preset_id').val(presetId);
            $('#wpbridge-preset-modal').show();
        },

        savePreset: function() {
            var $form = $('#wpbridge-preset-form');
            var $btn = $('#wpbridge-save-preset');

            var data = {
                action: 'wpbridge_activate_preset',
                nonce: wpbridge.nonce,
                preset_id: $form.find('#preset_id').val(),
                email: $form.find('#preset_email').val(),
                license_key: $form.find('#preset_license_key').val()
            };

            if (!data.email || !data.license_key) {
                Toast.error(wpbridge.i18n.fill_required || '请填写必填字段');
                return;
            }

            $btn.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: data,
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                        $('#wpbridge-preset-modal').hide();
                        location.reload();
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $btn.prop('disabled', false);
                }
            });
        },

        deactivatePreset: function(presetId, $btn) {
            Modal.confirm({
                title: wpbridge.i18n.deactivate_preset_title || '停用供应商',
                message: wpbridge.i18n.confirm_deactivate_preset || '确定要停用此预设供应商吗？',
                type: 'warning',
                confirmText: wpbridge.i18n.deactivate_btn || '停用',
                onConfirm: function() {
                    $btn.prop('disabled', true);

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_deactivate_preset',
                            nonce: wpbridge.nonce,
                            preset_id: presetId
                        },
                        success: function(response) {
                            if (response.success) {
                                Toast.success(response.data.message);
                                location.reload();
                            } else {
                                Toast.error(response.data.message || wpbridge.i18n.failed);
                                $btn.prop('disabled', false);
                            }
                        },
                        error: function(jqXHR, textStatus) {
                            Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                            $btn.prop('disabled', false);
                        }
                    });
                }
            });
        },

        // === Bridge API ===

        showBridgeVendorModal: function() {
            $('#wpbridge-bridge-form')[0].reset();
            $('#wpbridge-bridge-modal').show();
        },

        saveBridgeVendor: function() {
            var $form = $('#wpbridge-bridge-form');
            var $btn = $('#wpbridge-save-bridge');

            var data = {
                action: 'wpbridge_add_bridge_vendor',
                nonce: wpbridge.nonce,
                name: $form.find('#bridge_name').val(),
                api_url: $form.find('#bridge_api_url').val(),
                api_key: $form.find('#bridge_api_key').val()
            };

            if (!data.api_url || !data.api_key) {
                Toast.error(wpbridge.i18n.fill_required || '请填写必填字段');
                return;
            }

            $btn.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: data,
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                        $('#wpbridge-bridge-modal').hide();
                        location.reload();
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $btn.prop('disabled', false);
                }
            });
        },

        // === 现有供应商操作 ===

        removeVendor: function(vendorId, $btn) {
            Modal.confirm({
                title: wpbridge.i18n.remove_vendor_title || '删除供应商',
                message: wpbridge.i18n.confirm_remove_vendor || '确定要删除此供应商吗？',
                type: 'warning',
                confirmText: wpbridge.i18n.delete_btn || '删除',
                onConfirm: function() {
                    $btn.prop('disabled', true);

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_remove_vendor',
                            nonce: wpbridge.nonce,
                            vendor_id: vendorId
                        },
                        success: function(response) {
                            if (response.success) {
                                Toast.success(response.data.message);
                                $btn.closest('tr').fadeOut(function() {
                                    $(this).remove();
                                });
                            } else {
                                Toast.error(response.data.message || wpbridge.i18n.failed);
                                $btn.prop('disabled', false);
                            }
                        },
                        error: function(jqXHR, textStatus) {
                            Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                            $btn.prop('disabled', false);
                        }
                    });
                }
            });
        },

        testVendor: function(vendorId, $btn) {
            var originalText = $btn.text();
            $btn.prop('disabled', true).text(wpbridge.i18n.testing || '测试中...');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_test_vendor',
                    nonce: wpbridge.nonce,
                    vendor_id: vendorId
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $btn.prop('disabled', false).text(originalText);
                }
            });
        }
    };

    /**
     * 初始化
     */

    A.VendorsActions = VendorsActions;
})(jQuery);
