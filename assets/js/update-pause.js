// Explains the short pause after a plugin update instead of failing silently.
//
// For a short while after an update the server answers admin-ajax requests
// with HTTP 503 and { plugin_updating: true, retry_after: N }. This module
// catches those answers for every jQuery request on the page, shows one
// notice with a countdown, and says when the page can be used again.
// A dashboard page that was opened during the pause reloads by itself when
// the pause is over, unless a form on it was changed.
(function($) {
	'use strict';

	const NOTICE_ID = 'geweb-ai-update-pause-notice';

	const state = {
		readyAtMs: 0,
		message: '',
		timerId: 0,
		autoReload: false,
		formChanged: false,
	};

	function getConfig() {
		return globalThis.gewebAisearchUpdatePause ?? {};
	}

	// wp_localize_script() sends true as the string "1".
	function isOn(value) {
		return value === true || value === 1 || value === '1';
	}

	function t(key, fallback) {
		const translated = getConfig().i18n?.[key];
		return typeof translated === 'string' && translated.trim() !== '' ? translated : fallback;
	}

	function readPausePayload(xhr) {
		if (!xhr || Number(xhr.status) !== 503) {
			return null;
		}

		let data = xhr.responseJSON?.data;
		if (!data && typeof xhr.responseText === 'string' && xhr.responseText !== '') {
			try {
				data = JSON.parse(xhr.responseText)?.data;
			} catch {
				data = null;
			}
		}

		if (!data || data.plugin_updating !== true) {
			return null;
		}

		return {
			message: typeof data.message === 'string' ? data.message : '',
			retryAfter: Number(data.retry_after),
		};
	}

	function findNotice() {
		return document.getElementById(NOTICE_ID);
	}

	function placeNotice(notice) {
		const heading = document.querySelector('#wpbody-content .wrap > h1');
		if (heading) {
			heading.insertAdjacentElement('afterend', notice);
			return;
		}

		notice.classList.add('geweb-ai-update-pause-notice--floating');
		document.body.appendChild(notice);
	}

	function ensureNotice() {
		let notice = findNotice();
		if (!notice) {
			notice = document.createElement('div');
			notice.id = NOTICE_ID;
			notice.className = 'notice notice-warning geweb-ai-update-pause-notice';
			notice.appendChild(document.createElement('p'));
			placeNotice(notice);
		}

		notice.setAttribute('role', 'status');
		notice.setAttribute('aria-live', 'polite');
		let text = notice.querySelector('p');
		if (!text) {
			text = document.createElement('p');
			notice.appendChild(text);
		}

		return { notice, text };
	}

	function renderReloadButton(text) {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button button-small geweb-ai-update-pause-reload';
		button.textContent = t('reload', 'Reload page');
		button.addEventListener('click', () => globalThis.location.reload());
		text.append(' ', button);
	}

	function stopTimer() {
		if (state.timerId) {
			clearInterval(state.timerId);
			state.timerId = 0;
		}
	}

	function finishPause(notice, text) {
		stopTimer();
		if (state.autoReload && !state.formChanged) {
			text.textContent = t('reloading', 'The update is done. Reloading the page…');
			globalThis.location.reload();
			return;
		}

		notice.classList.remove('notice-warning');
		notice.classList.add('notice-success');
		text.textContent = t('ready', 'The update is done. Reload the page, or try again.');
		renderReloadButton(text);
	}

	function render() {
		const { notice, text } = ensureNotice();
		const secondsLeft = Math.ceil((state.readyAtMs - Date.now()) / 1000);
		if (secondsLeft <= 0) {
			finishPause(notice, text);
			return;
		}

		notice.classList.remove('notice-success');
		notice.classList.add('notice-warning');
		const message = state.message || t('message', 'AV-PvH AI Search is updating.');
		const countdown = t('countdown', 'Try again in %d s.').replace('%d', String(secondsLeft));
		text.textContent = message + ' ' + countdown;
	}

	function startPause(message, retryAfterSeconds) {
		const seconds = Number.isFinite(retryAfterSeconds) && retryAfterSeconds > 0 ? retryAfterSeconds : 5;
		state.readyAtMs = Math.max(state.readyAtMs, Date.now() + seconds * 1000);
		if (message) {
			state.message = message;
		}

		render();
		if (!state.timerId) {
			state.timerId = setInterval(render, 1000);
		}
	}

	function handleResponse(xhr) {
		const payload = readPausePayload(xhr);
		if (!payload) {
			return false;
		}

		startPause(payload.message, payload.retryAfter);
		return true;
	}

	$(document).ajaxError((event, xhr) => {
		handleResponse(xhr);
	});

	$(document).on('input change', 'form :input', () => {
		state.formChanged = true;
	});

	globalThis.gewebAisearchUpdatePauseHandler = { handleResponse, readPausePayload };

	$(() => {
		const config = getConfig();
		if (isOn(config.active)) {
			state.autoReload = isOn(config.autoReload);
			startPause(String(config.message || ''), Number(config.retryAfter));
		}
	});
})(jQuery);
