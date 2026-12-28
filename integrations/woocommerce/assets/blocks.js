(function () {
    'use strict';
    var registry = window.wc && window.wc.wcBlocksRegistry;
    var settings = window.wc && window.wc.wcSettings;
    var element = window.wp && window.wp.element;
    var entities = window.wp && window.wp.htmlEntities;
    if (!registry || !settings || !element || !entities) {
        return;
    }
    var h = element.createElement;
    var data = settings.getSetting('suawave_data', {});
    var title = entities.decodeEntities(data.title || 'Pay with crypto');
    var description = entities.decodeEntities(data.description || '');
    var coins = Array.isArray(data.coins) ? data.coins : [];
    var field = data.field || 'suawave_coin';
    var Label = function () {
        var parts = [h('span', { key: 'title' }, title)];
        if (data.logo) {
            parts.push(h('img', { key: 'logo', src: data.logo, alt: 'Suawave', style: { height: '22px', width: 'auto', marginLeft: 'auto' } }));
        }
        return h('span', { style: { display: 'flex', alignItems: 'center', width: '100%', gap: '8px' } }, parts);
    };
    var Content = function (props) {
        var state = element.useState(coins.length ? coins[0].value : '');
        var coin = state[0];
        var setCoin = state[1];
        var registration = props && props.eventRegistration;
        var responses = props && props.emitResponse;
        var subscribe = registration && (registration.onPaymentSetup || registration.onPaymentProcessing);
        element.useEffect(function () {
            if (!subscribe || !responses) {
                return undefined;
            }
            return subscribe(function () {
                var paymentData = {};
                paymentData[field] = coin;
                return { type: responses.responseTypes.SUCCESS, meta: { paymentMethodData: paymentData } };
            });
        }, [subscribe, responses, coin]);
        var children = [];
        if (description) {
            children.push(h('p', { key: 'description' }, description));
        }
        if (coins.length > 1) {
            children.push(h('label', { key: 'label', htmlFor: 'suawave-coin', style: { display: 'block', marginBottom: '4px' } }, data.chooseLabel || 'Pay with'));
            children.push(h('select', {
                key: 'select',
                id: 'suawave-coin',
                value: coin,
                onChange: function (event) {
                    setCoin(event.target.value);
                },
                style: { width: '100%', padding: '8px' }
            }, coins.map(function (option) {
                return h('option', { key: option.value, value: option.value }, option.label);
            })));
        }
        return h('div', null, children);
    };
    registry.registerPaymentMethod({
        name: 'suawave',
        label: h(Label, null),
        ariaLabel: title,
        content: h(Content, null),
        edit: h(Content, null),
        canMakePayment: function () {
            return true;
        },
        supports: {
            features: data.supports || ['products']
        }
    });
})();
