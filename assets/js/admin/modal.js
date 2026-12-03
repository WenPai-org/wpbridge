/**
 * WPBridge 管理界面模态框模块
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};
    var escapeHtml = A.escapeHtml;

    /**
     * 模态框系统 - 替代浏览器原生 confirm/prompt/alert
     */
    var Modal = {
        /**
         * 显示确认对话框
         * @param {Object} options 配置选项
         * @param {string} options.title 标题
         * @param {string} options.message 消息内容
         * @param {string} options.confirmText 确认按钮文字
         * @param {string} options.cancelText 取消按钮文字
         * @param {string} options.type 类型 (info/warning/danger)
         * @param {Function} options.onConfirm 确认回调
         * @param {Function} options.onCancel 取消回调
         */
        confirm: function(options) {
            var defaults = {
                title: wpbridge.i18n.confirm_title || '确认操作',
                message: '',
                confirmText: wpbridge.i18n.confirm_btn || '确定',
                cancelText: wpbridge.i18n.cancel_btn || '取消',
                type: 'warning',
                onConfirm: function() {},
                onCancel: function() {}
            };
            options = $.extend({}, defaults, options);

            var iconClass = {
                info: 'dashicons-info',
                warning: 'dashicons-warning',
                danger: 'dashicons-dismiss'
            };

            var html = '<div class="wpbridge-modal-overlay wpbridge-modal-confirm-overlay"></div>' +
                '<div class="wpbridge-modal wpbridge-modal-confirm wpbridge-modal-' + options.type + '">' +
                    '<div class="wpbridge-modal-header">' +
                        '<h3 class="wpbridge-modal-title">' +
                            '<span class="dashicons ' + (iconClass[options.type] || iconClass.warning) + '"></span> ' +
                            escapeHtml(options.title) +
                        '</h3>' +
                    '</div>' +
                    '<div class="wpbridge-modal-body">' +
                        '<p class="wpbridge-modal-message">' + escapeHtml(options.message) + '</p>' +
                    '</div>' +
                    '<div class="wpbridge-modal-footer">' +
                        '<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-modal-cancel">' +
                            escapeHtml(options.cancelText) +
                        '</button>' +
                        '<button type="button" class="wpbridge-btn wpbridge-btn-' + (options.type === 'danger' ? 'danger' : 'primary') + ' wpbridge-modal-confirm-btn">' +
                            escapeHtml(options.confirmText) +
                        '</button>' +
                    '</div>' +
                '</div>';

            var $modal = $(html).appendTo('body');
            $('body').addClass('wpbridge-modal-open');

            // 绑定事件
            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-confirm-btn').on('click', function() {
                Modal.close($modal);
                options.onConfirm();
            });

            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-cancel').on('click', function() {
                Modal.close($modal);
                options.onCancel();
            });

            $modal.filter('.wpbridge-modal-overlay').on('click', function() {
                Modal.close($modal);
                options.onCancel();
            });

            // ESC 关闭
            $(document).on('keydown.wpbridge-modal', function(e) {
                if (e.key === 'Escape') {
                    Modal.close($modal);
                    options.onCancel();
                }
            });

            // 聚焦确认按钮
            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-confirm-btn').focus();

            return $modal;
        },

        /**
         * 显示输入对话框
         * @param {Object} options 配置选项
         * @param {string} options.title 标题
         * @param {string} options.message 提示消息
         * @param {string} options.placeholder 输入框占位符
         * @param {string} options.defaultValue 默认值
         * @param {string} options.inputType 输入类型 (text/password)
         * @param {string} options.confirmText 确认按钮文字
         * @param {string} options.cancelText 取消按钮文字
         * @param {Function} options.onConfirm 确认回调，参数为输入值
         * @param {Function} options.onCancel 取消回调
         * @param {Function} options.validate 验证函数，返回 true 或错误消息
         */
        prompt: function(options) {
            var defaults = {
                title: wpbridge.i18n.input_title || '请输入',
                message: '',
                placeholder: '',
                defaultValue: '',
                inputType: 'text',
                confirmText: wpbridge.i18n.confirm_btn || '确定',
                cancelText: wpbridge.i18n.cancel_btn || '取消',
                onConfirm: function() {},
                onCancel: function() {},
                validate: function() { return true; }
            };
            options = $.extend({}, defaults, options);

            var html = '<div class="wpbridge-modal-overlay wpbridge-modal-prompt-overlay"></div>' +
                '<div class="wpbridge-modal wpbridge-modal-prompt">' +
                    '<div class="wpbridge-modal-header">' +
                        '<h3 class="wpbridge-modal-title">' +
                            '<span class="dashicons dashicons-edit"></span> ' +
                            escapeHtml(options.title) +
                        '</h3>' +
                    '</div>' +
                    '<div class="wpbridge-modal-body">' +
                        (options.message ? '<p class="wpbridge-modal-message">' + escapeHtml(options.message) + '</p>' : '') +
                        '<input type="' + options.inputType + '" class="wpbridge-form-input wpbridge-modal-input" ' +
                            'placeholder="' + escapeHtml(options.placeholder) + '" ' +
                            'value="' + escapeHtml(options.defaultValue) + '">' +
                        '<p class="wpbridge-modal-error" style="display: none; color: #dc3545; margin-top: 8px;"></p>' +
                    '</div>' +
                    '<div class="wpbridge-modal-footer">' +
                        '<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-modal-cancel">' +
                            escapeHtml(options.cancelText) +
                        '</button>' +
                        '<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-modal-confirm-btn">' +
                            escapeHtml(options.confirmText) +
                        '</button>' +
                    '</div>' +
                '</div>';

            var $modal = $(html).appendTo('body');
            $('body').addClass('wpbridge-modal-open');

            var $input = $modal.filter('.wpbridge-modal').find('.wpbridge-modal-input');
            var $error = $modal.filter('.wpbridge-modal').find('.wpbridge-modal-error');

            var submitValue = function() {
                var value = $input.val().trim();
                var validation = options.validate(value);

                if (validation === true) {
                    Modal.close($modal);
                    options.onConfirm(value);
                } else {
                    $error.text(validation || wpbridge.i18n.invalid_input || '输入无效').show();
                    $input.focus();
                }
            };

            // 绑定事件
            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-confirm-btn').on('click', submitValue);

            $input.on('keydown', function(e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    submitValue();
                }
            });

            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-cancel').on('click', function() {
                Modal.close($modal);
                options.onCancel();
            });

            $modal.filter('.wpbridge-modal-overlay').on('click', function() {
                Modal.close($modal);
                options.onCancel();
            });

            // ESC 关闭
            $(document).on('keydown.wpbridge-modal', function(e) {
                if (e.key === 'Escape') {
                    Modal.close($modal);
                    options.onCancel();
                }
            });

            // 聚焦输入框
            $input.focus().select();

            return $modal;
        },

        /**
         * 显示提示对话框（显示重要信息，需要用户确认）
         * @param {Object} options 配置选项
         * @param {string} options.title 标题
         * @param {string} options.message 消息内容（支持 HTML）
         * @param {boolean} options.copyable 是否可复制
         * @param {string} options.copyText 要复制的文本
         * @param {string} options.confirmText 确认按钮文字
         * @param {Function} options.onConfirm 确认回调
         */
        alert: function(options) {
            var defaults = {
                title: wpbridge.i18n.notice_title || '提示',
                message: '',
                copyable: false,
                copyText: '',
                confirmText: wpbridge.i18n.confirm_btn || '确定',
                onConfirm: function() {}
            };
            options = $.extend({}, defaults, options);

            var copySection = '';
            if (options.copyable && options.copyText) {
                copySection = '<div class="wpbridge-modal-copy-section">' +
                    '<input type="text" class="wpbridge-form-input wpbridge-modal-copy-input" readonly value="' + escapeHtml(options.copyText) + '">' +
                    '<button type="button" class="wpbridge-btn wpbridge-btn-secondary wpbridge-btn-sm wpbridge-modal-copy-btn">' +
                        '<span class="dashicons dashicons-clipboard"></span> ' + (wpbridge.i18n.copy || '复制') +
                    '</button>' +
                '</div>';
            }

            var html = '<div class="wpbridge-modal-overlay wpbridge-modal-alert-overlay"></div>' +
                '<div class="wpbridge-modal wpbridge-modal-alert">' +
                    '<div class="wpbridge-modal-header">' +
                        '<h3 class="wpbridge-modal-title">' +
                            '<span class="dashicons dashicons-info"></span> ' +
                            escapeHtml(options.title) +
                        '</h3>' +
                    '</div>' +
                    '<div class="wpbridge-modal-body">' +
                        '<div class="wpbridge-modal-message">' + options.message + '</div>' +
                        copySection +
                    '</div>' +
                    '<div class="wpbridge-modal-footer">' +
                        '<button type="button" class="wpbridge-btn wpbridge-btn-primary wpbridge-modal-confirm-btn">' +
                            escapeHtml(options.confirmText) +
                        '</button>' +
                    '</div>' +
                '</div>';

            var $modal = $(html).appendTo('body');
            $('body').addClass('wpbridge-modal-open');

            // 复制功能
            if (options.copyable) {
                $modal.filter('.wpbridge-modal').find('.wpbridge-modal-copy-btn').on('click', function() {
                    var $input = $modal.filter('.wpbridge-modal').find('.wpbridge-modal-copy-input');
                    $input.select();
                    document.execCommand('copy');
                    Toast.success(wpbridge.i18n.copied || '已复制到剪贴板');
                });
            }

            // 绑定事件
            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-confirm-btn').on('click', function() {
                Modal.close($modal);
                options.onConfirm();
            });

            // ESC 关闭
            $(document).on('keydown.wpbridge-modal', function(e) {
                if (e.key === 'Escape') {
                    Modal.close($modal);
                    options.onConfirm();
                }
            });

            // 聚焦确认按钮
            $modal.filter('.wpbridge-modal').find('.wpbridge-modal-confirm-btn').focus();

            return $modal;
        },

        /**
         * 关闭模态框
         */
        close: function($modal) {
            $(document).off('keydown.wpbridge-modal');
            $modal.remove();
            $('body').removeClass('wpbridge-modal-open');
        }
    };


    A.Modal = Modal;
})(jQuery);
