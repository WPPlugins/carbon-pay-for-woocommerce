/**
 * Block checkout payment method (design 2a). Mirrors templates/checkout/label.php, fieldset.php and
 * templates/partials/power-sources.php.
 * Label: mark · «کربن» | «پرداخت با قدرت خرید». Content: purchasing-power chips, mobile and national
 * code, secure-page note. WooCommerce mounts the content only while Carbon is selected, so the two
 * fields never appear for, or block, another payment method. They reach Gateway::process_payment()
 * as payment data under the same names the classic form uses.
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else if (root.wc && root.wc.wcBlocksRegistry) {
        api.register(root);
    }
})(typeof self !== 'undefined' ? self : this, function () {
    var NAME = 'WC_Carbon_Pay';

    var SOURCES = [
        ['ph-wallet', 'پول نقد'],
        ['ph-coins', 'طلا و نقره'],
        ['ph-currency-circle-dollar', 'رمزارز'],
        ['ph-hand-coins', 'اعتبار و تسهیلات']
    ];

    var FIELDS = [
        {
            id: 'carbon_mobile',
            label: 'موبایل',
            icon: 'ph-device-mobile',
            type: 'tel',
            autoComplete: 'tel',
            maxLength: 11,
            placeholder: '۰۹۱۲ ۳۴۵ ۶۷۸۹',
            required: 'شماره موبایل یک گزینه الزامی است.',
            invalid: 'شماره موبایل خود را صحیح وارد کنید.',
            isValid: function (value) { return /^09\d{9}$/.test(value); }
        },
        {
            id: 'carbon_national_code',
            label: 'کد ملی',
            icon: 'ph-identification-card',
            type: 'text',
            autoComplete: 'off',
            maxLength: 10,
            placeholder: '۰۰۱۲۳۴۵۶۷۸',
            required: 'کد ملی یک گزینه الزامی است.',
            invalid: 'کد ملی خود را صحیح وارد کنید.',
            isValid: isNationalCode
        }
    ];

    /** Persian and Arabic digits to Latin, without spaces and dashes; as Support\PersianText does. */
    function normalize(value) {
        return String(value || '')
            .replace(/[۰-۹]/g, function (d) { return String(d.charCodeAt(0) - 0x06F0); })
            .replace(/[٠-٩]/g, function (d) { return String(d.charCodeAt(0) - 0x0660); })
            .replace(/[\s\u200c-]/g, '');
    }

    /** As Support\Validation::nationalCode(), which decides; this only saves the payer a round trip. */
    function isNationalCode(code) {
        if (!/^\d{10}$/.test(code) || /^(\d)\1{9}$/.test(code)) {
            return false;
        }
        var sum = 0;
        for (var i = 0; i < 9; i++) {
            sum += Number(code[i]) * (10 - i);
        }
        var rest = sum % 11;

        return Number(code[9]) === (rest < 2 ? rest : 11 - rest);
    }

    /** @returns {Object<string, string>} field id => message; empty when valid. */
    function validate(values) {
        var errors = {};
        FIELDS.forEach(function (field) {
            var value = normalize(values[field.id]);
            if (value === '') {
                errors[field.id] = field.required;
            } else if (!field.isValid(value)) {
                errors[field.id] = field.invalid;
            }
        });

        return errors;
    }

    /** Answer to WooCommerce's payment-setup event. */
    function paymentSetup(values, responseTypes) {
        var errors = validate(values);
        var messages = Object.keys(errors).map(function (id) { return errors[id]; });
        if (messages.length) {
            return { type: responseTypes.ERROR, message: messages.join(' ') };
        }
        var data = {};
        FIELDS.forEach(function (field) { data[field.id] = normalize(values[field.id]); });

        return { type: responseTypes.SUCCESS, meta: { paymentMethodData: data } };
    }

    function buildPaymentMethod(win) {
        var element = win.wp.element;
        var el = element.createElement;
        var decode = win.wp.htmlEntities.decodeEntities;
        var settings = win.wc.wcSettings.getSetting(NAME + '_data', {});
        var title = decode(settings.title || 'کربن — پرداخت با قدرت خرید');

        function icon(classes) {
            return el('i', { className: classes, 'aria-hidden': 'true' });
        }

        function Label() {
            return el(
                'span',
                { className: 'carbon-pay cp-option-label' },
                el('span', { className: 'cp-mark', 'aria-hidden': 'true' }),
                el('b', { className: 'cp-option-label__brand' }, 'کربن'),
                el('span', { className: 'cp-option-label__sep', 'aria-hidden': 'true' }),
                el('span', { className: 'cp-option-label__text' }, 'پرداخت با قدرت خرید')
            );
        }

        function Field(props) {
            var field = props.field;
            var errorId = field.id + '_err';

            return el(
                'div',
                { className: 'cp-field' + (props.error ? ' is-invalid' : '') },
                el('label', { className: 'cp-label', htmlFor: field.id }, field.label, el('span', { className: 'cp-req', 'aria-hidden': 'true' }, '*')),
                el(
                    'div',
                    { className: 'cp-control' },
                    icon('ph ' + field.icon),
                    el('input', {
                        className: 'cp-input',
                        id: field.id,
                        type: field.type,
                        inputMode: 'numeric',
                        dir: 'ltr',
                        autoComplete: field.autoComplete,
                        maxLength: field.maxLength,
                        placeholder: field.placeholder,
                        value: props.value,
                        'aria-required': 'true',
                        'aria-invalid': props.error ? 'true' : undefined,
                        'aria-describedby': errorId,
                        onChange: function (event) { props.onChange(field.id, event.target.value); }
                    }),
                    icon('ph-fill ph-warning-circle cp-control__end')
                ),
                el('p', { className: 'cp-error', id: errorId, 'aria-live': 'polite' }, props.error ? icon('ph-fill ph-warning-circle') : null, props.error || null)
            );
        }

        function Content(props) {
            var valueState = element.useState({ carbon_mobile: settings.mobile || '', carbon_national_code: settings.national_code || '' });
            var errorState = element.useState({});
            var values = valueState[0];
            var onPaymentSetup = props.eventRegistration && props.eventRegistration.onPaymentSetup;
            var responseTypes = props.emitResponse && props.emitResponse.responseTypes;

            element.useEffect(function () {
                if (!onPaymentSetup) {
                    return undefined; // The block editor's preview.
                }

                return onPaymentSetup(function () {
                    errorState[1](validate(values));

                    return paymentSetup(values, responseTypes);
                });
            }, [onPaymentSetup, values]);

            function change(id, value) {
                var next = {};
                next[id] = value;
                valueState[1](Object.assign({}, values, next));
                next = Object.assign({}, errorState[0]);
                delete next[id];
                errorState[1](next);
            }

            return el(
                'div',
                { className: 'carbon-pay cp-checkout cp-checkout--blocks' },
                el(
                    'div',
                    { className: 'cp-power' },
                    el('span', { className: 'cp-power__label', id: 'cp-power-label' }, 'قدرت خرید شما در کربن'),
                    el(
                        'ul',
                        { className: 'cp-chips', 'aria-labelledby': 'cp-power-label' },
                        SOURCES.map(function (source) {
                            return el('li', { key: source[0], className: 'cp-chip' }, icon('ph ' + source[0]), source[1]);
                        })
                    )
                ),
                el(
                    'div',
                    { className: 'cp-fields' },
                    FIELDS.map(function (field) {
                        return el(Field, { key: field.id, field: field, value: values[field.id], error: errorState[0][field.id], onChange: change });
                    })
                ),
                el(
                    'p',
                    { className: 'cp-secure-note' },
                    icon('ph-fill ph-lock-simple'),
                    el('span', null, 'پس از ثبت سفارش، پرداخت را در صفحه امن کربن کامل می‌کنید.')
                )
            );
        }

        return {
            name: NAME,
            label: el(Label, null),
            content: el(Content, null),
            edit: el(Content, null),
            canMakePayment: function () {
                return true;
            },
            ariaLabel: title,
            placeOrderButtonLabel: decode(settings.button_label || 'پرداخت با کربن'),
            supports: {
                features: Array.isArray(settings.supports) ? settings.supports : ['products']
            }
        };
    }

    return {
        NAME: NAME,
        SOURCES: SOURCES,
        normalize: normalize,
        validate: validate,
        paymentSetup: paymentSetup,
        buildPaymentMethod: buildPaymentMethod,
        register: function (win) {
            win.wc.wcBlocksRegistry.registerPaymentMethod(buildPaymentMethod(win));
        }
    };
});
