/**
 * WPBridge 更新源、API Key 与日志管理模块
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};
    var escapeHtml = A.escapeHtml;
    var Toast = A.Toast;
    var Modal = A.Modal;
    var ajaxErrorMessage = A.ajaxErrorMessage;

    /**
     * 更新源管理
     */
    var Sources = {
        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // 切换源状态
            $(document).on('change', '.wpbridge-toggle-source', function() {
                self.toggleSource($(this));
            });

            // 测试源连通性
            $(document).on('click', '.wpbridge-test-source', function() {
                self.testSource($(this));
            });

            // 删除源
            $(document).on('click', '.wpbridge-delete-source', function() {
                self.deleteSource($(this));
            });

            // 清除缓存
            $(document).on('click', '.wpbridge-clear-cache', function() {
                self.clearCache($(this));
            });

            // 调试模式 toggle → 同步 hidden 字段 + 提交表单
            $(document).on('change', '.wpbridge-toggle-debug', function() {
                var enabled = $(this).is(':checked') ? '1' : '0';
                $('#wpbridge-debug-hidden').val(enabled);
                $('.wpbridge-settings-form').submit();
            });

            // 添加更新源：展开/收起
            $(document).on('click', '#wpbridge-show-add-source', function() {
                $('#wpbridge-add-source-form').slideDown(200);
                $('#wpbridge-new-source-url').focus();
                $(this).hide();
            });

            $(document).on('click', '#wpbridge-cancel-add-source', function() {
                $('#wpbridge-add-source-form').slideUp(200);
                $('#wpbridge-new-source-url').val('');
                $('#wpbridge-new-source-token').val('');
                $('#wpbridge-show-add-source').show();
            });

            // 添加更新源：提交
            $(document).on('click', '#wpbridge-submit-source', function() {
                var $btn = $(this);
                var url = $('#wpbridge-new-source-url').val().trim();
                var token = $('#wpbridge-new-source-token').val().trim();

                if (!url) {
                    Toast.error(wpbridge.i18n.url_required || '请输入更新源地址');
                    return;
                }

                $btn.prop('disabled', true).text(wpbridge.i18n.saving || '添加中...');

                $.ajax({
                    url: wpbridge.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'wpbridge_add_source',
                        nonce: wpbridge.nonce,
                        api_url: url,
                        auth_token: token
                    },
                    success: function(response) {
                        if (response.success) {
                            Toast.success(response.data.message);
                            // 刷新页面显示新源
                            location.reload();
                        } else {
                            Toast.error(response.data.message || wpbridge.i18n.failed);
                        }
                    },
                    error: function(jqXHR, textStatus) {
                        Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    },
                    complete: function() {
                        $btn.prop('disabled', false).text('添加');
                    }
                });
            });

            // 回车提交
            $(document).on('keypress', '#wpbridge-new-source-url, #wpbridge-new-source-token', function(e) {
                if (e.which === 13) {
                    e.preventDefault();
                    $('#wpbridge-submit-source').click();
                }
            });
        },

        toggleSource: function($toggle) {
            var sourceId = $toggle.data('source-id');
            var enabled = $toggle.is(':checked');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_toggle_source',
                    nonce: wpbridge.nonce,
                    source_id: sourceId,
                    enabled: enabled ? 1 : 0
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(enabled ? wpbridge.i18n.enabled : wpbridge.i18n.disabled);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                        $toggle.prop('checked', !enabled);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    $toggle.prop('checked', !enabled);
                }
            });
        },

        testSource: function($button) {
            var sourceId = $button.data('source-id');
            var $card = $button.closest('.wpbridge-source-card');

            // 显示加载状态
            $button.prop('disabled', true);
            $button.find('.dashicons').removeClass('dashicons-admin-site-alt3').addClass('dashicons-update wpbridge-spin');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_test_source',
                    nonce: wpbridge.nonce,
                    source_id: sourceId
                },
                success: function(response) {
                    if (response.success) {
                        var status = response.data.status;
                        var time = response.data.response_time;

                        // 更新状态徽章
                        var $body = $card.find('.wpbridge-source-card-body');
                        $body.find('.wpbridge-badge-status').remove();

                        var statusLabels = {
                            healthy: wpbridge.i18n.healthy || '正常',
                            degraded: wpbridge.i18n.degraded || '降级',
                            failed: wpbridge.i18n.failed_status || '失败'
                        };

                        $body.append(
                            '<span class="wpbridge-badge wpbridge-badge-status ' + status + '">' +
                            statusLabels[status] + ' (' + time + 'ms)' +
                            '</span>'
                        );

                        if (status === 'healthy') {
                            Toast.success(wpbridge.i18n.test_success + ' (' + time + 'ms)');
                        } else {
                            Toast.warning(response.data.error || wpbridge.i18n.test_degraded);
                        }
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $button.prop('disabled', false);
                    $button.find('.dashicons').removeClass('dashicons-update wpbridge-spin').addClass('dashicons-admin-site-alt3');
                }
            });
        },

        deleteSource: function($button) {
            var sourceId = $button.data('source-id');

            Modal.confirm({
                title: wpbridge.i18n.confirm_delete_title || '删除更新源',
                message: wpbridge.i18n.confirm_delete || '确定要删除这个更新源吗？',
                type: 'danger',
                confirmText: wpbridge.i18n.delete_btn || '删除',
                onConfirm: function() {
                    $('#wpbridge-delete-source-id').val(sourceId);
                    $('#wpbridge-delete-form').submit();
                }
            });
        },

        clearCache: function($button) {
            $button.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_clear_cache',
                    nonce: wpbridge.nonce
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message || wpbridge.i18n.cache_cleared);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $button.prop('disabled', false);
                }
            });
        }
    };

    /**
     * API Key 管理
     */
    var ApiKeys = {
        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // 生成新 Key
            $(document).on('click', '.wpbridge-generate-api-key', function() {
                self.generateKey($(this));
            });

            // 撤销 Key
            $(document).on('click', '.wpbridge-revoke-api-key', function() {
                self.revokeKey($(this));
            });
        },

        generateKey: function($button) {
            Modal.prompt({
                title: wpbridge.i18n.generate_api_key || '生成 API Key',
                message: wpbridge.i18n.enter_key_name || '请输入 API Key 名称：',
                placeholder: wpbridge.i18n.key_name_placeholder || '例如：我的应用',
                validate: function(value) {
                    if (!value) {
                        return wpbridge.i18n.key_name_required || '请输入名称';
                    }
                    return true;
                },
                onConfirm: function(keyName) {
                    $button.prop('disabled', true);

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_generate_api_key',
                            nonce: wpbridge.nonce,
                            key_name: keyName
                        },
                        success: function(response) {
                            if (response.success) {
                                // 显示新生成的 Key（使用模态框）
                                Modal.alert({
                                    title: wpbridge.i18n.key_generated_title || 'API Key 已生成',
                                    message: '<p>' + (wpbridge.i18n.key_generated || 'API Key 已生成，请妥善保存：') + '</p>' +
                                        '<p class="wpbridge-key-warning"><span class="dashicons dashicons-warning"></span> ' +
                                        (wpbridge.i18n.key_warning || '此 Key 只会显示一次，请立即复制保存。') + '</p>',
                                    copyable: true,
                                    copyText: response.data.api_key,
                                    onConfirm: function() {
                                        location.reload();
                                    }
                                });
                            } else {
                                Toast.error(response.data.message || wpbridge.i18n.failed);
                            }
                        },
                        error: function(jqXHR, textStatus) {
                            Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                        },
                        complete: function() {
                            $button.prop('disabled', false);
                        }
                    });
                }
            });
        },

        revokeKey: function($button) {
            var keyId = $button.data('key-id');
            var keyName = $button.closest('.wpbridge-settings-row').find('.wpbridge-key-name').text() || 'API Key';

            Modal.confirm({
                title: wpbridge.i18n.revoke_key_title || '撤销 API Key',
                message: (wpbridge.i18n.confirm_revoke || '确定要撤销此 API Key 吗？') + '\n\n' + keyName,
                type: 'danger',
                confirmText: wpbridge.i18n.revoke_btn || '撤销',
                onConfirm: function() {
                    $button.prop('disabled', true);

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_revoke_api_key',
                            nonce: wpbridge.nonce,
                            key_id: keyId
                        },
                        success: function(response) {
                            if (response.success) {
                                Toast.success(wpbridge.i18n.key_revoked || 'API Key 已撤销');
                                $button.closest('.wpbridge-settings-row').fadeOut(function() {
                                    $(this).remove();
                                });
                            } else {
                                Toast.error(response.data.message || wpbridge.i18n.failed);
                                $button.prop('disabled', false);
                            }
                        },
                        error: function(jqXHR, textStatus) {
                            Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                            $button.prop('disabled', false);
                        }
                    });
                }
            });
        }
    };

    /**
     * 日志管理
     */
    var Logs = {
        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            $(document).on('click', '.wpbridge-clear-logs', function() {
                self.clearLogs($(this));
            });
        },

        clearLogs: function($button) {
            Modal.confirm({
                title: wpbridge.i18n.clear_logs_title || '清除日志',
                message: wpbridge.i18n.confirm_clear_logs || '确定要清除所有日志吗？',
                type: 'warning',
                confirmText: wpbridge.i18n.clear_btn || '清除',
                onConfirm: function() {
                    $button.prop('disabled', true);

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_clear_logs',
                            nonce: wpbridge.nonce
                        },
                        success: function(response) {
                            if (response.success) {
                                Toast.success(wpbridge.i18n.logs_cleared || '日志已清除');
                                $('.wpbridge-logs-list').html(
                                    '<div class="wpbridge-logs-empty">' +
                                    '<span class="dashicons dashicons-media-text" style="font-size: 32px; width: 32px; height: 32px; color: var(--wpbridge-gray-300);"></span>' +
                                    '<p>' + (wpbridge.i18n.no_logs || '暂无日志记录') + '</p>' +
                                    '</div>'
                                );
                            } else {
                                Toast.error(response.data.message || wpbridge.i18n.failed);
                            }
                        },
                        error: function(jqXHR, textStatus) {
                            Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                        },
                        complete: function() {
                            $button.prop('disabled', false);
                        }
                    });
                }
            });
        }
    };


    A.Sources = Sources;
    A.ApiKeys = ApiKeys;
    A.Logs = Logs;
})(jQuery);
