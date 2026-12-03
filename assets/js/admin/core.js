/**
 * WPBridge 管理界面核心工具与导航模块
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};

    /**
     * 公共工具函数
     */
    function escapeHtml(text) {
        if (!text) return '';
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    /**
     * Toast 通知系统 - 使用 WordPress 原生 notice 样式
     */
    var Toast = {
        container: null,

        init: function() {
            if (!this.container) {
                // 在 wpbridge-content 内部顶部创建通知容器
                this.container = $('<div class="wpbridge-notice-container"></div>');
                // 优先插入到 .wpbridge-content 内部顶部
                var $content = $('.wpbridge-content');
                if ($content.length) {
                    $content.prepend(this.container);
                } else {
                    // 回退：插入到 header 后面
                    $('.wpbridge-header').after(this.container);
                }
            }
        },

        show: function(message, type, duration) {
            this.init();
            type = type || 'info';
            duration = duration || 3000;

            // WordPress 原生 notice 类型映射
            var noticeType = {
                success: 'notice-success',
                error: 'notice-error',
                warning: 'notice-warning',
                info: 'notice-info'
            };

            // 图标映射
            var icons = {
                success: 'dashicons-yes-alt',
                error: 'dashicons-dismiss',
                warning: 'dashicons-warning',
                info: 'dashicons-info'
            };

            var $notice = $('<div class="notice ' + noticeType[type] + ' is-dismissible wpbridge-notice">' +
                '<p><span class="dashicons ' + icons[type] + ' wpbridge-notice-icon"></span><span class="wpbridge-notice-text"></span></p>' +
                '</div>');

            // 使用 .text() 防止 XSS
            $notice.find('.wpbridge-notice-text').text(message);

            this.container.append($notice);

            // 添加 WordPress 原生关闭按钮
            $notice.append('<button type="button" class="notice-dismiss"><span class="screen-reader-text">' + (wpbridge.i18n.close_notice || '关闭此通知') + '</span></button>');

            // 动画显示
            $notice.hide().slideDown(200);

            // 关闭按钮事件
            $notice.find('.notice-dismiss').on('click', function() {
                Toast.hide($notice);
            });

            // 自动关闭
            if (duration > 0) {
                setTimeout(function() {
                    Toast.hide($notice);
                }, duration);
            }

            return $notice;
        },

        hide: function($notice) {
            $notice.slideUp(200, function() {
                $(this).remove();
            });
        },

        success: function(message, duration) {
            return this.show(message, 'success', duration);
        },

        error: function(message, duration) {
            return this.show(message, 'error', duration || 5000);
        },

        warning: function(message, duration) {
            return this.show(message, 'warning', duration);
        },

        info: function(message, duration) {
            return this.show(message, 'info', duration);
        }
    };

    /**
     * AJAX 错误处理 - 提供具体的错误信息
     */
    function ajaxErrorMessage(jqXHR, textStatus) {
        if (textStatus === 'timeout') {
            return wpbridge.i18n.error_timeout || '请求超时，请检查网络后重试';
        }
        if (textStatus === 'abort') {
            return wpbridge.i18n.error_aborted || '请求已取消';
        }
        if (!navigator.onLine) {
            return wpbridge.i18n.error_offline || '网络已断开，请检查网络连接';
        }
        if (jqXHR && jqXHR.status) {
            if (jqXHR.status === 403) {
                return wpbridge.i18n.error_forbidden || '权限不足，请刷新页面后重试';
            }
            if (jqXHR.status === 500) {
                return wpbridge.i18n.error_server || '服务器错误，请稍后重试';
            }
            if (jqXHR.status === 0) {
                return wpbridge.i18n.error_network || '无法连接服务器，请检查网络';
            }
            return (wpbridge.i18n.failed || '操作失败') + ' (' + jqXHR.status + ')';
        }
        return wpbridge.i18n.failed || '操作失败';
    }


    /**
     * Tab 导航
     */
    var Tabs = {
        init: function() {
            var self = this;

            // 点击 Tab
            $(document).on('click', '.wpbridge-tab', function(e) {
                e.preventDefault();
                var tabId = $(this).data('tab');
                self.switchTo(tabId);
            });

            // 从 URL hash 恢复 Tab
            var hash = window.location.hash.replace('#', '');
            if (hash && $('.wpbridge-tab[data-tab="' + hash + '"]').length) {
                this.switchTo(hash);
            }
        },

        switchTo: function(tabId) {
            // 更新 Tab 导航
            $('.wpbridge-tab').removeClass('wpbridge-tab-active');
            $('.wpbridge-tab[data-tab="' + tabId + '"]').addClass('wpbridge-tab-active');

            // 更新 Tab 内容
            $('.wpbridge-tab-pane').removeClass('wpbridge-tab-pane-active');
            $('#' + tabId).addClass('wpbridge-tab-pane-active');

            // 更新 URL hash
            if (history.pushState) {
                history.pushState(null, null, '#' + tabId);
            } else {
                window.location.hash = tabId;
            }
        }
    };


    A.escapeHtml = escapeHtml;
    A.Toast = Toast;
    A.ajaxErrorMessage = ajaxErrorMessage;
    A.Tabs = Tabs;
})(jQuery);
