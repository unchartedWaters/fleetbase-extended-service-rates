import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { localPickup, distanceToMeters, defaultWeightUnit, WEIGHT_UNITS } from '../../utils/preview';
import { cancel, debounce } from '@ember/runloop';

// The quote preview: a sample order priced by the real engine (POST admin/preview), for a
// customer with its overrides, rate list row and dated changes, or for the profile's own values.
// Nothing is saved. The pickup is typed in the order's timezone, the profile's scheduling
// timezone unless changed, and the distance in the profile's unit.
// How many customers the picker lists, and how long typing must stop before a search is asked.
const CUSTOMER_CHOICES = 20;
const SEARCH_DELAY = 300;
const LENGTH_UNITS = ['cm', 'mm', 'm', 'in', 'ft', 'yd'];

// Each entity and charge row has an id of its own, so a row keeps its fields while it is typed
// in, and removing one leaves the others as they are.
let lastRowId = 0;

function rowId() {
    lastRowId += 1;

    return lastRowId;
}

function blankEntity(weightUnit) {
    return { id: rowId(), type: '', weight: '', weight_unit: weightUnit, length: '', width: '', height: '', dimensions_unit: 'cm', attributes: {} };
}

function today() {
    const now = new Date();

    return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-');
}

function orNull(text) {
    return text === '' || text === undefined ? null : text;
}

export default class RatingQuotePreviewComponent extends Component {
    weightUnits = WEIGHT_UNITS;
    lengthUnits = LENGTH_UNITS;

    @tracked customer = '';
    @tracked chosen = null;
    @tracked found = null;
    #searched = 0;
    @tracked customerDetails = null;
    @tracked row = '';
    @tracked serviceRate = '';
    // Today at noon, so the pickup is never blank. Change it to test peak-hour or holiday fees.
    @tracked date = today();
    @tracked time = '12:00';
    @tracked timezone;
    @tracked distance = '';
    @tracked attributes = {};
    @tracked entities = [blankEntity(defaultWeightUnit(this.args.definition))];
    @tracked charges = [];
    @tracked chargeErrors = new Set();
    @tracked result = null;
    @tracked refusal = null;
    @tracked rating = false;

    constructor() {
        super(...arguments);
        this.timezone = this.args.definition?.scheduling_timezone ?? 'UTC';
        // With a single rate method there is nothing to choose.
        if (this.serviceRates.length === 1) {
            this.serviceRate = this.serviceRates[0].value;
        }
        if (this.args.initialCustomer) {
            this.chooseCustomer({ target: { value: this.args.initialCustomer } });
        }
    }

    willDestroy(...args) {
        super.willDestroy(...args);
        // eslint-disable-next-line ember/no-runloop -- see searchCustomers
        cancel(this.searchTimer);
    }

    // The customers in the select: the first ones of the profile, or the matches of the search,
    // at most CUSTOMER_CHOICES, and the one chosen even when a later search leaves it out.
    get customerChoices() {
        const list = (this.found ?? this.args.customers ?? []).slice(0, CUSTOMER_CHOICES);

        return this.chosen && !list.some((item) => item.uuid === this.chosen.uuid) ? [this.chosen, ...list] : list;
    }

    @action searchCustomers(event) {
        const text = event.target.value;
        // eslint-disable-next-line ember/no-runloop -- ember-lifeline is not in the 0.9 console, so a runtime engine cannot import it
        this.searchTimer = debounce(this, this.runSearch, text.trim(), SEARCH_DELAY);
    }

    @action searchKey(event) {
        // Enter applies the search; it must not price the order.
        if (event.key === 'Enter') {
            event.preventDefault();
            // eslint-disable-next-line ember/no-runloop -- see searchCustomers
            cancel(this.searchTimer);
            this.runSearch(event.target.value.trim());
        }
    }

    async runSearch(text) {
        const asked = ++this.#searched;
        if (text === '' || !this.args.onSearchCustomers) {
            this.found = null;

            return;
        }
        try {
            const { customers } = await this.args.onSearchCustomers(text);
            if (asked === this.#searched) {
                this.found = customers;
            }
        } catch (refusal) {
            this.refusal = refusal ?? {};
        }
    }

    get definition() {
        return this.args.definition ?? {};
    }

    get currency() {
        return this.args.profile?.currency ?? this.definition.currency;
    }

    get distanceUnit() {
        return this.args.profile?.distance_unit ?? this.definition.distance_unit ?? 'km';
    }

    get serviceRates() {
        return (this.definition.rating_methods ?? []).map((rate) => ({ value: rate.key, label: rate.name ? `${rate.name} (${rate.key})` : rate.key, rate }));
    }

    get chosenRate() {
        return (this.definition.rating_methods ?? []).find((rate) => rate.key === this.serviceRate) ?? null;
    }

    get needsDistance() {
        return this.chosenRate?.method === 'per_meter';
    }

    get rows() {
        const table = this.chosenRate?.rate_structure;
        if (!this.customerDetails || !table) {
            return [];
        }

        return this.customerDetails.rate_lists.flatMap((rateList) =>
            rateList.rows.filter((row) => row.table_key === table).map((row) => ({ value: row.uuid, label: `${rateList.label} · ${row.key_values.join(' · ')}`, problems: row.problems }))
        );
    }

    get showRows() {
        return this.customer !== '' && Boolean(this.chosenRate?.rate_structure);
    }

    get orderAttributes() {
        return (this.definition.attributes ?? []).filter((attribute) => attribute.scope !== 'entity');
    }

