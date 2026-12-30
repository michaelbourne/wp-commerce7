/**
 * Remove each crawler wine list once Commerce7 has drawn into the mount it describes.
 * A list sits directly after its mount. The page list falls back to #c7-content.
 * The lists stay in the HTML for agents that do not run JavaScript.
 */
(function () {
	var lists = document.querySelectorAll('.c7wp-seo-wines');

	function isMount(el) {
		if (!el) {
			return false;
		}
		var id = el.id || '';
		var className = typeof el.className === 'string' ? el.className : '';
		return id.indexOf('c7-') === 0 || /(^|\s)c7-/.test(className);
	}

	function watch(list) {
		var prev = list.previousElementSibling;
		var slot = isMount(prev) ? prev : document.getElementById('c7-content');

		if (!slot) {
			return;
		}

		function ready() {
			return !slot.isConnected || slot.childElementCount > 0;
		}

		function drop() {
			if (list.parentNode) {
				list.parentNode.removeChild(list);
			}
		}

		if (ready()) {
			drop();
			return;
		}

		var observer = new MutationObserver(function () {
			if (ready()) {
				observer.disconnect();
				drop();
			}
		});

		observer.observe(slot, { childList: true, subtree: true });
		if (slot.parentNode) {
			observer.observe(slot.parentNode, { childList: true });
		}
	}

	for (var i = 0; i < lists.length; i++) {
		watch(lists[i]);
	}
})();
