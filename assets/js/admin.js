/**
 * WPBridge 1.4.0 Vanilla Admin Controller (zero jQuery, wenpai-admin-ui v0.19.1)
 */
(function () {
	'use strict';

	const cfg = window.wpbridge || {};
	const i18n = cfg.i18n || {};

	function showToast(message, level) {
		const slot = document.getElementById('wpbridge-toast-slot');
		if (!slot || !message) return;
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
			if (Array.isArray(val)) {
				val.forEach((v) => params.append(key + '[]', String(v)));
			} else if (val !== undefined && val !== null) {
				params.set(key, String(val));
			}
		});
		const res = await fetch(cfg.ajax_url || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: params.toString(),
		});
		const json = await res.json();
		if (!json || !json.success) {
			throw new Error((json && json.data && json.data.message) || i18n.failed || 'Error');
		}
		return json.data || {};
	}

	function setBusy(el, busy) {
		if (!el) return;
		el.classList.toggle('is-busy', !!busy);
		if (busy) {
			el.dataset.wpbridgeOrigText = el.textContent || '';
			el.disabled = true;
			el.setAttribute('aria-busy', 'true');
			if (el.tagName === 'BUTTON') el.textContent = i18n.working || '处理中';
		} else {
			el.disabled = false;
			el.removeAttribute('aria-busy');
			if (el.tagName === 'BUTTON' && el.dataset.wpbridgeOrigText) {
				el.textContent = el.dataset.wpbridgeOrigText;
			}
		}
	}

	function togglePanel(panelId, forceOpen) {
		const panel = document.getElementById(panelId);
		if (!panel) return;
		const willShow = typeof forceOpen === 'boolean' ? forceOpen : panel.hasAttribute('hidden');
		if (willShow) {
			panel.removeAttribute('hidden');
			if (typeof panel.scrollIntoView === 'function') panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
		} else {
			panel.setAttribute('hidden', '');
		}
		document.querySelectorAll('[data-wpbridge-toggle-panel="' + panelId + '"]').forEach((btn) => {
			btn.setAttribute('aria-expanded', willShow ? 'true' : 'false');
		});
	}

	function activePane() {
		return document.querySelector('.wenpai-view-pane:not(.is-inactive)') || document;
	}

	let activeFilter = 'all';

	function syncProjectFilterCounts() {
		const sel = document.querySelector('[data-wpbridge-ext-filter-select]');
		if (!sel) return;
		const rows = activePane().querySelectorAll('tr[data-wpbridge-ext-row]');
		const counts = { all: rows.length, wenpai: 0, vendor: 0, custom: 0, wporg: 0, locked: 0, paused: 0 };
		rows.forEach((tr) => {
			const buckets = (tr.getAttribute('data-wpbridge-buckets') || '').split(/\s+/).filter(Boolean);
			buckets.forEach((bk) => {
				if (Object.prototype.hasOwnProperty.call(counts, bk)) counts[bk] += 1;
			});
		});
		Array.from(sel.options).forEach((opt) => {
			const base = opt.getAttribute('data-wpbridge-filter-label') || opt.textContent || '';
			const key = opt.value || 'all';
			if (Object.prototype.hasOwnProperty.call(counts, key)) {
				opt.textContent = base + ' (' + counts[key] + ')';
			}
		});
	}

	function applyProjectFilters() {
		const searchInput = document.querySelector('[data-wpbridge-ext-search]');
		const query = searchInput ? (searchInput.value || '').trim().toLowerCase() : '';
		const rows = activePane().querySelectorAll('tr[data-wpbridge-ext-row]');
		if (!rows.length) return;
		let visible = 0;
		rows.forEach((tr) => {
			const buckets = (tr.getAttribute('data-wpbridge-buckets') || '').split(/\s+/);
			const hay = tr.getAttribute('data-wpbridge-search') || '';
			const ok = (activeFilter === 'all' || buckets.indexOf(activeFilter) !== -1) && (!query || hay.indexOf(query) !== -1);
			const drawer = tr.nextElementSibling && tr.nextElementSibling.matches('tr.wpbridge-drawer-row') ? tr.nextElementSibling : null;
			if (ok) {
				tr.removeAttribute('hidden');
				visible += 1;
			} else {
				tr.setAttribute('hidden', '');
				if (drawer) drawer.setAttribute('hidden', '');
			}
		});
		const hint = document.getElementById('wpbridge-ext-empty-hint');
		if (hint) hint.hidden = visible !== 0;
	}

	function syncRowBucket(selectEl) {
		const row = selectEl ? selectEl.closest('tr[data-wpbridge-ext-row]') : null;
		if (!row) return;
		const val = selectEl.value || 'default';
		let nextBucket = row.getAttribute('data-wpbridge-default-bucket') || 'wporg';
		if (val === 'disabled') {
			nextBucket = 'paused';
		} else if (val.indexOf('vendor_') === 0) {
			nextBucket = 'vendor';
		} else if (val === 'wenpai-open') {
			nextBucket = 'wenpai';
		} else if (val !== 'default') {
			nextBucket = 'custom';
		}
		const prevTokens = (row.getAttribute('data-wpbridge-buckets') || '').split(/\s+/).filter(Boolean);
		const preserved = prevTokens.filter((tok) => tok === 'locked' || tok === 'backup');
		row.setAttribute('data-wpbridge-buckets', [nextBucket].concat(preserved).join(' '));
		const optText = selectEl.options && selectEl.selectedIndex >= 0 ? selectEl.options[selectEl.selectedIndex].text : '';
		const baseSearch = row.getAttribute('data-wpbridge-base-search') || '';
		if (baseSearch) {
			row.setAttribute('data-wpbridge-search', (baseSearch + ' ' + optText).toLowerCase());
		}
		syncProjectFilterCounts();
		applyProjectFilters();
		syncBatchBar();
	}

	function applyCatalogView() {
		const card = document.getElementById('wpbridge-vendor-catalog');
		if (!card) return;
		const searchInput = card.querySelector('[data-wpbridge-catalog-search]');
		const toggleBtn = card.querySelector('[data-wpbridge-catalog-toggle]');
		const expanded = toggleBtn && toggleBtn.getAttribute('aria-expanded') === 'true';
		const query = searchInput ? (searchInput.value || '').trim().toLowerCase() : '';
		const items = card.querySelectorAll('[data-wpbridge-catalog-item]');
		let visible = 0;
		items.forEach((item) => {
			const hay = item.getAttribute('data-wpbridge-catalog-hay') || '';
			const isExtra = item.hasAttribute('data-wpbridge-catalog-extra');
			const ok = query ? hay.indexOf(query) !== -1 : (!isExtra || expanded);
			if (ok) {
				item.removeAttribute('hidden');
				visible += 1;
			} else {
				item.setAttribute('hidden', '');
			}
		});
		if (toggleBtn) toggleBtn.hidden = query !== '';
		const hint = document.getElementById('wpbridge-catalog-empty-hint');
		if (hint) hint.hidden = visible !== 0;
	}

	function selectedKeys() {
		return Array.from(activePane().querySelectorAll('tr[data-wpbridge-ext-row]:not([hidden]) [data-wpbridge-ext-check]:checked')).map((el) => el.value);
	}

	function syncBatchBar() {
		const bar = document.getElementById('wpbridge-batch-bar');
		if (!bar) return;
		const keys = selectedKeys();
		const countEl = bar.querySelector('[data-wpbridge-batch-count]');
		bar.hidden = keys.length === 0;
		if (countEl && keys.length > 0) countEl.textContent = '已选 ' + keys.length + ' 项扩展';
	}

	async function loadItemBackups(itemKey, slot) {
		if (!slot || slot.dataset.wpbridgeLoaded === '1') return;
		try {
			const data = await postAjax('wpbridge_get_backups', { item_key: itemKey });
			slot.dataset.wpbridgeLoaded = '1';
			const list = Array.isArray(data.backups) ? data.backups : [];
			if (!list.length) {
				const empty = document.createElement('p');
				empty.className = 'wpbridge-row-meta';
				empty.textContent = i18n.no_backups || '当前还没有本地升级快照。';
				slot.replaceChildren(empty);
				return;
			}
			slot.replaceChildren();
			list.forEach((bk) => {
				const row = document.createElement('div');
				row.className = 'wpbridge-backup-item';
				const meta = document.createElement('span');
				meta.textContent = 'v' + (bk.version || '') + ' · ' + (bk.created_at || '');
				const btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'btn btn-ghost btn-sm';
				btn.textContent = '回退';
				btn.setAttribute('data-wpbridge-action', 'rollback-backup');
				btn.setAttribute('data-wpbridge-item-key', itemKey);
				btn.setAttribute('data-wpbridge-backup-id', bk.id || '');
				btn.setAttribute('data-wenpai-confirm', i18n.confirm_rollback || '确定回退到该历史快照吗？当前目录文件将被旧版本覆盖。');
				btn.setAttribute('data-wenpai-confirm-title', '回退快照');
				btn.setAttribute('data-wenpai-confirm-ok', '确认回退');
				btn.setAttribute('data-wenpai-confirm-danger', '1');
				row.append(meta, btn);
				slot.appendChild(row);
			});
		} catch (err) {
			slot.textContent = err.message;
		}
	}

	async function runReloadAction(trigger, ajaxAction, payload, fallbackMsg) {
		setBusy(trigger, true);
		try {
			const data = await postAjax(ajaxAction, payload);
			showToast(data.message || fallbackMsg || i18n.success, 'ok');
			window.setTimeout(() => window.location.reload(), 450);
		} catch (err) {
			showToast(err && err.message ? err.message : (i18n.network_error || 'Error'), 'bad');
		} finally {
			setBusy(trigger, false);
		}
	}

	async function handleAction(trigger) {
		const action = trigger.getAttribute('data-wpbridge-action');
		if (!action) return;
		const g = (attr) => trigger.getAttribute(attr) || '';
		if (action === 'check-updates') return runReloadAction(trigger, 'wpbridge_check_updates', {}, i18n.updates_checked);
		if (action === 'delete-source') return runReloadAction(trigger, 'wpbridge_delete_source', { source_id: g('data-wpbridge-source-id') }, i18n.success);
		if (action === 'sync-vendor') return runReloadAction(trigger, 'wpbridge_sync_vendor_plugins', { vendor_id: g('data-wpbridge-vendor-id') }, i18n.success);
		if (action === 'toggle-vendor') return runReloadAction(trigger, 'wpbridge_toggle_vendor', { vendor_id: g('data-wpbridge-vendor-id'), enabled: g('data-wpbridge-enabled') }, i18n.success);
		if (action === 'remove-vendor') return runReloadAction(trigger, 'wpbridge_remove_vendor', { vendor_id: g('data-wpbridge-vendor-id') }, i18n.success);
		if (action === 'deactivate-preset') return runReloadAction(trigger, 'wpbridge_deactivate_preset', { preset_id: g('data-wpbridge-preset-id') }, i18n.success);
		if (action === 'install-vendor-pkg') return runReloadAction(trigger, 'wpbridge_install_plugin', { plugin_slug: g('data-wpbridge-plugin-slug'), vendor_id: g('data-wpbridge-vendor-id') }, i18n.success);
		if (action === 'rematch-products') return runReloadAction(trigger, 'wpbridge_rematch_products', {}, i18n.rematched);
		if (action === 'unlock-version') return runReloadAction(trigger, 'wpbridge_unlock_version', { item_key: g('data-wpbridge-item-key') }, i18n.version_unlocked);
		if (action === 'reset-item-source') return runReloadAction(trigger, 'wpbridge_set_item_source', { item_key: g('data-wpbridge-item-key'), source_key: 'default' }, i18n.success);
		if (action === 'rollback-backup') return runReloadAction(trigger, 'wpbridge_rollback', { item_key: g('data-wpbridge-item-key'), backup_id: g('data-wpbridge-backup-id') }, i18n.rollback_done);
		if (action === 'clear-logs') return runReloadAction(trigger, 'wpbridge_clear_logs', {}, i18n.success);

		try {
			if (action === 'clear-cache') {
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_clear_cache', {});
				showToast(data.message || i18n.cache_cleared, 'ok');
			} else if (action === 'test-source') {
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_test_source', { source_id: g('data-wpbridge-source-id') });
				showToast((data.message || i18n.success) + (data.response_time ? ' (' + data.response_time + 'ms)' : ''), 'ok');
			} else if (action === 'test-vendor') {
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_test_vendor', { vendor_id: g('data-wpbridge-vendor-id') });
				showToast(data.message || i18n.success, 'ok');
			} else if (action === 'run-diagnostics') {
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_run_diagnostics', {});
				const out = document.getElementById('wpbridge-diag-output');
				if (out && Array.isArray(data.results)) {
					const list = document.createElement('div');
					list.className = 'wenpai-stack--xs';
					data.results.forEach((r) => {
						const ok = typeof r.ok === 'boolean' ? r.ok : r.status === 'healthy';
						const ms = Number(r.ms || r.response_time || 0);
						const msg = r.message || (ok ? '连通正常' : (r.error || '连接异常'));
						const row = document.createElement('div');
						row.className = 'wenpai-row wenpai-row--tight';
						const pill = document.createElement('span');
						pill.className = 'pill ' + (ok ? 'ok' : 'bad');
						pill.textContent = ok ? '正常' : '异常';
						const label = document.createElement('span');
						label.textContent = String(r.name || r.id || '') + '：' + String(msg) + (ms > 0 ? ' (' + ms + ' ms)' : '');
						row.append(pill, label);
						list.appendChild(row);
					});
					out.replaceChildren(list);
				}
				showToast(data.message || i18n.success, 'ok');
			} else if (action === 'export-config') {
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_export_config', { include_secrets: 'false' });
				const blob = new Blob([JSON.stringify(data.config || {}, null, 2)], { type: 'application/json' });
				const url = URL.createObjectURL(blob);
				const a = document.createElement('a');
				a.href = url;
				a.download = data.filename || 'wpbridge-config.json';
				document.body.appendChild(a);
				a.click();
				a.remove();
				URL.revokeObjectURL(url);
				showToast(i18n.success || '已导出', 'ok');
			} else if (action === 'import-config') {
				const input = document.getElementById('wpbridge-import-file');
				const file = input && input.files ? input.files[0] : null;
				if (!file) return showToast(i18n.invalid_file || '请选择文件', 'warn');
				const gate = document.querySelector('input[name="wpbridge_import_confirm"]');
				if (gate && !gate.checked) return showToast(i18n.confirm_import || '请先勾选确认复选框', 'warn');
				setBusy(trigger, true);
				const data = await postAjax('wpbridge_import_config', { config: await file.text() });
				showToast(data.message || i18n.success, 'ok');
				window.setTimeout(() => window.location.reload(), 500);
			}
		} catch (err) {
			showToast(err && err.message ? err.message : (i18n.network_error || 'Error'), 'bad');
		} finally {
			setBusy(trigger, false);
		}
	}

	async function handleFormSubmit(form) {
		const kind = form.getAttribute('data-wpbridge-form');
		const map = {
			'activate-preset': 'wpbridge_activate_preset',
			'add-vendor': 'wpbridge_add_vendor',
			'add-source': 'wpbridge_add_source',
			'item-inline-source': 'wpbridge_save_item_config',
			'item-lock': 'wpbridge_lock_version',
		};
		if (!kind || !map[kind]) return;
		const payload = {};
		new FormData(form).forEach((v, k) => { payload[k] = v; });
		if (kind === 'item-inline-source') payload.mode = 'custom';
		await runReloadAction(form.querySelector('button[type="submit"]'), map[kind], payload, i18n.success);
	}

	document.addEventListener('click', (event) => {
		const toggleBtn = event.target.closest('[data-wpbridge-toggle-panel]');
		if (toggleBtn) {
			event.preventDefault();
			return togglePanel(toggleBtn.getAttribute('data-wpbridge-toggle-panel'));
		}
		const catalogToggle = event.target.closest('[data-wpbridge-catalog-toggle]');
		if (catalogToggle) {
			event.preventDefault();
			const nextOpen = catalogToggle.getAttribute('aria-expanded') !== 'true';
			catalogToggle.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
			catalogToggle.textContent = nextOpen
				? (catalogToggle.getAttribute('data-wpbridge-collapse-label') || '收起列表')
				: (catalogToggle.getAttribute('data-wpbridge-expand-label') || '展开全部');
			return applyCatalogView();
		}
		const drawerBtn = event.target.closest('[data-wpbridge-open-drawer]');
		if (drawerBtn) {
			event.preventDefault();
			const row = document.getElementById(drawerBtn.getAttribute('data-wpbridge-open-drawer'));
			if (!row) return;
			const willOpen = row.hasAttribute('hidden');
			row.hidden = !willOpen;
			drawerBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
			if (willOpen) loadItemBackups(drawerBtn.getAttribute('data-wpbridge-item-key') || '', row.querySelector('[data-wpbridge-backup-slot]'));
			return;
		}
		const filterBtn = event.target.closest('[data-wpbridge-ext-filter]');
		if (filterBtn) {
			event.preventDefault();
			activeFilter = filterBtn.getAttribute('data-wpbridge-ext-filter') || 'all';
			document.querySelectorAll('[data-wpbridge-ext-filter]').forEach((b) => {
				const on = b === filterBtn;
				b.classList.toggle('is-active', on);
				b.setAttribute('aria-pressed', on ? 'true' : 'false');
			});
			applyProjectFilters();
			return syncBatchBar();
		}
		const batchBtn = event.target.closest('[data-wpbridge-batch-action]');
		if (batchBtn) {
			event.preventDefault();
			const keys = selectedKeys();
			if (!keys.length) return;
			const srcSel = document.getElementById('wpbridge-batch-source');
			return runReloadAction(batchBtn, 'wpbridge_batch_set_source', {
				item_keys: keys,
				bulk_action: batchBtn.getAttribute('data-wpbridge-batch-action'),
				source_key: srcSel ? srcSel.value : '',
			}, i18n.success);
		}
		if (event.target.closest('[data-wpbridge-batch-clear]')) {
			event.preventDefault();
			document.querySelectorAll('[data-wpbridge-ext-check], [data-wpbridge-check-all]').forEach((cb) => { cb.checked = false; });
			return syncBatchBar();
		}
		if (event.target.closest('[data-wenpai-tab]')) {
			window.setTimeout(() => { syncProjectFilterCounts(); applyProjectFilters(); syncBatchBar(); }, 0);
			return;
		}
		const actionBtn = event.target.closest('[data-wpbridge-action]');
		if (actionBtn && actionBtn.tagName !== 'INPUT') {
			event.preventDefault();
			handleAction(actionBtn);
		}
	});

	document.addEventListener('focusin', (event) => {
		const target = event.target;
		if (target && target.matches && target.matches('[data-wpbridge-item-source]')) {
			target.dataset.wpbridgePrevVal = target.value;
		}
	});

	document.addEventListener('change', async (event) => {
		const target = event.target;
		if (!target) return;
		if (target.matches('[data-wpbridge-ext-filter-select]')) {
			activeFilter = target.value || 'all';
			applyProjectFilters();
			return syncBatchBar();
		}
		if (target.matches('[data-wpbridge-check-all]')) {
			activePane().querySelectorAll('tr[data-wpbridge-ext-row]:not([hidden]) [data-wpbridge-ext-check]').forEach((cb) => { cb.checked = target.checked; });
			return syncBatchBar();
		}
		if (target.matches('[data-wpbridge-ext-check]')) return syncBatchBar();
		if (target.matches('input[data-wpbridge-action="toggle-source"]')) {
			target.disabled = true;
			try {
				const data = await postAjax('wpbridge_toggle_source', { source_id: target.getAttribute('data-wpbridge-source-id') || '', enabled: target.checked ? '1' : '0' });
				showToast(data.message || i18n.success, 'ok');
			} catch (err) {
				target.checked = !target.checked;
				showToast(err.message, 'bad');
			} finally {
				target.disabled = false;
			}
			return;
		}
		if (target.matches('[data-wpbridge-item-source]')) {
			const prevVal = target.dataset.wpbridgePrevVal;
			target.disabled = true;
			try {
				const data = await postAjax('wpbridge_set_item_source', { item_key: target.getAttribute('data-wpbridge-item-source') || '', source_key: target.value });
				target.dataset.wpbridgePrevVal = target.value;
				target.classList.toggle('is-custom', target.value !== 'default');
				syncRowBucket(target);
				showToast(data.message || i18n.success, 'ok');
			} catch (err) {
				if (prevVal !== undefined) target.value = prevVal;
				showToast(err.message, 'bad');
			} finally {
				target.disabled = false;
			}
		}
	});

	document.addEventListener('input', (event) => {
		const target = event.target;
		if (!target) return;
		if (target.matches('[data-wpbridge-ext-search]')) { applyProjectFilters(); return syncBatchBar(); }
		if (target.matches('[data-wpbridge-catalog-search]')) { return applyCatalogView(); }
	});

	document.addEventListener('submit', (event) => {
		const form = event.target.closest('form[data-wpbridge-form]');
		if (form) {
			event.preventDefault();
			handleFormSubmit(form);
		}
	});

	const initWrap = document.querySelector('[data-wpbridge-init-filter]');
	if (initWrap) {
		syncProjectFilterCounts();
		const initFilter = initWrap.getAttribute('data-wpbridge-init-filter') || 'all';
		if (initFilter && initFilter !== 'all') {
			activeFilter = initFilter;
			applyProjectFilters();
		}
	}
})();
