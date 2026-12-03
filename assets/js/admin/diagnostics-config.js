/**
 * WPBridge 源测试诊断与配置导入导出模块
 *
 * @package WPBridge
 */

(function($) {
    'use strict';

    var A = window.WPBridgeAdmin = window.WPBridgeAdmin || {};
    var escapeHtml = A.escapeHtml;
    var Toast = A.Toast;
    var Modal = A.Modal;
    var Tabs = A.Tabs;
    var ajaxErrorMessage = A.ajaxErrorMessage;

    /**
     * 源测试 & 导航模块
     */
    var Diagnostics = {
        init: function() {
            this.bindEvents();
        },

        bindEvents: function() {
            var self = this;

            // Tab 链接跳转（支持 data-subtab 联动）
            $(document).on('click', '[data-tab-link]', function(e) {
                e.preventDefault();
                var tabId = $(this).data('tab-link');
                var subtab = $(this).data('subtab');
                Tabs.switchTo(tabId);
                if (subtab && Projects && Projects.switchSubtab) {
                    Projects.switchSubtab(subtab);
                }
            });

            // 测试全部更新源
            $(document).on('click', '.wpbridge-test-all-sources', function() {
                self.testAllSources($(this));
            });

            // 测试单个更新源
            $(document).on('click', '.wpbridge-test-single-source', function() {
                self.testSingleSource($(this));
            });
        },

        testAllSources: function($button, callback) {
            var self = this;
            var $items = $('.wpbridge-source-test-item, .wpbridge-source-list-item');
            var total = $items.length;
            var completed = 0;
            var passed = 0;
            var warnings = 0;
            var failed = 0;
            var concurrency = 3;
            var queue = [];

            if (total === 0) {
                if (callback) callback();
                return;
            }

            $button.prop('disabled', true);
            $button.find('.dashicons').removeClass('dashicons-update').addClass('dashicons-update wpbridge-spin');

            // 构建任务队列
            $items.each(function() {
                queue.push($(this));
            });

            function onItemDone() {
                completed++;
                if (completed === total) {
                    $button.prop('disabled', false);
                    $button.find('.dashicons').removeClass('wpbridge-spin');
                    if (callback) callback();
                } else {
                    runNext();
                }
            }

            function testItem($item) {
                var sourceId = $item.data('source-id');
                var $testBtn = $item.find('.wpbridge-test-single-source');

                // 跳过已禁用的源
                if ($testBtn.prop('disabled')) {
                    onItemDone();
                    return;
                }

                $item.addClass('testing');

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

                            // 更新状态显示
                            var $status = $item.find('.wpbridge-source-test-status');
                            $status.find('.wpbridge-badge-status, .wpbridge-badge-unknown').remove();

                            var statusLabels = {
                                healthy: wpbridge.i18n.healthy || '正常',
                                degraded: wpbridge.i18n.degraded || '降级',
                                failed: wpbridge.i18n.failed_status || '失败'
                            };

                            $status.prepend(
                                '<span class="wpbridge-badge wpbridge-badge-status ' + status + '">' +
                                statusLabels[status] + '</span>'
                            );

                            // 更新响应时间
                            $status.find('.wpbridge-source-test-time').remove();
                            if (time) {
                                $status.append('<span class="wpbridge-source-test-time">' + time + 'ms</span>');
                            }

                            // 统计
                            if (status === 'healthy') {
                                passed++;
                            } else if (status === 'degraded') {
                                warnings++;
                            } else {
                                failed++;
                            }
                        } else {
                            failed++;
                        }
                    },
                    error: function() {
                        failed++;
                    },
                    complete: function() {
                        $item.removeClass('testing');
                        onItemDone();
                    }
                });
            }

            function runNext() {
                if (queue.length > 0) {
                    testItem(queue.shift());
                }
            }

            // 启动初始并发
            for (var i = 0; i < Math.min(concurrency, queue.length); i++) {
                testItem(queue.shift());
            }
        },

        testSingleSource: function($button) {
            var sourceId = $button.data('source-id');
            var $item = $button.closest('.wpbridge-source-test-item, .wpbridge-source-list-item');

            $button.prop('disabled', true);
            $button.find('.dashicons').removeClass('dashicons-admin-site-alt3').addClass('dashicons-update wpbridge-spin');
            $item.addClass('testing');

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

                        // 更新状态显示
                        var $status = $item.find('.wpbridge-source-test-status');
                        $status.find('.wpbridge-badge-status, .wpbridge-badge-unknown').remove();

                        var statusLabels = {
                            healthy: wpbridge.i18n.healthy || '正常',
                            degraded: wpbridge.i18n.degraded || '降级',
                            failed: wpbridge.i18n.failed_status || '失败'
                        };

                        $status.prepend(
                            '<span class="wpbridge-badge wpbridge-badge-status ' + status + '">' +
                            statusLabels[status] + '</span>'
                        );

                        // 更新响应时间
                        $status.find('.wpbridge-source-test-time').remove();
                        if (time) {
                            $status.append('<span class="wpbridge-source-test-time">' + time + 'ms</span>');
                        }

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
                    $item.removeClass('testing');
                }
            });
        }
    };

    /**
     * 配置导入导出管理
     */
    var ConfigManager = {
        init: function() {
            var self = this;

            // 导出配置
            $('#wpbridge-export-config').on('click', function() {
                self.exportConfig();
            });

            // 导入配置 - 触发文件选择
            $('#wpbridge-import-config').on('click', function() {
                $('#wpbridge-import-file').click();
            });

            // 文件选择后导入
            $('#wpbridge-import-file').on('change', function(e) {
                var file = e.target.files[0];
                if (file) {
                    self.importConfig(file);
                }
                // 重置文件输入，允许重复选择同一文件
                $(this).val('');
            });
        },

        exportConfig: function() {
            var $btn = $('#wpbridge-export-config');
            var originalHtml = $btn.html();
            var includeSecrets = $('#wpbridge-export-secrets').is(':checked');

            $btn.prop('disabled', true).html('<span class="dashicons dashicons-update wpbridge-spin"></span>');

            $.ajax({
                url: wpbridge.ajax_url,
                type: 'POST',
                data: {
                    action: 'wpbridge_export_config',
                    nonce: wpbridge.nonce,
                    include_secrets: includeSecrets ? 'true' : 'false'
                },
                success: function(response) {
                    if (response.success) {
                        // 下载 JSON 文件
                        var json = JSON.stringify(response.data.config, null, 2);
                        var blob = new Blob([json], { type: 'application/json' });
                        var url = URL.createObjectURL(blob);
                        var a = document.createElement('a');
                        a.href = url;
                        a.download = response.data.filename;
                        document.body.appendChild(a);
                        a.click();
                        document.body.removeChild(a);
                        URL.revokeObjectURL(url);

                        Toast.success(wpbridge.i18n.config_exported || '配置已导出');
                    } else {
                        Toast.error(response.data.message || wpbridge.i18n.failed);
                    }
                },
                error: function(jqXHR, textStatus) {
                    Toast.error(ajaxErrorMessage(jqXHR, textStatus));
                },
                complete: function() {
                    $btn.prop('disabled', false).html(originalHtml);
                }
            });
        },

        importConfig: function(file) {
            var self = this;
            var $btn = $('#wpbridge-import-config');
            var originalHtml = $btn.html();

            // 验证文件类型
            if (!file.name.endsWith('.json')) {
                Toast.error(wpbridge.i18n.invalid_file || '无效的配置文件');
                return;
            }

            // 确认导入
            Modal.confirm({
                title: wpbridge.i18n.import_config_title || '导入配置',
                message: wpbridge.i18n.confirm_import || '确定要导入配置吗？这将覆盖当前设置。',
                type: 'warning',
                confirmText: wpbridge.i18n.import_btn || '导入',
                onConfirm: function() {
                    var reader = new FileReader();
                    reader.onload = function(e) {
                        var content = e.target.result;

                // 验证 JSON 格式
                try {
                    JSON.parse(content);
                } catch (err) {
                    Toast.error(wpbridge.i18n.invalid_file || '无效的配置文件');
                    return;
                }

                $btn.prop('disabled', true).html('<span class="dashicons dashicons-update wpbridge-spin"></span>');

                var merge = $('#wpbridge-import-merge').is(':checked');

                $.ajax({
                    url: wpbridge.ajax_url,
                    type: 'POST',
                    data: {
                        action: 'wpbridge_import_config',
                        nonce: wpbridge.nonce,
                        config: content,
                        merge: merge ? 'true' : 'false'
                    },
                    success: function(response) {
                        if (response.success) {
                            Toast.success(response.data.message || wpbridge.i18n.config_imported);
                            // 刷新页面以显示新配置
                            setTimeout(function() {
                                location.reload();
                            }, 1500);
                        } else {
                            Toast.error(response.data.message || wpbridge.i18n.import_failed);
                        }
                    },
                    error: function(jqXHR, textStatus) {
                        Toast.error(wpbridge.i18n.import_failed || '导入失败');
                    },
                    complete: function() {
                        $btn.prop('disabled', false).html(originalHtml);
                    }
                });
            };

            reader.readAsText(file);
                }
            });
        }
    };


    A.Diagnostics = Diagnostics;
    A.ConfigManager = ConfigManager;
})(jQuery);