    get entityAttributes() {
        return (this.definition.attributes ?? []).filter((attribute) => attribute.scope === 'entity');
    }

    get entityTypes() {
        return (this.definition.entity_types ?? []).map((type) => ({ value: type.key, label: type.name ? `${type.name} (${type.key})` : type.key }));
    }

    get offeredCharges() {
        return (this.definition.manual_charges ?? []).filter((charge) => charge.offered !== false);
    }

    get distanceResult() {
        return distanceToMeters(this.distance, this.distanceUnit);
    }

    get cannotPrice() {
        return this.rating || this.serviceRate === '' || (this.needsDistance && Boolean(this.distanceResult.error)) || this.chargeErrors.size > 0;
    }

    get entityRows() {
        return this.entities.map((entity, index) => ({ id: entity.id, entity, index }));
    }

    get chargeRows() {
        return this.charges.map((charge, index) => ({
            id: charge.id,
            charge,
            index,
            spec: this.offeredCharges.find((offered) => offered.key === charge.key),
        }));
    }

    @action async chooseCustomer(event) {
        this.customer = event.target.value;
        this.chosen = (this.found ?? this.args.customers ?? []).find((item) => item.uuid === this.customer) ?? null;
        this.customerDetails = null;
        this.row = '';
        if (this.customer !== '' && this.args.onLoadCustomer) {
            const chosen = this.customer;
            try {
                const details = await this.args.onLoadCustomer(chosen);
                if (this.customer === chosen) {
                    this.customerDetails = details;
                }
            } catch (refusal) {
                this.refusal = refusal ?? {};
            }
        }
    }

    @action chooseRow(event) {
        this.row = event.target.value;
    }

    @action chooseServiceRate(event) {
        this.serviceRate = event.target.value;
        this.row = '';
    }

    @action setTimezone(value) {
        this.timezone = value;
    }

    @action setText(name, event) {
        this[name] = event.target.value;
    }

    @action setAttribute(attribute, event) {
        this.attributes = { ...this.attributes, [attribute.key]: this.attributeValue(attribute, event) };
    }

    attributeValue(attribute, event) {
        if (attribute.type === 'boolean') {
            return event.target.checked;
        }
        const text = event.target.value;

        return text === '' ? null : text;
    }

    changeEntity(index, changes) {
        this.entities = this.entities.map((entity, position) => (position === index ? { ...entity, ...changes } : entity));
    }

    @action setEntity(index, name, event) {
        this.changeEntity(index, { [name]: event.target.value });
    }

    @action setEntityAttribute(index, attribute, event) {
        const entity = this.entities[index];
        this.changeEntity(index, { attributes: { ...entity.attributes, [attribute.key]: this.attributeValue(attribute, event) } });
    }

    @action addEntity() {
        this.entities = [...this.entities, blankEntity(defaultWeightUnit(this.definition))];
    }

    @action removeEntity(index) {
        this.entities = this.entities.filter((_, position) => position !== index);
    }

    @action addCharge(event) {
        const key = event.target.value;
        if (key !== '') {
            this.charges = [...this.charges, { id: rowId(), key, quantity: '', amount: null }];
            event.target.value = '';
        }
    }

    @action setChargeQuantity(index, event) {
        this.charges = this.charges.map((charge, position) => (position === index ? { ...charge, quantity: event.target.value } : charge));
    }

    @action setChargeAmount(index, amount) {
        this.charges = this.charges.map((charge, position) => (position === index ? { ...charge, amount } : charge));
    }

    @action chargeError(id, failing) {
        const errors = new Set(this.chargeErrors);
        if (failing) {
            errors.add(id);
        } else {
            errors.delete(id);
        }
        this.chargeErrors = errors;
    }

    @action removeCharge(index) {
        const removed = this.charges[index];
        this.charges = this.charges.filter((_, position) => position !== index);
        this.chargeError(removed.id, false);
    }

    request() {
        const input = this.customer === '' ? { profile: this.args.profile?.key } : { customer: this.customer };
        if (this.customer !== '' && this.row !== '') {
            input.row = this.row;
        }
        input.service_rate = this.serviceRate;
        input.pickup_at = localPickup(this.date, this.time);
        input.timezone = this.timezone;
        if (this.needsDistance && this.distanceResult.value !== null) {
            input.distance_meters = this.distanceResult.value;
        }
        input.attributes = Object.fromEntries(Object.entries(this.attributes).filter(([, value]) => value !== null));
        input.entities = this.entities.map((entity) => ({
            type: orNull(entity.type),
            weight: orNull(entity.weight),
            weight_unit: entity.weight_unit,
            length: orNull(entity.length),
            width: orNull(entity.width),
            height: orNull(entity.height),
            dimensions_unit: entity.dimensions_unit,
            attributes: Object.fromEntries(Object.entries(entity.attributes).filter(([, value]) => value !== null)),
        }));
        input.manual_charges = this.charges.map((charge) => ({ key: charge.key, quantity: orNull(charge.quantity), amount: charge.amount }));

        return input;
    }

    @action submit(event) {
        event.preventDefault();

        return this.price();
    }

    @action async price() {
        this.rating = true;
        this.refusal = null;
        this.result = null;
        try {
            this.result = await this.args.onPrice(this.request());
        } catch (refusal) {
            this.refusal = refusal ?? {};
        } finally {
            if (!this.isDestroying && !this.isDestroyed) {
                this.rating = false;
            }
        }
    }
}
