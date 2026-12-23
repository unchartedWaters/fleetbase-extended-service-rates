import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action, get, set } from '@ember/object';
import { inject as service } from '@ember/service';
import { getOwner } from '@ember/application';
import serializeArray from '@fleetbase/ember-core/utils/serialize-model-array';
import { ratingApiFor } from '../../services/rating-api';
import { refusalText } from '../../utils/rating-text';
import { formatMoney } from '../../utils/money';

const RULE = 'extended-service-rates';
// Fleet-Ops triggers this on its order-creation service when the quotes should be asked for again.
const QUOTE_REFRESH = 'service-quote-refresh-requested';

// The extension's inputs on the order form's details panel (registry
// fleet-ops:component:order:form:details, which passes @order). They are stored in
// order.meta.extended_service_rates = { service_rate, row, attributes, customer }, which the order and
// service-quotes/preliminary requests already carry as `meta`. The panel renders only when the
// company has the extension enabled, and removes the entry when it does not. A failed request
// shows its reason with a button to ask again.
export default class OrderFormExtendedServiceRatesInputsComponent extends Component {
    @service intl;

    @tracked options = null;
    @tracked serviceRate = '';
    @tracked row = '';
    @tracked attributes = {};
    @tracked prices = {};

    @tracked failure = null;
    // The reminder to choose a rate method turns red only once the user has changed the field.
    @tracked serviceRateTouched = false;

    #load = 0;
    #priced = 0;
    #asked = null;

    get failureText() {
        return refusalText(this.intl, this.failure);
    }

    constructor(owner, args) {
        super(owner, args);
        // This component renders in Fleet-Ops' page, so it has the host's services and nothing of the engine's.
        this.ratingApi = ratingApiFor(owner);
        this.load();
        // Fleet-Ops' order-creation service (addon/services/order-creation.js:73-89) runs these rules
        // in order-validation.validate, which new.js:61 checks before saving. It is optional: where
        // the engine cannot reach it, the inline warning is the only guard.
        this.rules = getOwner(this).lookup('service:order-creation');
        this.rules?.setOrderValidationRule?.(RULE, () => !this.serviceRateMissing);
        // The prices follow the order, so they are asked for again when Fleet-Ops asks for its quotes again.
        this.rules?.on?.(QUOTE_REFRESH, this.requestPrices);
    }

    requestPrices = () => {
        this.loadPrices();
    };

    willDestroy() {
        super.willDestroy(...arguments);
        this.rules?.clearOrderValidationRule?.(RULE);
        this.rules?.off?.(QUOTE_REFRESH, this.requestPrices);
    }

    // Several service rates and none chosen: the server could not price the order.
    get serviceRateMissing() {
        return this.enabled && this.serviceRates.length > 1 && this.serviceRate === '';
    }

    get customerUuid() {
        const { order } = this.args;

        // get() so a plain object, not only a tracked model, is watched by {{did-update}}.
        return get(order ?? {}, 'customer_uuid') ?? get(get(order ?? {}, 'customer') ?? {}, 'uuid') ?? null;
    }

    get enabled() {
        return this.options?.enabled === true;
    }

    get serviceRates() {
        return this.options?.service_rates ?? [];
    }

    get rows() {
        return this.options?.rows ?? [];
    }

    // A heading over nothing to choose is noise: with one rate method, no rows and no attributes, the panel stays out of the way.
    get showPanel() {
        return this.enabled && (this.serviceRates.length > 1 || this.rows.length > 0 || this.optionAttributes.length > 0 || this.services.length > 0);
    }

    get optionAttributes() {
        return (this.options?.attributes ?? []).filter((attribute) => !attribute.service);
    }

    // The yes-or-no attributes the profile offers as services, drawn together as checkboxes.
    get services() {
        return (this.options?.attributes ?? [])
            .filter((attribute) => attribute.service)
            .map((attribute) => ({ ...attribute, priceText: this.prices[attribute.key] ? `+${formatMoney(this.prices[attribute.key].amount, this.prices[attribute.key].currency)}` : null }));
    }

