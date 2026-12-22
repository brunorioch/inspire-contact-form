/* INSPIRE Contact Form: the block, shown in the editor exactly as the server renders it. */
((blocks, element, blockEditor, ServerSideRender) => {
	blocks.registerBlockType('inspire/contact-form', {
		edit: () => element.createElement(
			'div',
			blockEditor.useBlockProps(),
			// inert: the preview is for looking at, not filling in.
			element.createElement('div', { inert: 'true' }, element.createElement(ServerSideRender, { block: 'inspire/contact-form' }))
		),
		save: () => null,
	});
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.serverSideRender);
