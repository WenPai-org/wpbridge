/**
 * WPBridge 版本锁定与更新日志模块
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
     * 版本锁定管理
     */
    var VersionLock = {
        init: function() {
            var self = this;

            // 锁定类型选择变化
            $(document).on('change', '.wpbridge-lock-type-select', function() {
                var $select = $(this);
                var $btn = $select.siblings('.wpbridge-lock-version');

                if ($select.val()) {
                    $btn.show();
                } else {
                    $btn.hide();
                }
            });

            // 锁定版本
            $(document).on('click', '.wpbridge-lock-version', function() {
                var $btn = $(this);
                var $controls = $btn.closest('.wpbridge-version-lock-controls');
                var itemKey = $controls.data('item-key');
                var currentVersion = $controls.data('current-version');
                var lockType = $controls.find('.wpbridge-lock-type-select').val();

                if (!lockType) {
                    return;
                }

                self.lockVersion($btn, itemKey, lockType, currentVersion);
            });

            // 解锁版本
            $(document).on('click', '.wpbridge-unlock-version', function() {
                var $btn = $(this);
                var itemKey = $btn.data('item-key');

                Modal.confirm({
                    title: wpbridge.i18n.unlock_version_title || '解锁版本',
                    message: wpbridge.i18n.confirm_unlock || '确定要解锁此版本吗？',
                    type: 'warning',
                    confirmText: wpbridge.i18n.unlock_btn || '解锁',
                    onConfirm: function() {
                        self.unlockVersion($btn, itemKey);
                    }
                });
            });
        },

        lockVersion: function($btn, itemKey, lockType, version) {
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="dashicons dashicons-update wpbridge-spin"></span>');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_lock_version',
                    nonce: wpbridge.nonce,
                    item_key: itemKey,
                    lock_type: lockType,
                    version: version
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message || wpbridge.i18n.version_locked);
                        setTimeout(function() {
                            location.reload();
                        }, 1000);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        unlockVersion: function($btn, itemKey) {
            var originalHtml = $btn.html();

            $btn.prop('disabled', true).html('<span class="dashicons dashicons-update wpbridge-spin"></span>');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_unlock_version',
                    nonce: wpbridge.nonce,
                    item_key: itemKey
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message || wpbridge.i18n.version_unlocked);
                        setTimeout(function() {
                            location.reload();
                        }, 1000);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        }
    };

    /**
     * 更新日志模块
     */
    var Changelog = {
        modal: null,

        init: function() {
            var self = this;

            // 查看更新日志按钮
            $(document).on('click', '.wpbridge-view-changelog', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var slug = $btn.data('slug');
                var type = $btn.data('type') || 'plugin';
                var sourceType = $btn.data('source-type') || 'wporg';
                var sourceUrl = $btn.data('source-url') || '';

                self.showChangelog(slug, type, sourceType, sourceUrl);
            });

            // 关闭模态框
            $(document).on('click', '.wpbridge-modal-close, .wpbridge-modal-overlay', function() {
                self.closeModal();
            });

            // ESC 关闭
            $(document).on('keydown', function(e) {
                if (e.key === 'Escape' && self.modal) {
                    self.closeModal();
                }
            });
        },

        showChangelog: function(slug, type, sourceType, sourceUrl) {
            var self = this;

            // 创建模态框
            this.createModal(slug);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_get_changelog',
                    nonce: wpbridge.nonce,
                    slug: slug,
                    type: type,
                    source_type: sourceType,
                    source_url: sourceUrl
                },
                success: function(response) {
                    if (response.success) {
                        self.renderChangelog(response.data);
                    } else {
                        self.renderError(response.data.message || wpbridge.i18n.changelog_error);
                    }
                },
                error: function(jqXHR, textStatus) {
                    self.renderError(wpbridge.i18n.changelog_error || '获取更新日志失败');
                }
            });
        },

        createModal: function(slug) {
            // 移除已有模态框
            this.closeModal();

            var html = '<div class="wpbridge-modal-overlay"></div>' +
                '<div class="wpbridge-modal wpbridge-changelog-modal">' +
                    '<div class="wpbridge-modal-header">' +
                        '<h3 class="wpbridge-modal-title">' +
                            '<span class="dashicons dashicons-list-view"></span> ' +
                            (wpbridge.i18n.changelog_title || '更新日志') +
                            ' - <span class="wpbridge-changelog-slug"></span>' +
                        '</h3>' +
                        '<button type="button" class="wpbridge-modal-close">' +
                            '<span class="dashicons dashicons-no-alt"></span>' +
                        '</button>' +
                    '</div>' +
                    '<div class="wpbridge-modal-body">' +
                        '<div class="wpbridge-changelog-loading">' +
                            '<span class="dashicons dashicons-update wpbridge-spin"></span> ' +
                            (wpbridge.i18n.loading || '加载中...') +
                        '</div>' +
                    '</div>' +
                '</div>';

            this.modal = $(html).appendTo('body');
            this.modal.find('.wpbridge-changelog-slug').text(slug);
            $('body').addClass('wpbridge-modal-open');
        },

        renderChangelog: function(data) {
            if (!this.modal) return;

            var html = '<div class="wpbridge-changelog-content">';

            // 头部信息
            html += '<div class="wpbridge-changelog-header">';
            html += '<div class="wpbridge-changelog-meta">';
            if (data.name) {
                html += '<span class="wpbridge-changelog-name">' + escapeHtml(data.name) + '</span>';
            }
            if (data.version) {
                html += '<span class="wpbridge-badge wpbridge-badge-info">v' + escapeHtml(data.version) + '</span>';
            }
            if (data.source) {
                html += '<span class="wpbridge-badge wpbridge-badge-secondary">' + escapeHtml(data.source) + '</span>';
            }
            html += '</div>';
            if (data.last_updated) {
                html += '<div class="wpbridge-changelog-updated">' +
                    (wpbridge.i18n.last_updated || '最后更新') + ': ' +
                    escapeHtml(data.last_updated) +
                '</div>';
            }
            html += '</div>';

            // 版本列表（如果有）
            if (data.versions && data.versions.length > 0) {
                html += '<div class="wpbridge-changelog-versions">';
                html += '<strong>' + (wpbridge.i18n.recent_versions || '最近版本') + ':</strong> ';
                html += data.versions.slice(0, 5).map(function(v) {
                    return '<span class="wpbridge-version-tag">' + escapeHtml(v) + '</span>';
                }, this).join(' ');
                html += '</div>';
            }

            // 更新日志内容
            html += '<div class="wpbridge-changelog-body">';
            if (data.changelog_html) {
                html += data.changelog_html;
            } else {
                html += '<p class="wpbridge-changelog-empty">' +
                    (wpbridge.i18n.no_changelog || '暂无更新日志') +
                '</p>';
            }
            html += '</div>';

            html += '</div>';

            this.modal.find('.wpbridge-modal-body').html(html);
        },

        renderError: function(message) {
            if (!this.modal) return;

            var html = '<div class="wpbridge-changelog-error">' +
                '<span class="dashicons dashicons-warning"></span> ' +
                escapeHtml(message) +
            '</div>';

            this.modal.find('.wpbridge-modal-body').html(html);
        },

        closeModal: function() {
            if (this.modal) {
                this.modal.remove();
                this.modal = null;
                $('body').removeClass('wpbridge-modal-open');
            }
            $('.wpbridge-modal-overlay').remove();
        }
    };


    A.VersionLock = VersionLock;
    A.Changelog = Changelog;
})(jQuery);
