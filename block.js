(function (wc, wp) {
    const settings = wc.wcSettings.getSetting('mintkit_data', {});
    if (!settings.title) return;
    const content = wp.element.createElement('span', null, settings.description);
    wc.wcBlocksRegistry.registerPaymentMethod({
        name: 'mintkit',
        label: settings.title,
        ariaLabel: settings.title,
        content, edit: content,
        canMakePayment: ({cartTotals}) => cartTotals.currency_code === settings.currency && Number(cartTotals.total_price) > 0,
        supports: {features: ['products']}
    });
})(window.wc, window.wp);
