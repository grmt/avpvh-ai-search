/**
 * A page opened from a search result (?geweb_ai_find=term): mark every place
 * the term occurs, scroll to the first one, and offer previous / next.
 * geweb_ai_find_mode is "word" (whole words), "phrase" (the exact phrase) or
 * empty (words that start with the search terms).
 */
(function () {
	'use strict';

	const MAX_MARKS = 500;
	const MARK_CLASS = 'geweb-ai-find-mark';
	const CURRENT_CLASS = 'geweb-ai-find-mark--current';
	const SKIPPED_TAGS = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEXTAREA', 'INPUT', 'SELECT', 'OPTION', 'MARK']);
	const SKIPPED_AREAS = '#wpadminbar, #geweb-ai-modal, .geweb-ai-find-bar, .geweb-ai-page-match-preview';
	const LETTER_OR_DIGIT = String.raw`[\p{L}\p{N}]`;

	function escapeRegExp(text) {
		return text.replaceAll(/[.*+?^${}()|[\]\\]/g, String.raw`\$&`);
	}

	/** The pattern for the search terms, matching the way the search box matched them. */
	function buildPattern(query, mode) {
		const words = query.split(/\s+/u).filter((word) => word !== '').map(escapeRegExp);
		if (words.length === 0) {
			return null;
		}
		const before = `(?<!${LETTER_OR_DIGIT})`;
		const after = mode === '' ? '' : `(?!${LETTER_OR_DIGIT})`;
		const body = mode === 'phrase' ? words.join(String.raw`\s+`) : `(?:${words.join('|')})`;
		return new RegExp(before + body + after, 'giu');
	}

	function isSearchable(node) {
		const parent = node.parentElement;
		if (!parent || SKIPPED_TAGS.has(parent.tagName) || parent.closest(SKIPPED_AREAS)) {
			return false;
		}
		return typeof parent.checkVisibility !== 'function' || parent.checkVisibility();
	}

	function textNodes(root) {
		const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
			acceptNode: (node) => (node.textContent.trim() !== '' && isSearchable(node) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT),
		});
		const nodes = [];
		while (walker.nextNode()) {
			nodes.push(walker.currentNode);
		}
		return nodes;
	}

	/** Wrap each match in one text node in a <mark>; returns the marks in page order. */
	function markNode(node, pattern) {
		const text = node.textContent;
		const matches = [...text.matchAll(pattern)];
		if (matches.length === 0) {
			return [];
		}
		const fragment = document.createDocumentFragment();
		const marks = [];
		let position = 0;
		for (const match of matches) {
			fragment.append(text.slice(position, match.index));
			const mark = document.createElement('mark');
			mark.className = MARK_CLASS;
			mark.textContent = match[0];
			fragment.append(mark);
			marks.push(mark);
			position = match.index + match[0].length;
		}
		fragment.append(text.slice(position));
		node.replaceWith(fragment);
		return marks;
	}

	function markAll(root, pattern) {
		const marks = [];
		for (const node of textNodes(root)) {
			if (marks.length >= MAX_MARKS) {
				break;
			}
			marks.push(...markNode(node, pattern));
		}
		return marks;
	}

	function unmarkAll(marks) {
		for (const mark of marks) {
			const parent = mark.parentNode;
			if (parent) {
				mark.replaceWith(document.createTextNode(mark.textContent));
				parent.normalize();
			}
		}
	}

	function button(label, title, onClick) {
		const element = document.createElement('button');
		element.type = 'button';
		element.className = 'geweb-ai-find-bar-button';
		element.textContent = label;
		element.title = title;
		element.setAttribute('aria-label', title);
		element.addEventListener('click', onClick);
		return element;
	}

	/** The floating bar: the term, "3 / 12", previous, next and close. */
	function createBar(query, marks) {
		const bar = document.createElement('div');
		bar.className = 'geweb-ai-find-bar';
		bar.setAttribute('role', 'region');
		bar.setAttribute('aria-label', 'Search term on this page');

		const term = document.createElement('span');
		term.className = 'geweb-ai-find-bar-term';
		term.textContent = query;
		const count = document.createElement('span');
		count.className = 'geweb-ai-find-bar-count';
		count.setAttribute('aria-live', 'polite');

		let current = -1;
		const show = (index) => {
			marks[current]?.classList.remove(CURRENT_CLASS);
			current = (index + marks.length) % marks.length;
			marks[current].classList.add(CURRENT_CLASS);
			marks[current].scrollIntoView({ block: 'center', behavior: 'smooth' });
			count.textContent = `${current + 1} / ${marks.length}`;
		};
		const close = () => {
			unmarkAll(marks);
			bar.remove();
			const url = new URL(globalThis.location.href);
			url.searchParams.delete('geweb_ai_find');
			url.searchParams.delete('geweb_ai_find_mode');
			globalThis.history.replaceState(globalThis.history.state, '', url);
		};

		bar.append(
			term,
			count,
			button('▲', 'Previous', () => show(current - 1)),
			button('▼', 'Next', () => show(current + 1)),
			button('✕', 'Close', close),
		);
		document.body.append(bar);
		show(0);
	}

	function run() {
		const params = new URLSearchParams(globalThis.location.search);
		const query = String(params.get('geweb_ai_find') || '').trim();
		const pattern = query === '' ? null : buildPattern(query, String(params.get('geweb_ai_find_mode') || ''));
		if (!pattern) {
			return;
		}
		const root = document.querySelector('main, article, .entry-content, #content') || document.body;
		const marks = markAll(root, pattern);
		if (marks.length > 0) {
			createBar(query, marks);
		}
	}

	globalThis.GewebAiPageFind = { buildPattern };

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', run);
	} else {
		run();
	}
})();
