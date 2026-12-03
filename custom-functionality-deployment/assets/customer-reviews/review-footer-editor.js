(() => {
    const { count, rating } = window.cfpReviewFooterEditor;
    const { createElement } = window.wp.element;

    function FooterRatingPreview({ BlockEdit, blockProps }) {
        const { attributes, clientId, isSelected } = blockProps;
        const content = window.wp.data.useSelect((select) => {
            const block = select('core/block-editor').getBlock(clientId);
            return block && window.wp.blocks.getBlockContent
                ? window.wp.blocks.getBlockContent(block)
                : attributes.content;
        }, [clientId, attributes.content]);
        const token = '[cfp_review_footer_rating]';
        if (isSelected || typeof content !== 'string' || !content.includes(token)) {
            return createElement(BlockEdit, blockProps);
        }
        const preview = new DOMParser().parseFromString(content.replace(token, rating), 'text/html');
        return createElement('p', null, preview.body.textContent);
    }

    window.wp.hooks.addFilter('editor.BlockEdit', 'wg-cfp/review-footer-preview', (BlockEdit) => (props) => {
        const { name, attributes, isSelected } = props;
        if (name === 'core/html') {
            return createElement(FooterRatingPreview, { BlockEdit, blockProps: props });
        }
        const token = '[cfp_review_footer_count]';
        if (name !== 'generateblocks/headline' || isSelected || typeof attributes.content !== 'string' || !attributes.content.includes(token)) {
            return createElement(BlockEdit, props);
        }

        return createElement(BlockEdit, {
            ...props,
            attributes: { ...attributes, content: attributes.content.replace(token, count) },
        });
    });
})();
