/**
 * WPBridge URL 自动推断与快速设置模块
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
     * URL 自动推断模块 (P1)
     */
    var UrlInference = {
        patterns: {
            'github.com': {
                type: 'github',
                extract: /github\.com\/([^\/]+\/[^\/]+)/,
                namePrefix: 'GitHub: '
            },
            'gitlab.com': {
                type: 'gitlab',
                extract: /gitlab\.com\/([^\/]+\/[^\/]+)/,
                namePrefix: 'GitLab: '
            },
            'gitee.com': {
                type: 'gitee',
                extract: /gitee\.com\/([^\/]+\/[^\/]+)/,
                namePrefix: 'Gitee: '
            },
            'api.wordpress.org': {
                type: 'json',
                namePrefix: 'WordPress.org: '
            },
            'wpmirror.com': {
                type: 'json',
                namePrefix: '文派镜像: '
            }
        },

        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // 监听 URL 输入变化
            $(document).on('blur', 'input[name="api_url"]', function() {
                self.inferFromUrl($(this).val());
            });
        },

        inferFromUrl: function(url) {
            if (!url) return;

            var result = this.parseUrl(url);
            if (!result) return;

            // 自动填充类型
            var $typeSelect = $('select[name="type"]');
            if ($typeSelect.length && !$typeSelect.data('user-changed')) {
                $typeSelect.val(result.type);
            }

            // 自动填充名称（如果为空）
            var $nameInput = $('input[name="name"]');
            if ($nameInput.length && !$nameInput.val()) {
                $nameInput.val(result.name);
            }
        },

        parseUrl: function(url) {
            try {
                var urlObj = new URL(url);
                var hostname = urlObj.hostname;

                for (var domain in this.patterns) {
                    // 精确匹配域名（防止 fakegithub.com 匹配 github.com）
                    if (hostname === domain || hostname.endsWith('.' + domain)) {
                        var pattern = this.patterns[domain];
                        var name = pattern.namePrefix || '';

                        if (pattern.extract) {
                            var match = url.match(pattern.extract);
                            if (match && match[1]) {
                                name += match[1];
                            }
                        } else {
                            name += hostname;
                        }

                        return {
                            type: pattern.type,
                            name: name
                        };
                    }
                }

                // 默认为 JSON 类型
                if (url.indexOf('.json') !== -1) {
                    return {
                        type: 'json',
                        name: hostname
                    };
                }

                return {
                    type: 'json',
                    name: hostname
                };
            } catch (e) {
                return null;
            }
        }
    };

    /**
     * 快速设置模块 (P1) - 内联折叠面板设计
     */
    var QuickSetup = {
        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // 展开/折叠配置面板
            $(document).on('click', '.wpbridge-project-expand', function(e) {
                e.preventDefault();
                var itemKey = $(this).data('item-key');
                self.togglePanel(itemKey, $(this));
            });

            // 保存按钮 - 保存自定义源
            $(document).on('click', '.wpbridge-save-inline', function(e) {
                e.preventDefault();
                var itemKey = $(this).data('item-key');
                self.saveCustomSource(itemKey, $(this));
            });

            // 重置为默认
            $(document).on('click', '.wpbridge-reset-default', function(e) {
                e.preventDefault();
                var itemKey = $(this).data('item-key');
                self.setMode(itemKey, 'default', $(this));
            });

            // 禁用更新
            $(document).on('click', '.wpbridge-disable-update', function(e) {
                e.preventDefault();
                var itemKey = $(this).data('item-key');
                self.setMode(itemKey, 'disabled', $(this));
            });

            // 启用更新
            $(document).on('click', '.wpbridge-enable-update', function(e) {
                e.preventDefault();
                var itemKey = $(this).data('item-key');
                self.setMode(itemKey, 'default', $(this));
            });
        },

        togglePanel: function(itemKey, $button) {
            var $item = $button.closest('.wpbridge-project-item');
            var $panel = $item.find('.wpbridge-project-config-panel');

            if ($panel.is(':visible')) {
                $panel.slideUp(200);
                $item.removeClass('is-expanded');
            } else {
                // 关闭其他打开的面板
                $('.wpbridge-project-item.is-expanded').each(function() {
                    $(this).find('.wpbridge-project-config-panel').slideUp(200);
                    $(this).removeClass('is-expanded');
                });

                $panel.slideDown(200);
                $item.addClass('is-expanded');
            }
        },

        closePanel: function(itemKey) {
            var $item = $('.wpbridge-project-item').has('[data-item-key="' + itemKey + '"]').first();
            var $panel = $item.find('.wpbridge-project-config-panel');

            $panel.slideUp(200);
            $item.removeClass('is-expanded');

            // 清空输入
            $panel.find('input').val('');
        },

        // 设置模式（默认/禁用）
        setMode: function(itemKey, mode, $button) {
            $button.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_save_item_config',
                    nonce: wpbridge.nonce,
                    item_key: itemKey,
                    mode: mode
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                        location.reload();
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
        },

        // 保存自定义源
        saveCustomSource: function(itemKey, $button) {
            var $item = $button.closest('.wpbridge-project-item');
            var $panel = $item.find('.wpbridge-project-config-panel');
            var url = $panel.find('.wpbridge-inline-url').val();
            var token = $panel.find('.wpbridge-inline-token').val();

            if (!url) {
                Toast.error(wpbridge.i18n.enter_url || '请输入更新地址');
                return;
            }

            // 推断源类型和名称
            var inferred = UrlInference.parseUrl(url);
            if (!inferred) {
                Toast.error(wpbridge.i18n.invalid_url || '无效的 URL');
                return;
            }

            $button.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_save_item_config',
                    nonce: wpbridge.nonce,
                    item_key: itemKey,
                    mode: 'custom',
                    url: url,
                    type: inferred.type,
                    name: inferred.name,
                    token: token
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                        location.reload();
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


    A.UrlInference = UrlInference;
    A.QuickSetup = QuickSetup;
})(jQuery);
