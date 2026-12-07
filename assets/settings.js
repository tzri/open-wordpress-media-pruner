(() => {
	const info = document.querySelector('.owmp-info');
	if (!info) return;

	const trigger = info.querySelector('summary');
	let pinned = false;

	function close() {
		pinned = false;
		info.open = false;
	}

	info.addEventListener('pointerenter', (event) => {
		if (event.pointerType === 'mouse') info.open = true;
	});
	info.addEventListener('pointerleave', (event) => {
		if (event.pointerType === 'mouse' && !pinned && !trigger.matches(':focus-visible')) close();
	});
	trigger.addEventListener('focus', () => {
		if (trigger.matches(':focus-visible')) info.open = true;
	});
	trigger.addEventListener('blur', close);
	trigger.addEventListener('click', (event) => {
		event.preventDefault();
		pinned = !pinned;
		info.open = pinned;
	});
	document.addEventListener('pointerdown', (event) => {
		if (!info.contains(event.target)) close();
	});
	document.addEventListener('keydown', (event) => {
		if (event.key === 'Escape' && info.open) close();
	});
})();
