define([
    'Magento_Checkout/js/view/payment/default'
], function (Component) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Suawave_Payment/payment/suawave',
            selectedCoin: ''
        },

        initObservable: function () {
            this._super().observe(['selectedCoin']);

            if (!this.selectedCoin() && this.getCoins().length) {
                this.selectedCoin(this.getCoins()[0].value);
            }

            return this;
        },

        getSettings: function () {
            var payment = window.checkoutConfig.payment || {};

            return payment.suawave || {};
        },

        getCoins: function () {
            return this.getSettings().coins || [];
        },

        hasCoinChoice: function () {
            return this.getCoins().length > 1;
        },

        getSingleCoinLabel: function () {
            var coins = this.getCoins();

            return coins.length === 1 ? coins[0].label : '';
        },

        getLogoUrl: function () {
            return this.getSettings().logo || '';
        },

        getData: function () {
            return {
                method: this.getCode(),
                'additional_data': {
                    'suawave_ticker': this.selectedCoin()
                }
            };
        }
    });
});
