/**
 * WPBridge 1.4.0 Vanilla Admin Controller (zero jQuery, wenpai-admin-ui v0.15.0)
 */
(function () {
	'use strict';

	const cfg = window.wpbridge || {};
	const i18n = cfg.i18n || {};

	function showToast(message, level) {
		const slot = document.getElementById('wpbridge-toast-slot');
		if (!slot || !message) {
			return;
		}
		const tone = level === 'bad' || level === 'warn' ? level : 'ok';
		const wrap = document.createElement('div');
		wrap.className = 'wenpai-notice-wrap';
		const box = document.createElement('div');
		box.className = 'notice ' + tone;
		box.setAttribute('role', tone === 'bad' ? 'alert' : 'status');
		const text = document.createElement('span');
		text.textContent = String(message);
		box.appendChild(text);
		wrap.appendChild(box);
		slot.replaceChildren(wrap);
	}

	async function postAjax(action, payload) {
		const params = new URLSearchParams();
		params.set('action', action);
		params.set('nonce', cfg.nonce || '');
		Object.keys(payload || {}).forEach((key) => {
			const val = payload[key];
			if (val !== undefined && val !== null) {
				params.set(key, String(val));
			}
		});

		const response = await fetch(cfg.ajax_url || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			},
			body: params.toString(),
		});
		const json = await response.json();
		if (!json || !json.success) {
			const msg = (json && json.data && json.data.message) || i18n.failed || 'Error';
			throw new Error(msg);
		}
		return json.data || {};
	}

	function setBusy(el, busy) {
		if (!el) {
			return;
		}
		if (busy) {
			el.dataset.wpbridgeOrigText = el.textContent || '';
			el.disabled = true;
			if (el.tagName === 'BUTTON') {
				el.textContent = i18n.working || '...';
			}
		} else {
			el.disabled = false;
			if (el.tagName === 'BUTTON' && el.dataset.wpbridgeOrigText) {
				el.textContent = el.dataset.wpbridgeOrigText;
			}
		}
	}

	function togglePanel(panelId) {
		const panel = document.getElementById(panelId);
		if (!panel) {
			return;
		}
		const willShow = panel.hasAttribute('hidden');
		if (willShow) {
			panel.removeAttribute('hidden');
		} else {
			panel.setAttribute('hidden', '');
		}
		document.querySelectorAll('[data-wpbridge-toggle-panel="' + panelId + '"]').forEach((btn) => {
			btn.setAttribute('aria-expanded', willShow ? 'true' : 'false');
		});
	}

	function syncMallProtocolFields(selectEl) {
		const form = selectEl.closest('form');
		if (!form) {
			return;
		}
		const mode = selectEl.value || 'wc_am';
		form.querySelectorAll('[data-wpbridge-mall-field]').forEach((row) => {
			if (row.getAttribute('data-wpbridge-mall-field') === mode) {
				row.removeAttribute('hidden');
			} else {
				row.setAttribute('hidden', '');
			}
		});
	}

	async function handleActionButton(btn) {
		const act = btn.getAttribute('data-wpbridge-action');
		if (!act) {
			return;
		}

		try {
			if (act === 'clear-cache') {
				setBusy(btn, true);
				const data = await postAjax('wpbridge_clear_cache', {});
				showToast(data.message || i18n.cache_cleared, 'ok');
				setBusy(btn, false);
				return;
			}

			if (act === 'check-updates') {
				setBusy(btn, true);
				const data = await postAjax('wpbridge_check_updates', {});
				showToast(data.message || i18n.updates_checked, 'ok');
				setBusy(btn, false);
				return;
			}

			if (act === 'rematch-products') {
				setBusy(btn, true);
				const data = await postAjax('wpbridge_rematch_products', {});
				showToast(data.message || i18n.rematched, 'ok');
				window.setTimeout(() => window.location.reload(), 600);
				return;
			}

			if (act === 'test-source') {
				const sourceId = btn.getAttribute('data-wpbridge-source-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_test_source', { source_id: sourceId });
				showToast(data.message, data.status === 'healthy' ? 'ok' : 'warn');
				setBusy(btn, false);
				return;
			}

			if (act === 'delete-source') {
				if (!window.confirm(i18n.confirm_delete_source || '确认删除？')) {
					return;
				}
				const sourceId = btn.getAttribute('data-wpbridge-source-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_delete_source', { source_id: sourceId });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
				return;
			}

			if (act === 'sync-vendor') {
				const vendorId = btn.getAttribute('data-wpbridge-vendor-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_sync_vendor_plugins', { vendor_id: vendorId });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 600);
				return;
			}

			if (act === 'test-vendor') {
				const vendorId = btn.getAttribute('data-wpbridge-vendor-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_test_vendor', { vendor_id: vendorId });
				showToast(data.message || i18n.success, 'ok');
				setBusy(btn, false);
				return;
			}

			if (act === 'toggle-vendor') {
				const vendorId = btn.getAttribute('data-wpbridge-vendor-id') || '';
				const enabled = btn.getAttribute('data-wpbridge-enabled') || '0';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_toggle_vendor', { vendor_id: vendorId, enabled: enabled });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
				return;
			}

			if (act === 'remove-vendor') {
				if (!window.confirm(i18n.confirm_remove_vendor || '确认移除？')) {
					return;
				}
				const vendorId = btn.getAttribute('data-wpbridge-vendor-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_remove_vendor', { vendor_id: vendorId });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
				return;
			}

			if (act === 'deactivate-preset') {
				if (!window.confirm(i18n.confirm_deactivate_preset || '确认断开连接？')) {
					return;
				}
				const presetId = btn.getAttribute('data-wpbridge-preset-id') || '';
				setBusy(btn, true);
				const data = await postAjax('wpbridge_deactivate_preset', { preset_id: presetId });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
				return;
			}

			if (act === 'toggle-lock') {
				const itemKey = btn.getAttribute('data-wpbridge-item-key') || '';
				const version = btn.getAttribute('data-wpbridge-version') || '';
				const locked = btn.getAttribute('data-wpbridge-locked') === '1';
				setBusy(btn, true);
				const endpoint = locked ? 'wpbridge_unlock_version' : 'wpbridge_lock_version';
				const data = await postAjax(endpoint, {
					item_key: itemKey,
					lock_type: 'current',
					version: version,
				});
				showToast(data.message || (locked ? i18n.version_unlocked : i18n.version_locked), 'ok');
				window.setTimeout(() => window.location.reload(), 400);
				return;
			}

			if (act === 'export-config') {
				const secretToggle = document.getElementById('wpbridge-export-secrets');
				setBusy(btn, true);
				const data = await postAjax('wpbridge_export_config', {
					include_secrets: secretToggle && secretToggle.checked ? 'true' : 'false',
				});
				const blob = new Blob([JSON.stringify(data.config || {}, null, 2)], { type: 'application/json' });
				const url = URL.createObjectURL(blob);
				const link = document.createElement('a');
				link.href = url;
				link.download = data.filename || 'wpbridge-config.json';
				document.body.appendChild(link);
				link.click();
				link.remove();
				URL.revokeObjectURL(url);
				showToast(i18n.success || '导出完成', 'ok');
				setBusy(btn, false);
				return;
			}

			if (act === 'import-config') {
				const fileInput = document.getElementById('wpbridge-import-file');
				const file = fileInput && fileInput.files ? fileInput.files[0] : null;
				if (!file) {
					showToast(i18n.invalid_file || '请选择 JSON 文件', 'warn');
					return;
				}
				if (!window.confirm(i18n.confirm_import || '确认导入？')) {
					return;
				}
				const rawText = await file.text();
				JSON.parse(rawText);
				setBusy(btn, true);
				const data = await postAjax('wpbridge_import_config', { config: rawText, merge: 'true' });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 600);
				return;
			}

			if (act === 'run-diagnostics') {
				setBusy(btn, true);
				const data = await postAjax('wpbridge_run_diagnostics', {});
				const out = document.getElementById('wpbridge-diagnostics-output');
				if (out && Array.isArray(data.results)) {
					const lines = data.results.map((row) => {
						const state = row.status === 'healthy' ? '正常' : (row.error || '异常');
						return row.name + '：' + state + '（' + (row.response_time || 0) + ' ms）';
					});
					out.textContent = lines.join(' · ');
				}
				showToast(data.message || i18n.success, 'ok');
				setBusy(btn, false);
				return;
			}

			if (act === 'clear-logs') {
				if (!window.confirm(i18n.confirm_clear_logs || '确认清空日志？')) {
					return;
				}
				setBusy(btn, true);
				const data = await postAjax('wpbridge_clear_logs', {});
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
			}
		} catch (err) {
			setBusy(btn, false);
			showToast(err && err.message ? err.message : (i18n.network_error || 'Error'), 'bad');
		}
	}

	document.addEventListener('click', (event) => {
		const toggleBtn = event.target.closest('[data-wpbridge-toggle-panel]');
		if (toggleBtn) {
			event.preventDefault();
			togglePanel(toggleBtn.getAttribute('data-wpbridge-toggle-panel'));
			return;
		}

		const actBtn = event.target.closest('button[data-wpbridge-action]');
		if (actBtn) {
			event.preventDefault();
			handleActionButton(actBtn);
		}
	});

	document.addEventListener('change', async (event) => {
		const mallSelect = event.target.closest('[data-wpbridge-mall-type]');
		if (mallSelect) {
			syncMallProtocolFields(mallSelect);
			return;
		}

		const sw = event.target.closest('input[data-wpbridge-action="toggle-source"]');
		if (sw) {
			const sourceId = sw.getAttribute('data-wpbridge-source-id') || '';
			try {
				const data = await postAjax('wpbridge_toggle_source', {
					source_id: sourceId,
					enabled: sw.checked ? '1' : '',
				});
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
			} catch (err) {
				sw.checked = !sw.checked;
				showToast(err && err.message ? err.message : (i18n.failed || 'Error'), 'bad');
			}
			return;
		}

		const itemSel = event.target.closest('select[data-wpbridge-action="set-item-source"]');
		if (itemSel) {
			const itemKey = itemSel.getAttribute('data-wpbridge-item-key') || '';
			itemSel.disabled = true;
			try {
				const data = await postAjax('wpbridge_set_item_source', {
					item_key: itemKey,
					source_key: itemSel.value,
				});
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 400);
			} catch (err) {
				itemSel.disabled = false;
				showToast(err && err.message ? err.message : (i18n.failed || 'Error'), 'bad');
			}
		}
	});

	document.addEventListener('submit', async (event) => {
		const form = event.target.closest('form[data-wpbridge-form]');
		if (!form) {
			return;
		}
		event.preventDefault();
		const kind = form.getAttribute('data-wpbridge-form');
		const submitBtn = form.querySelector('button[type="submit"]');
		const fd = new FormData(form);
		const payload = {};
		fd.forEach((value, key) => {
			payload[key] = value;
		});

		let endpoint = '';
		if (kind === 'activate-preset') {
			endpoint = 'wpbridge_activate_preset';
		} else if (kind === 'add-vendor') {
			endpoint = 'wpbridge_add_vendor';
		} else if (kind === 'add-source') {
			endpoint = 'wpbridge_add_source';
		}
		if (!endpoint) {
			return;
		}

		try {
			setBusy(submitBtn, true);
			const data = await postAjax(endpoint, payload);
			showToast(data.message || i18n.success, 'ok');
			window.setTimeout(() => window.location.reload(), 500);
		} catch (err) {
			setBusy(submitBtn, false);
			showToast(err && err.message ? err.message : (i18n.failed || 'Error'), 'bad');
		}
	});
})();
