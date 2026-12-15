(function () {
	'use strict';

	// Solo player popup: solo.html?ctx=… (API ops solo_bootstrap, solo_remove).
	var tg = window.Telegram && window.Telegram.WebApp;
	var ctx = new URLSearchParams(window.location.search).get('ctx') || '';
	var API_URL = '../webapp_api.php';

	var boot = null;
	var busy = false;
	var closed = false;

	function $(id) {
		return document.getElementById(id);
	}

	var el = {
		banner: $('error'),
		loading: $('loading'),
		card: $('card'),
		who: $('who'),
		level: $('level'),
		signed: $('signed'),
		status: $('status'),
		tournament: $('tournament'),
		actions: $('actions'),
		reserve_row: $('reserve-row'),
		reserve: $('reserve'),
		notify_row: $('notify-row'),
		notify: $('notify'),
		remove: $('remove'),
		confirm: $('confirm'),
		confirm_text: $('confirm-text'),
		yes: $('yes'),
		cancel: $('cancel')
	};

	function setError(message) {
		el.banner.textContent = message || '';
		el.banner.hidden = !message;
	}

	function lockCard(message) {
		closed = true;
		el.notify.disabled = true;
		el.reserve.disabled = true;
		el.remove.disabled = true;
		el.yes.disabled = true;
		el.cancel.disabled = true;
		if (message) {
			setError(message);
		}
	}

	function api(op, extra) {
		var body = Object.assign({ op: op, ctx: ctx, init_data: tg ? tg.initData : '' }, extra || {});
		return fetch(API_URL, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(body)
		}).then(function (res) {
			return res.json().catch(function () {
				return { ok: false, error: 'Не получилось связаться с ботом. Попробуй ещё раз.' };
			}).then(function (data) {
				if (!res.ok || !data || data.ok === false) {
					var err = new Error((data && data.error) || 'Ошибка запроса');
					err.data = data || {};
					throw err;
				}
				return data;
			});
		}, function () {
			var err = new Error('Нет связи. Проверь интернет и попробуй ещё раз.');
			err.data = {};
			throw err;
		});
	}

	function start(data) {
		boot = data;
		var p = data.player;
		el.who.textContent = '';
		el.who.appendChild(document.createTextNode('🙋 ' + p.name));
		if (p.username) {
			var u = document.createElement('span');
			u.className = 'u';
			u.textContent = ' (' + p.username + ')';
			el.who.appendChild(u);
		}
		el.level.textContent = 'lvl.' + p.level + ' · ' + p.level_name;
		el.signed.hidden = !p.signed_up;
		el.signed.textContent = p.signed_up ? 'Записался: ' + p.signed_up : '';
		el.status.textContent = 'Статус: ' + p.status;
		el.reserve.checked = !!p.reserve_manual;
		el.tournament.textContent = '🏆 ' + data.tournament.title + ' · №' + data.tournament.id;
		el.notify_row.hidden = !p.linked;
		el.loading.hidden = true;
		el.card.hidden = false;
	}

	function showConfirm(show) {
		el.actions.hidden = show;
		el.confirm.hidden = !show;
		if (show) {
			// Unchecked each time the confirm step opens.
			el.notify.checked = false;
			el.confirm_text.textContent = 'Удалить ' + boot.player.name + ' из турнира «' + boot.tournament.title + '»?';
		}
	}

	// «Запасной» is saved at once; on an error the checkbox goes back to what the server has.
	el.reserve.addEventListener('change', function () {
		if (busy || closed) {
			el.reserve.checked = !el.reserve.checked;
			return;
		}
		var wanted = el.reserve.checked;
		busy = true;
		setError('');
		el.reserve.disabled = true;
		api('solo_reserve', { reserve: wanted }).then(function (data) {
			busy = false;
			el.reserve.disabled = closed;
			el.reserve.checked = !!data.reserve_manual;
			el.status.textContent = 'Статус: ' + data.status;
		}, function (err) {
			busy = false;
			el.reserve.disabled = false;
			el.reserve.checked = !wanted;
			var reason = err.data && err.data.reason;
			if (reason === 'expired' || reason === 'forbidden') {
				lockCard(err.message);
				return;
			}
			setError(err.message);
		});
	});
	el.remove.addEventListener('click', function () {
		if (!closed) {
			setError('');
			showConfirm(true);
		}
	});
	el.cancel.addEventListener('click', function () {
		if (!closed) {
			showConfirm(false);
		}
	});
	el.yes.addEventListener('click', function () {
		if (busy || closed) {
			return;
		}
		busy = true;
		setError('');
		el.yes.disabled = true;
		el.cancel.disabled = true;
		var notify = !el.notify_row.hidden && el.notify.checked;
		api('solo_remove', { notify: notify }).then(function () {
			lockCard('');
			if (tg) {
				tg.close();
			}
		}, function (err) {
			busy = false;
			el.yes.disabled = false;
			el.cancel.disabled = false;
			var reason = err.data && err.data.reason;
			if (reason === 'expired' || reason === 'forbidden') {
				lockCard(err.message);
				return;
			}
			setError(err.message);
		});
	});

	if (!tg || !tg.initData) {
		el.loading.hidden = true;
		setError('Открой карточку кнопкой в Telegram.');
		return;
	}
	tg.ready();
	tg.expand();
	api('solo_bootstrap').then(start, function (err) {
		el.loading.hidden = true;
		lockCard(err.message);
	});
}());
