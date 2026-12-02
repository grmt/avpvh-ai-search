/**
 * "Your Gemini key" in the workspace toolbar: save or remove the user's own key.
 * The key is sent once to the server and never shown again; only its last
 * four characters come back.
 */
(function () {
	'use strict';

	function statusText(hint) {
		return hint
			? `Your key ${hint} is saved. Your AI questions are billed to it.`
			: 'No key saved. Searching works without one; to ask the AI, add your own key.';
	}

	async function post(panel, action, fields) {
		const body = new URLSearchParams({ action, nonce: panel.dataset.nonce || '', ...fields });
		const response = await fetch(panel.dataset.ajaxUrl || '/wp-admin/admin-ajax.php', {
			method: 'POST',
			credentials: 'same-origin',
			body,
		});
		const json = await response.json().catch(() => null);
		if (!json || !json.success) {
			throw new Error(json?.data?.message || 'The key could not be saved. Please try again.');
		}
		return json.data || {};
	}

	function bind(panel) {
		const form = panel.querySelector('.geweb-ai-user-key-form');
		const input = panel.querySelector('#geweb-ai-user-key-input');
		const status = panel.querySelector('.geweb-ai-user-key-status');
		const remove = panel.querySelector('.geweb-ai-user-key-delete');
		const show = (hint) => {
			status.textContent = statusText(hint);
			status.classList.remove('is-error');
			remove.hidden = !hint;
		};
		const fail = (error) => {
			status.textContent = error.message;
			status.classList.add('is-error');
		};

		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			status.textContent = 'Checking the key with Google…';
			status.classList.remove('is-error');
			try {
				const data = await post(panel, 'geweb_save_user_gemini_key', { api_key: input.value.trim() });
				input.value = '';
				show(data.hint || '');
				const own = panel.querySelector('.geweb-ai-key-choice-own');
				if (own) {
					own.hidden = false;
				}
			} catch (error) {
				fail(error);
			}
		});
		remove.addEventListener('click', async () => {
			try {
				show((await post(panel, 'geweb_delete_user_gemini_key', {})).hint || '');
			} catch (error) {
				fail(error);
			}
		});
	}

	/** The one key the answers use, and asking a group for a shared key. */
	function bindChoice(panel) {
		const status = panel.querySelector('.geweb-ai-user-key-status');
		const report = (message, isError) => {
			status.textContent = message;
			status.classList.toggle('is-error', isError);
		};
		panel.querySelectorAll('input[name="geweb_ai_key_choice"]').forEach((radio) => {
			radio.addEventListener('change', async () => {
				try {
					await post(panel, 'geweb_choose_gemini_key', { choice: radio.value });
					report('Your AI answers now use: ' + (radio.labels?.[0]?.textContent.trim() || radio.value), false);
				} catch (error) {
					report(error.message, true);
				}
			});
		});
		const request = panel.querySelector('.geweb-ai-key-request');
		request?.addEventListener('submit', async (event) => {
			event.preventDefault();
			try {
				const data = await post(panel, 'geweb_request_gemini_key', {
					node: request.elements.node.value,
					note: request.elements.note.value,
				});
				request.elements.note.value = '';
				report(data.message || 'Request sent.', false);
			} catch (error) {
				report(error.message, true);
			}
		});
	}

	function run() {
		document.querySelectorAll('.geweb-ai-user-key').forEach((panel) => {
			bind(panel);
			bindChoice(panel);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', run);
	} else {
		run();
	}
})();
