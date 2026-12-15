(function () {
	'use strict';

	// Room code popup: room.html?ctx=… (API ops room_bootstrap, room_send).
	var tg = window.Telegram && window.Telegram.WebApp;
	var ctx = new URLSearchParams(window.location.search).get('ctx') || '';
	var API_URL = '../webapp_api.php';
	var CODE_RE = /^[A-Z0-9]{6}$/;

	var boot = null;
	var busy = false;
	var closed = false;

	function $(id) {
		return document.getElementById(id);
	}

	var el = {
		form: $('form'),
		fields: $('fields'),
		loading: $('loading'),
		banner: $('error'),
		subtitle: $('subtitle'),
		code: $('code'),
		code_error: $('code-error'),
		info: $('info'),
		submit: $('submit'),
		cancel: $('cancel')
	};

	function setError(target, message) {
		target.textContent = message || '';
		target.hidden = !message;
	}

	// Same rule as the server: trimmed, upper case, exactly 6 of A–Z and 0–9.
	function normalized() {
		return el.code.value.trim().toUpperCase();
	}

	function lockForm(message) {
		closed = true;
		el.fields.disabled = true;
		el.submit.disabled = true;
		if (message) {
			setError(el.banner, message);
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
		el.subtitle.textContent = data.tournament.title + ' · №' + data.tournament.id + ' · старт в ' + data.tournament.starts_at;
		el.info.textContent = 'Получат: ' + data.recipients + ' (все игроки турнира, включая запасных).'
			+ (data.repeat ? ' Код уже отправляли: игроки получат сообщение «Код комнаты обновлён».' : '');
		el.loading.hidden = true;
		el.fields.hidden = false;
		el.fields.disabled = false;
		el.submit.disabled = false;
	}

	el.code.addEventListener('input', function () {
		var pos = el.code.selectionStart;
		el.code.value = el.code.value.toUpperCase();
		if (pos !== null) {
			el.code.setSelectionRange(pos, pos);
		}
		setError(el.code_error, '');
		el.code.classList.remove('bad');
	});

	el.cancel.addEventListener('click', function () {
		// «Отмена» only closes the window; nothing is sent.
		if (tg) {
			tg.close();
		}
	});

	el.form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (busy || closed || el.submit.disabled) {
			return;
		}
		setError(el.banner, '');
		var code = normalized();
		if (!CODE_RE.test(code)) {
			setError(el.code_error, 'Код комнаты — ровно 6 символов: латинские буквы и цифры.');
			el.code.classList.add('bad');
			return;
		}
		busy = true;
		el.submit.disabled = true;
		el.submit.textContent = 'Отправляю…';
		api('room_send', { code: code }).then(function () {
			lockForm('');
			if (tg) {
				tg.close();
			}
		}, function (err) {
			busy = false;
			el.submit.disabled = false;
			el.submit.textContent = 'Отправить';
			var reason = err.data && err.data.reason;
			if (reason === 'expired' || reason === 'forbidden') {
				lockForm(err.message);
				return;
			}
			if (err.data && err.data.field === 'code') {
				setError(el.code_error, err.message);
				el.code.classList.add('bad');
				return;
			}
			setError(el.banner, err.message);
		});
	});

	if (!tg || !tg.initData) {
		el.loading.hidden = true;
		setError(el.banner, 'Открой окно кнопкой в Telegram.');
		return;
	}
	tg.ready();
	tg.expand();
	api('room_bootstrap').then(start, function (err) {
		el.loading.hidden = true;
		lockForm(err.message);
		el.cancel.disabled = false;
	});
}());
