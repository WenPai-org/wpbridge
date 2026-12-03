/**
 * WPBridge 管理界面脚本入口
 *
 * 基于 WPMind 设计系统
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};
    var Toast = A.Toast;
    var ajaxErrorMessage = A.ajaxErrorMessage;

    /**
     * 供应商管理模块（插件列表筛选、安装、接管更新与批量勾选）
     */
    var Vendors = {
        init: function() {
            if (A.VendorsActions) {
                A.VendorsActions.bindEvents();
            }
            this.bindEvents();
        },

        bindEvents: function() {
            // 可用插件 - 来源筛选
            $(document).on('click', '.wpbridge-plugin-filter-tab', function() {
                var $tab = $(this);
                var filter = $tab.data('filter');
                var $list = $('.wpbridge-plugin-list');
                $tab.addClass('is-active').siblings().removeClass('is-active');
                // 筛选时展开全部（隐藏"显示更多"）
                $list.addClass('is-expanded');
                $('.wpbridge-plugin-list-more').addClass('is-hidden');
                if (filter === 'all') {
                    $('.wpbridge-plugin-list-item').removeClass('is-hidden');
                    // 恢复截断状态
                    if ($('.wpbridge-plugin-list-item.is-overflow').length > 0) {
                        $list.removeClass('is-expanded');
                        $('.wpbridge-plugin-list-more').removeClass('is-hidden');
                    }
                } else {
                    $('.wpbridge-plugin-list-item').each(function() {
                        $(this).toggleClass('is-hidden', $(this).data('group') !== filter);
                    });
                }
                // 排序：已接管 > 已安装 > 其他
                var $items = $list.children('.wpbridge-plugin-list-item').detach();
                $items.sort(function(a, b) {
                    var scoreA = $(a).find('.wpbridge-plugin-list-bound').length ? 2 : ($(a).find('.wpbridge-plugin-list-installed').length ? 1 : 0);
                    var scoreB = $(b).find('.wpbridge-plugin-list-bound').length ? 2 : ($(b).find('.wpbridge-plugin-list-installed').length ? 1 : 0);
                    return scoreB - scoreA;
                });
                $list.prepend($items);
            });

            // 可用插件 - 显示更多
            $(document).on('click', '.wpbridge-show-more-plugins', function() {
                $('.wpbridge-plugin-list').addClass('is-expanded');
                $(this).closest('.wpbridge-plugin-list-more').addClass('is-hidden');
            });

            // 可用插件 - 安装
            $(document).on('click', '.wpbridge-install-plugin', function(e) {
                e.preventDefault();
                var $btn = $(this);
                if ($btn.hasClass('is-installing')) return;

                var slug = $btn.data('slug');
                var vendorId = $btn.data('vendor-id') || '';

                $btn.addClass('is-installing');
                $btn.html('<span class="dashicons dashicons-update"></span> 安装中…');

                $.ajax({
                    url: wpbridge.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'wpbridge_install_plugin',
                        nonce: wpbridge.nonce,
                        plugin_slug: slug,
                        vendor_id: vendorId
                    },
                    timeout: 300000,
                    success: function(response) {
                        if (response.success) {
                            Toast.success(response.data.message);
                            var $item = $btn.closest('.wpbridge-plugin-list-item');
                            var $main = $btn.closest('.wpbridge-plugin-list-main');

                            // 移除安装按钮，替换为"已安装"标签
                            $btn.remove();
                            if (!$main.find('.wpbridge-plugin-list-installed').length && !$main.find('.wpbridge-plugin-list-bound').length) {
                                $main.find('.wpbridge-plugin-list-version').length
                                    ? $main.find('.wpbridge-plugin-list-version').after('<span class="wpbridge-plugin-list-installed">已安装</span>')
                                    : $main.find('.wpbridge-plugin-list-name').after('<span class="wpbridge-plugin-list-installed">已安装</span>');
                            }

                            // 插入接管更新 toggle（如果有 vendor_id）
                            if (vendorId) {
                                var toggleHtml = '<label class="wpbridge-vendor-update-toggle" title="接管更新">'
                                    + '<input type="checkbox" class="wpbridge-bind-vendor-update"'
                                    + ' data-slug="' + slug + '"'
                                    + ' data-vendor-id="' + vendorId + '"'
                                    + ' data-item-type="plugin">'
                                    + '<span class="wpbridge-toggle-track"></span>'
                                    + '<span class="wpbridge-vendor-toggle-label">接管更新</span>'
                                    + '</label>';
                                $main.find('.wpbridge-plugin-list-actions').prepend(toggleHtml);

                                // 插入批量 checkbox
                                if (!$main.find('.wpbridge-bulk-check').length) {
                                    $main.prepend($('<input type="checkbox" class="wpbridge-bulk-check"'
                                        + ' data-slug="' + slug + '"'
                                        + ' data-vendor-id="' + vendorId + '"'
                                        + ' data-item-type="plugin" data-bound="0">')
                                        .attr('aria-label', '选择 ' + $.trim($main.find('.wpbridge-plugin-list-name').first().text())));
                                }
                            }
                        } else {
                            Toast.error(response.data.message || '安装失败');
                            $btn.removeClass('is-installing');
                            $btn.html('<span class="dashicons dashicons-download"></span> 安装');
                        }
                    },
                    error: function(jqXHR, textStatus) {
                        Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                        $btn.removeClass('is-installing');
                        $btn.html('<span class="dashicons dashicons-download"></span> 安装');
                    }
                });
            });

            // 接管更新 Toggle
            $(document).on('change', '.wpbridge-bind-vendor-update', function() {
                var $cb = $(this);
                var slug = ($cb.data('slug') || '').toString().toLowerCase();
                var vendorId = $cb.data('vendor-id');
                var itemType = $cb.data('item-type') || 'plugin';
                var enabled = $cb.is(':checked') ? 1 : 0;
                var $main = $cb.closest('.wpbridge-plugin-list-main');
                var $toggle = $cb.closest('.wpbridge-vendor-update-toggle');
                var $label = $toggle.find('.wpbridge-vendor-toggle-label');
                var origLabel = $label.text();

                $cb.prop('disabled', true);
                $toggle.addClass('is-loading');
                $label.text(enabled ? '接管中…' : '取消中…');

                $.ajax({
                    url: wpbridge.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'wpbridge_bind_vendor_update',
                        nonce: wpbridge.nonce,
                        plugin_slug: slug,
                        vendor_id: vendorId,
                        item_type: itemType,
                        enabled: enabled
                    },
                    success: function(response) {
                        if (response.success) {
                            Toast.success(response.data.message);
                            // 切换标签：已安装 ↔ 已接管
                            $main.find('.wpbridge-plugin-list-installed, .wpbridge-plugin-list-bound').remove();
                            if (enabled) {
                                var $after = $main.find('.wpbridge-plugin-list-version');
                                var badge = '<span class="wpbridge-plugin-list-bound">已接管</span>';
                                $after.length ? $after.after(badge) : $main.find('.wpbridge-plugin-list-name').after(badge);
                            } else {
                                var $after = $main.find('.wpbridge-plugin-list-version');
                                var badge = '<span class="wpbridge-plugin-list-installed">已安装</span>';
                                $after.length ? $after.after(badge) : $main.find('.wpbridge-plugin-list-name').after(badge);
                            }
                            // 同步批量 checkbox 的 data-bound
                            $main.find('.wpbridge-bulk-check').data('bound', enabled ? '1' : '0');
                        } else {
                            Toast.error(response.data.message || wpbridge.i18n.failed);
                            $cb.prop('checked', !$cb.is(':checked'));
                        }
                    },
                    error: function(jqXHR, textStatus) {
                        Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                        $cb.prop('checked', !$cb.is(':checked'));
                    },
                    complete: function() {
                        $cb.prop('disabled', false);
                        $toggle.removeClass('is-loading');
                        $label.text(origLabel);
                    }
                });
            });

            // 批量勾选框 — 显示/隐藏批量操作栏
            $(document).on('change', '.wpbridge-bulk-check', function() {
                var $bar = $('.wpbridge-plugin-bulk-bar');
                var checked = $('.wpbridge-bulk-check:checked').length;
                if (checked > 0) {
                    $bar.show();
                    $bar.find('.wpbridge-bulk-count').text(checked + ' 个已选');
                } else {
                    $bar.hide();
                }
            });

            // 全选已安装
            $(document).on('change', '.wpbridge-bulk-check-all', function() {
                var checked = $(this).is(':checked');
                $('.wpbridge-bulk-check').prop('checked', checked).trigger('change');
            });

            // 批量接管更新
            $(document).on('click', '.wpbridge-bulk-bind', function() {
                var $items = $('.wpbridge-bulk-check:checked');
                if (!$items.length) return;
                var $btn = $(this);
                $btn.prop('disabled', true).text('批量接管中…');
                var promises = [];
                $items.each(function() {
                    var $cb = $(this);
                    promises.push($.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_bind_vendor_update',
                            nonce: wpbridge.nonce,
                            plugin_slug: ($cb.data('slug') || '').toString().toLowerCase(),
                            vendor_id: $cb.data('vendor-id'),
                            item_type: $cb.data('item-type') || 'plugin',
                            enabled: 1
                        }
                    }));
                });
                $.when.apply($, promises).always(function() {
                    $btn.prop('disabled', false).text('批量接管更新');
                    Toast.success('批量接管完成');
                    location.reload();
                });
            });

            // 批量取消接管
            $(document).on('click', '.wpbridge-bulk-unbind', function() {
                var $items = $('.wpbridge-bulk-check:checked');
                if (!$items.length) return;
                var $btn = $(this);
                $btn.prop('disabled', true).text('批量取消中…');
                var promises = [];
                $items.each(function() {
                    var $cb = $(this);
                    promises.push($.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: {
                            action: 'wpbridge_bind_vendor_update',
                            nonce: wpbridge.nonce,
                            plugin_slug: ($cb.data('slug') || '').toString().toLowerCase(),
                            vendor_id: $cb.data('vendor-id'),
                            item_type: $cb.data('item-type') || 'plugin',
                            enabled: 0
                        }
                    }));
                });
                $.when.apply($, promises).always(function() {
                    $btn.prop('disabled', false).text('批量取消接管');
                    Toast.success('批量取消完成');
                    location.reload();
                });
            });
        }
    };

    A.Vendors = Vendors;

    /**
     * 初始化
     */
    $(document).ready(function() {
        A.Toast.init();
        A.Tabs.init();
        A.Sources.init();
        A.ApiKeys.init();
        A.Logs.init();
        A.Projects.init();
        A.UrlInference.init();
        A.QuickSetup.init();
        A.Diagnostics.init();
        A.ConfigManager.init();
        A.VersionLock.init();
        A.Changelog.init();
        Vendors.init();
    });

})(jQuery);