    // The latest answer wins when the customer changes while a request is out.
    async load() {
        const load = ++this.#load;
        let options = null;
        let failure = null;
        try {
            options = await this.ratingApi.orderFormOptions(this.customerUuid);
        } catch (refusal) {
            failure = refusal;
        }
        if (load !== this.#load || this.isDestroying || this.isDestroyed) {
            return;
        }
        this.options = options;
        // A user without the extension's permissions has no panel, which is not an error.
        this.failure = failure?.refused === 'forbidden' ? null : failure;
        if (this.options?.enabled !== true) {
            this.serviceRate = this.row = '';
            this.attributes = {};
        } else {
            const keys = this.serviceRates.map((rate) => rate.key);
            if (!keys.includes(this.serviceRate)) {
                this.serviceRate = keys.length === 1 ? keys[0] : '';
            }
            if (!this.rows.some((row) => row.uuid === this.row)) {
                this.row = '';
            }
        }
        this.write();
    }

    // Run by {{did-update}} when the order's customer changes.
    @action customerChanged() {
        this.load();
    }

    write() {
        const { order } = this.args;
        if (!order) {
            return;
        }
        if (!order.meta || typeof order.meta !== 'object') {
            set(order, 'meta', {});
        }
        // The quote request has no customer of its own, so the customer travels with the inputs.
        const customer = this.customerUuid ? { customer: this.customerUuid } : {};
        const entry = this.enabled ? { service_rate: this.serviceRate || null, row: this.row || null, attributes: { ...this.attributes }, ...customer } : undefined;
        set(order.meta, 'extended_service_rates', entry);
        // Fleet-Ops keeps its quotes across these two changes, and a batch-billed customer must not keep one to buy.
        const asked = entry ? `${entry.customer} ${entry.service_rate}` : null;
        if (asked && this.#asked && asked !== this.#asked) {
            this.rules?.requestServiceQuoteRefresh?.('extended-service-rates.inputs.changed', order);
        }
        this.#asked = asked;
        this.requestPrices();
    }

    // What each service adds to this order, from the server's pricing of the order as it stands. The latest
    // answer wins, and a failed one just leaves the services without a price.
    async loadPrices() {
        const run = ++this.#priced;
        const { order } = this.args;
        if (!order || this.services.length === 0 || !order.meta?.extended_service_rates) {
            this.prices = {};

            return;
        }
        const summary = order.route?.summary ?? order.route?.details?.summary ?? {};
        let prices = {};
        try {
            const answer = await this.ratingApi.servicePrices({
                payload: { entities: order.payload?.entities ? serializeArray(order.payload.entities) : [] },
                distance: summary.totalDistance,
                scheduled_at: order.scheduled_at,
                meta: { extended_service_rates: order.meta.extended_service_rates },
            });
            prices = answer?.prices ?? {};
        } catch {
            prices = {};
        }
        if (run === this.#priced && !this.isDestroying && !this.isDestroyed) {
            this.prices = prices;
        }
    }

    @action setServiceRate(event) {
        this.serviceRate = event.target.value;
        this.serviceRateTouched = true;
        this.write();
    }

    @action setRow(event) {
        this.row = event.target.value;
        this.write();
    }

    @action setAttribute(attribute, event) {
        const { value, checked } = event.target;
        const next = { ...this.attributes };
        if (attribute.type === 'boolean') {
            // an unchecked box is the same as no value, as in the profile
            if (checked) {
                next[attribute.key] = true;
            } else {
                delete next[attribute.key];
            }
        } else if (value === '') {
            delete next[attribute.key];
        } else {
            next[attribute.key] = attribute.type === 'number' ? Number(value) : value;
        }
        this.attributes = next;
        this.write();
    }
}
