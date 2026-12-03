/**
 * Visitor Insights — admin screen.
 *
 * Heatmaps tab: frames the page at the chosen device width, scales it to fit,
 * and drives heatmap-viewer.js inside the frame over postMessage. The frame
 * answers with the page-view count and its builder sections, which become the
 * section table under it.
 *
 * Live tab: polls the live endpoint every 15 seconds.
 *
 * Every report: the date picker in the top bar (quick picks and a two-month
 * calendar), built from the JSON in its data-picker attribute.
 */
(function (w, d) {
	'use strict';

	var A = w.UPVIA || {};
	var L = A.l10n || {};

	function fmt(s, v) {
		return String(s || '').replace('%s', v);
	}

	function esc(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function seconds(ms) {
		var s = Math.round(ms / 1000);
		return s >= 60 ? Math.floor(s / 60) + 'm ' + ('0' + (s % 60)).slice(-2) + 's' : s + 's';
	}

	/* ---------------------------------------------------------------- heatmaps */

	var hm = d.querySelector('.fw-vi-hm');

	if (hm) {
		var WIDTHS = { d: 1366, t: 820, m: 390 };
		var stage = hm.querySelector('.fw-vi-hm__stage');
		var frame = stage.querySelector('iframe');
		var info = hm.querySelector('.fw-vi-hm__info');
		var table = hm.querySelector('.fw-vi-hm__table');
		var st = { mode: hm.getAttribute('data-mode') || 'clicks', device: 'd', days: hm.getAttribute('data-days') || '30', from: hm.getAttribute('data-from') || '', to: hm.getAttribute('data-to') || '', ch: '' };

		[].forEach.call(hm.querySelectorAll('.fw-vi-seg[data-name="mode"] button'), function (b) {
			b.classList.toggle('is-active', b.getAttribute('data-value') === st.mode);
		});
		var ready = false;

		function layout() {
			var fw = WIDTHS[st.device];
			var avail = stage.clientWidth;
			var scale = Math.min(1, avail / fw);
			var shown = Math.max(480, Math.round(w.innerHeight * 0.72));

			frame.style.width = fw + 'px';
			frame.style.height = Math.round(shown / scale) + 'px';
			frame.style.transform = 'scale(' + scale + ')';
			stage.style.height = shown + 'px';
		}

		function show() {
			if (ready && frame.contentWindow) {
				frame.contentWindow.postMessage({ type: 'upvi:show', mode: st.mode, device: st.device, days: st.days, from: st.from, to: st.to, ch: st.ch }, w.location.origin);
			}
		}

		[].forEach.call(hm.querySelectorAll('.fw-vi-seg'), function (seg) {
			seg.addEventListener('click', function (e) {
				var b = e.target.closest('button');
				if (!b) {
					return;
				}
				[].forEach.call(seg.querySelectorAll('button'), function (x) {
					x.classList.toggle('is-active', x === b);
				});
				st[seg.getAttribute('data-name')] = b.getAttribute('data-value');
				layout();
				show();
			});
		});

		hm.querySelector('[data-name="ch"]').addEventListener('change', function (e) {
			st.ch = e.target.value;
			show();
		});

		var exp = hm.querySelector('[data-export]');
		if (exp) {
			exp.addEventListener('click', function () {
				if (ready && frame.contentWindow) {
					exp.disabled = true;
					frame.contentWindow.postMessage({ type: 'upvi:export' }, w.location.origin);
					w.setTimeout(function () {
						exp.disabled = false;
					}, 8000);
				}
			});
		}

		w.addEventListener('message', function (e) {
			if (e.origin !== w.location.origin || !e.data || e.source !== frame.contentWindow) {
				return;
			}

			if (e.data.type === 'upvi:image' && e.data.blob) {
				var link = hm.querySelector('.fw-vi-hm__save') || d.createElement('a');
				if (link.href) {
					w.URL.revokeObjectURL(link.href);
				}
				link.className = 'button button-primary fw-vi-hm__save';
				link.href = w.URL.createObjectURL(e.data.blob);
				link.download = e.data.name;
				link.textContent = L.saveImage + ' (' + Math.round(e.data.blob.size / 1024) + ' KB)';
				if (!link.parentNode) {
					hm.querySelector('[data-export]').insertAdjacentElement('afterend', link);
				}
				if (exp) {
					exp.disabled = false;
				}
				link.click();
				return;
			}

			if (e.data.type === 'upvi:ready') {
				ready = true;
				show();
			}

			if (e.data.type === 'upvi:info') {
				var m = e.data;

				info.textContent = m.views
					? (m.label ? m.label + ' · ' : '') + fmt(L.views, m.views.toLocaleString()) + (m.missing ? ' · ' + fmt(L.missing, m.missing.toLocaleString()) : '') + (m.low && L.low ? ' · ' + L.low : '')
					: L.none;
				info.classList.toggle('is-low', !!(m.views && m.low));

				if (!m.sections.length) {
					table.innerHTML = '<p class="description">' + esc(L.noSection) + '</p>';
					return;
				}

				var views = Math.max(1, m.views);
				var html = '<table class="widefat striped fw-vi-table"><thead><tr><th>' + esc(L.section) + '</th><th>' + esc(L.reach) + '</th><th class="num">' + esc(L.time) + '</th></tr></thead><tbody>';

				m.sections.forEach(function (s, i) {
					var p = Math.min(100, Math.round(100 * s.reached / views));
					html += '<tr><td><span class="fw-vi-num">' + (i + 1) + '</span> ' + esc(s.label) + '</td>'
						+ '<td><div class="fw-vi-bar"><span class="fw-vi-bar__fill" style="width:' + p + '%"></span><span class="fw-vi-bar__label">' + (m.views ? p + '%' : '—') + '</span></div></td>'
						+ '<td class="num">' + (s.reached ? seconds(s.ms / s.reached) : '—') + '</td></tr>';
				});

				table.innerHTML = html + '</tbody></table>';
			}
		});

		w.addEventListener('resize', layout);
		layout();
		frame.src = hm.getAttribute('data-src');
	}

	/* ---------------------------------------------------------------- picker */

	[].forEach.call(d.querySelectorAll('.fw-vi-picker[data-picker]'), function (root) {
		var C;
		try {
			C = JSON.parse(root.getAttribute('data-picker'));
		} catch (e) {
			return;
		}

		var T = C.l10n || {};
		var btn = root.querySelector('.fw-vi-picker__btn');
		var has = {};
		(C.data || []).forEach(function (x) {
			has[x] = true;
		});

		function pad(n) {
			return (n < 10 ? '0' : '') + n;
		}
		function ymd(dt) {
			return dt.getFullYear() + '-' + pad(dt.getMonth() + 1) + '-' + pad(dt.getDate());
		}
		function parse(s) {
			var p = String(s).split('-');
			return new Date(+p[0], +p[1] - 1, +p[2], 12);
		}

		var start = C.key === 'custom' || C.from === C.to ? C.from : '';
		var end = start ? C.to : '';
		var hover = '';
		var last = parse(C.to || C.max);
		var view = new Date(last.getFullYear(), last.getMonth() - 1, 1, 12); // the earlier of the two months shown
		var pop = null;

		function inRange(x) {
			var b = end || (start && hover) || '';
			if (!start || !b) {
				return false;
			}
			var lo = start < b ? start : b;
			var hi = start < b ? b : start;
			return x >= lo && x <= hi;
		}

		function month(first) {
			var html = '<div class="fw-vi-cal__month"><div class="fw-vi-cal__title">' + esc(C.months[first.getMonth()]) + ' ' + first.getFullYear() + '</div><div class="fw-vi-cal__grid" role="grid">';
			for (var i = 0; i < 7; i++) {
				html += '<span class="fw-vi-cal__dow" aria-hidden="true">' + esc(C.weekDays[(i + C.firstDay) % 7]) + '</span>';
			}
			var lead = (first.getDay() - C.firstDay + 7) % 7;
			for (i = 0; i < lead; i++) {
				html += '<span></span>';
			}
			for (var dt = new Date(first); dt.getMonth() === first.getMonth(); dt.setDate(dt.getDate() + 1)) {
				var x = ymd(dt);
				var off = x < C.min || x > C.max;
				var cls = ['fw-vi-cal__day'];
				if (has[x]) { cls.push('has-data'); }
				if (x === C.max) { cls.push('is-today'); }
				if (inRange(x)) { cls.push('in-range'); }
				if (x === start) { cls.push('is-start'); }
				if (x === (end || (start && hover)) || (x === start && !end && !hover)) { cls.push('is-end'); }
				html += '<button type="button" class="' + cls.join(' ') + '" data-day="' + x + '"' + (off ? ' disabled' : '') + ' aria-pressed="' + (inRange(x) || x === start ? 'true' : 'false') + '">' + dt.getDate() + '</button>';
			}
			return html + '</div></div>';
		}

		function render() {
			var second = new Date(view.getFullYear(), view.getMonth() + 1, 1, 12);
			var minM = parse(C.min);
			var maxM = parse(C.max);
			var canPrev = view > new Date(minM.getFullYear(), minM.getMonth(), 1, 12);
			var canNext = second < new Date(maxM.getFullYear(), maxM.getMonth(), 1, 12);

			var presets = C.presets.map(function (p) {
				return '<a href="' + esc(p[2]) + '" class="' + (p[0] === C.key ? 'is-active' : '') + '">' + esc(p[1]) + '</a>';
			}).join('');

			pop.innerHTML =
				'<div class="fw-vi-cal">'
				+ '<div class="fw-vi-cal__nav"><button type="button" class="fw-vi-cal__arrow" data-step="-1" aria-label="' + esc(T.prev) + '"' + (canPrev ? '' : ' disabled') + '>&lsaquo;</button>'
				+ '<button type="button" class="fw-vi-cal__arrow" data-step="1" aria-label="' + esc(T.next) + '"' + (canNext ? '' : ' disabled') + '>&rsaquo;</button></div>'
				+ '<div class="fw-vi-cal__months">' + month(view) + month(second) + '</div>'
				+ '<p class="fw-vi-cal__hint" aria-live="polite">' + esc(start && !end ? T.end : T.start) + ' ' + esc(T.hasData) + '</p>'
				+ '<p class="fw-vi-cal__kept">' + esc(T.kept) + '</p>'
				+ '</div>'
				+ '<div class="fw-vi-cal__side"><div class="fw-vi-cal__presets">' + presets + '</div>'
				+ '<div class="fw-vi-cal__actions"><button type="button" class="button" data-cancel>' + esc(T.cancel) + '</button>'
				+ '<button type="button" class="button button-primary" data-apply' + (start ? '' : ' disabled') + '>' + esc(T.apply) + '</button></div></div>';
		}

		function close() {
			if (pop) {
				pop.remove();
				pop = null;
			}
			btn.setAttribute('aria-expanded', 'false');
			d.removeEventListener('mousedown', outside, true);
			d.removeEventListener('keydown', key, true);
		}
		function outside(e) {
			if (pop && !root.contains(e.target)) {
				close();
			}
		}
		function key(e) {
			if (e.key === 'Escape') {
				close();
				btn.focus();
			}
		}

		function apply() {
			if (!start) {
				return;
			}
			var a = start;
			var b = end || start;
			if (a > b) {
				var t = a; a = b; b = t;
			}
			var u = new URL(C.url, w.location.href);
			u.searchParams.delete('days');
			u.searchParams.set('from', a);
			u.searchParams.set('to', b);
			w.location.href = u.toString();
		}

		function open() {
			pop = d.createElement('div');
			pop.className = 'fw-vi-picker__pop';
			pop.setAttribute('role', 'dialog');
			pop.setAttribute('aria-label', btn.textContent.trim());
			root.appendChild(pop);
			render();
			btn.setAttribute('aria-expanded', 'true');
			d.addEventListener('mousedown', outside, true);
			d.addEventListener('keydown', key, true);

			pop.addEventListener('click', function (e) {
				var t = e.target.closest('button');
				if (!t || t.disabled) {
					return;
				}
				if (t.hasAttribute('data-step')) {
					view = new Date(view.getFullYear(), view.getMonth() + parseInt(t.getAttribute('data-step'), 10), 1, 12);
					render();
				} else if (t.hasAttribute('data-day')) {
					var x = t.getAttribute('data-day');
					if (!start || end) {
						start = x;
						end = '';
					} else if (x < start) {
						end = start;
						start = x;
					} else {
						end = x;
					}
					hover = '';
					render();
					var again = pop.querySelector('[data-day="' + x + '"]');
					if (again) {
						again.focus();
					}
				} else if (t.hasAttribute('data-apply')) {
					apply();
				} else if (t.hasAttribute('data-cancel')) {
					close();
					btn.focus();
				}
			});
			pop.addEventListener('mouseover', function (e) {
				var t = e.target.closest('[data-day]');
				if (start && !end && t && !t.disabled && t.getAttribute('data-day') !== hover) {
					hover = t.getAttribute('data-day');
					render();
				}
			});

			var focus = pop.querySelector('.is-start') || pop.querySelector('.is-today') || pop.querySelector('.fw-vi-cal__day:not([disabled])');
			if (focus) {
				focus.focus();
			}
		}

		btn.addEventListener('click', function () {
			if (pop) {
				close();
			} else {
				open();
			}
		});
	});

	/* ---------------------------------------------------------------- live */

	var live = d.querySelector('[data-live]');

	if (live && A.live) {
		var count = live.querySelector('.fw-vi-live__count strong');
		var list = live.querySelector('.fw-vi-live__pages');

		var poll = function () {
			w.fetch(A.live, { credentials: 'same-origin', headers: { 'X-WP-Nonce': A.nonce } })
				.then(function (r) {
					return r.json();
				})
				.then(function (j) {
					count.textContent = j.visitors;

					if (!j.pages.length) {
						list.innerHTML = '<p class="description">' + esc(L.quiet) + '</p>';
						return;
					}

					var max = Math.max(1, j.pages[0].n);
					list.innerHTML = j.pages.map(function (p) {
						return '<div class="fw-vi-bar"><span class="fw-vi-bar__fill" style="width:' + Math.round(100 * p.n / max) + '%"></span><span class="fw-vi-bar__label"><code>' + esc(p.path) + '</code></span><span class="fw-vi-bar__n">' + p.n + '</span></div>';
					}).join('');
				})
				.catch(function () {});
		};

		poll();
		w.setInterval(poll, 15000);
	}
})(window, document);
