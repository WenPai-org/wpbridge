/**
 * WPBridge 项目管理模块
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
     * 项目管理模块 (方案 B)
     */
    var Projects = {
        searchTimeout: null,

        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // 子 Tab 切换
            $(document).on('click', '.wpbridge-subtab', function(e) {
                e.preventDefault();
                var subtab = $(this).data('subtab');
                self.switchSubtab(subtab);
            });

            // 更新源选择
            $(document).on('change', '.wpbridge-source-select', function() {
                self.setItemSource($(this));
            });

            // 全选
            $(document).on('change', '#wpbridge-select-all-plugins', function() {
                $('#wpbridge-plugins-list .wpbridge-project-select').prop('checked', $(this).is(':checked'));
            });

            $(document).on('change', '#wpbridge-select-all-themes', function() {
                $('#wpbridge-themes-list .wpbridge-project-select').prop('checked', $(this).is(':checked'));
            });

            // 批量操作
            $(document).on('click', '#wpbridge-apply-bulk-plugins', function() {
                self.applyBulkAction('plugins');
            });

            $(document).on('click', '#wpbridge-apply-bulk-themes', function() {
                self.applyBulkAction('themes');
            });

            // 批量操作类型变化时显示/隐藏源选择
            $(document).on('change', '#wpbridge-bulk-action-plugins, #wpbridge-bulk-action-themes', function() {
                var type = $(this).attr('id').replace('wpbridge-bulk-action-', '');
                var action = $(this).val();
                if (action === 'set_source') {
                    $('#wpbridge-bulk-source-' + type).show();
                } else {
                    $('#wpbridge-bulk-source-' + type).hide();
                }
            });

            // 搜索（带防抖）
            $(document).on('input', '#wpbridge-search-plugins', function() {
                self.debouncedFilter('plugins', $(this).val());
            });

            $(document).on('input', '#wpbridge-search-themes', function() {
                self.debouncedFilter('themes', $(this).val());
            });

            // P2: 插件类型手动标记
            $(document).on('change', '.wpbridge-plugin-type-select', function() {
                self.setPluginType($(this));
            });

            // 刷新商业插件检测
            $(document).on('click', '#wpbridge-refresh-detection', function() {
                self.refreshCommercialDetection($(this));
            });
        },

        switchSubtab: function(subtab) {
            $('.wpbridge-subtab').removeClass('wpbridge-subtab-active');
            $('.wpbridge-subtab[data-subtab="' + subtab + '"]').addClass('wpbridge-subtab-active');

            $('.wpbridge-subtab-pane').removeClass('wpbridge-subtab-pane-active');
            $('#subtab-' + subtab).addClass('wpbridge-subtab-pane-active');
        },

        setItemSource: function($select) {
            var itemKey = $select.data('item-key');
            var sourceKey = $select.val();
            var $item = $select.closest('.wpbridge-project-item');

            // 显示加载状态
            $select.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_set_item_source',
                    nonce: wpbridge.nonce,
                    item_key: itemKey,
                    source_key: sourceKey
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message);
                        // 更新 UI 状态
                        $item.find('.wpbridge-badge-info, .wpbridge-badge-warning').remove();
                        if (sourceKey === 'disabled') {
                            $item.find('.wpbridge-project-name').append(
                                '<span class="wpbridge-badge wpbridge-badge-warning">' +
                                (wpbridge.i18n.updates_disabled || '更新已禁用') + '</span>'
                            );
                        } else if (sourceKey !== 'default') {
                            $item.find('.wpbridge-project-name').append(
                                '<span class="wpbridge-badge wpbridge-badge-info">' +
                                (wpbridge.i18n.custom_source || '自定义源') + '</span>'
                            );
                        }
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $select.prop('disabled', false);
                }
            });
        },

        applyBulkAction: function(type) {
            var action = $('#wpbridge-bulk-action-' + type).val();
            var items = [];

            $('#wpbridge-' + type + '-list .wpbridge-project-select:checked').each(function() {
                items.push($(this).val());
            });

            if (!action) {
                Toast.error(wpbridge.i18n.select_action || '请选择操作');
                return;
            }

            if (items.length === 0) {
                Toast.error(wpbridge.i18n.select_items || '请选择项目');
                return;
            }

            // 如果是设置源，先检查是否选择了源
            var sourceKey = '';
            if (action === 'set_source') {
                sourceKey = $('#wpbridge-bulk-source-' + type).val();
                if (!sourceKey) {
                    Toast.error(wpbridge.i18n.select_source || '请选择更新源');
                    return;
                }
            }

            // 确认操作
            var actionLabels = {
                set_source: wpbridge.i18n.action_set_source || '设置更新源',
                reset_default: wpbridge.i18n.action_reset || '重置为默认',
                disable: wpbridge.i18n.action_disable || '禁用更新'
            };
            var confirmMsg = (wpbridge.i18n.confirm_bulk_action || '确定要对选中的 {count} 个项目执行"{action}"操作吗？')
                .replace('{count}', items.length)
                .replace('{action}', actionLabels[action] || action);

            Modal.confirm({
                title: wpbridge.i18n.bulk_action_title || '批量操作',
                message: confirmMsg,
                type: 'warning',
                onConfirm: function() {
                    var data = {
                        action: 'wpbridge_batch_set_source',
                        nonce: wpbridge.nonce,
                        bulk_action: action,
                        item_keys: items
                    };

                    if (sourceKey) {
                        data.source_key = sourceKey;
                    }

                    $.ajax({
                        url: wpbridge.ajax_url,
                        type: 'POST',
                        data: data,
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
                        }
                    });
                }
            });
        },

        debouncedFilter: function(type, query) {
            var self = this;
            clearTimeout(this.searchTimeout);
            this.searchTimeout = setTimeout(function() {
                self.filterItems(type, query);
            }, 300);
        },

        filterItems: function(type, query) {
            query = query.toLowerCase();
            $('#wpbridge-' + type + '-list .wpbridge-project-item').each(function() {
                var $item = $(this);
                var name = $item.find('.wpbridge-project-name').text().toLowerCase();
                var slug = $item.find('.wpbridge-project-slug').text().toLowerCase();

                if (name.indexOf(query) > -1 || slug.indexOf(query) > -1) {
                    $item.show();
                } else {
                    $item.hide();
                }
            });
        },

        /**
         * P2: 设置插件类型（手动标记）
         */
        setPluginType: function($select) {
            var pluginSlug = $select.data('plugin-slug');
            var pluginType = $select.val();
            var $item = $select.closest('.wpbridge-project-item');

            $select.prop('disabled', true);

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_set_plugin_type',
                    nonce: wpbridge.nonce,
                    plugin_slug: pluginSlug,
                    plugin_type: pluginType
                },
                success: function(response) {
                    if (response.success) {
                        Toast.success(response.data.message || wpbridge.i18n.type_saved);

                        // 更新徽章
                        var $badge = $item.find('.wpbridge-badge-type-free, .wpbridge-badge-type-commercial, .wpbridge-badge-type-private, .wpbridge-badge-type-unknown');
                        if ($badge.length && response.data.label) {
                            $badge.removeClass('wpbridge-badge-type-free wpbridge-badge-type-commercial wpbridge-badge-type-private wpbridge-badge-type-unknown')
                                  .addClass('wpbridge-badge-type-' + response.data.type);
                            $badge.find('.dashicons').attr('class', 'dashicons ' + response.data.label.icon);
                            $badge.contents().filter(function() {
                                return this.nodeType === 3;
                            }).last().replaceWith(' ' + response.data.label.label);
                            $badge.attr('data-source', 'manual');
                            $badge.attr('title', wpbridge.i18n.manual_mark || '手动标记');
                        }

                        // 更新帮助文本
                        var $help = $select.closest('.wpbridge-config-field').find('.wpbridge-form-help');
                        if ($help.length) {
                            $help.text(wpbridge.i18n.manual_marked || '当前为手动标记');
                        }
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $select.prop('disabled', false);
                }
            });
        },

        /**
         * 刷新商业插件检测（异步批量处理）
         */
        refreshCommercialDetection: function($btn) {
            var self = this;
            var $icon = $btn.find('.dashicons');
            var originalClass = $icon.attr('class');
            var originalText = $btn.text().trim();
            var batchSize = 5; // 每批处理 5 个插件

            // 显示加载状态
            $btn.prop('disabled', true);
            $icon.attr('class', 'dashicons dashicons-update wpbridge-spin');

            // 更新按钮文本的辅助函数
            var updateBtnText = function(text) {
                $btn.contents().filter(function() {
                    return this.nodeType === 3; // 文本节点
                }).first().replaceWith(' ' + text);
            };

            // 第一步：准备刷新，获取插件列表
            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_prepare_refresh',
                    nonce: wpbridge.nonce
                },
                success: function(response) {
                    if (response.success) {
                        var plugins = response.data.plugins;
                        var total = response.data.total;

                        if (total === 0) {
                            Toast.info(wpbridge.i18n.no_plugins || '没有插件需要检测');
                            $btn.prop('disabled', false);
                            $icon.attr('class', originalClass);
                            updateBtnText(originalText);
                            return;
                        }

                        // 更新按钮显示进度
                        updateBtnText('0/' + total);

                        // 分批处理
                        self.processBatches(plugins, batchSize, 0, total, {
                            free: 0,
                            commercial: 0,
                            private: 0,
                            unknown: 0
                        }, function(stats) {
                            // 完成
                            var msg = '已检测 ' + total + ' 个插件：' + stats.free + ' 免费，' +
                                stats.commercial + ' 商业，' + (stats.unknown + stats.private) + ' 第三方';
                            Toast.success(msg);

                            setTimeout(function() {
                                location.reload();
                            }, 1500);
                        }, function() {
                            // 恢复按钮状态
                            $btn.prop('disabled', false);
                            $icon.attr('class', originalClass);
                            updateBtnText(originalText);
                        }, updateBtnText);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                        $btn.prop('disabled', false);
                        $icon.attr('class', originalClass);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    $btn.prop('disabled', false);
                    $icon.attr('class', originalClass);
                }
            });
        },

        /**
         * 批量处理插件检测
         */
        processBatches: function(plugins, batchSize, processed, total, stats, onComplete, onFinally, updateBtnText) {
            var self = this;
            var batch = plugins.slice(processed, processed + batchSize);

            if (batch.length === 0) {
                onComplete(stats);
                onFinally();
                return;
            }

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_refresh_batch',
                    nonce: wpbridge.nonce,
                    plugins: JSON.stringify(batch)
                },
                success: function(response) {
                    if (response.success) {
                        // 统计结果
                        var results = response.data.results;
                        for (var slug in results) {
                            var type = results[slug].type;
                            if (stats.hasOwnProperty(type)) {
                                stats[type]++;
                            }
                        }

                        processed += batch.length;
                        // 更新按钮文本显示进度
                        updateBtnText(processed + '/' + total);

                        // 继续下一批
                        self.processBatches(plugins, batchSize, processed, total, stats, onComplete, onFinally, updateBtnText);
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                        onFinally();
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                    onFinally();
                }
            });
        }
    };


    A.Projects = Projects;
})(jQuery);
