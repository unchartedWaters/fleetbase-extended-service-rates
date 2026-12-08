import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { ratingApiFor } from '../../services/rating-api';
import { ratingMessage, refusalText } from '../../utils/rating-text';
import { formatMoney, decimalToMinor } from '../../utils/money';

// The card on the order details page (registry fleet-ops:component:order:details:after-details,
// which passes @resource, the order) showing how the extension priced the order. The server's
// answer (GET admin/orders/{order}/rating) is { status: priced|failed|skipped|none, quote, problem,
// profile }; "none" renders nothing. A failed read shows its reason with a button to read again,
// except for a user without the extension's permissions, who just has no card.
export default class OrderDetailsExtendedServiceRatesRatingComponent extends Component {
    @service intl;

    @tracked rating = null;
    @tracked refusal = null;
    @tracked failure = null;
    @tracked retrying = false;
    @tracked charges = [];
    @tracked offered = [];
    @tracked choice = '';
    @tracked quantity = '';
    @tracked amount = '';
    @tracked note = '';
    @tracked chargeRefusal = null;
    @tracked chargeBusy = false;

    get failureText() {
        return refusalText(this.intl, this.failure);
    }

    get refusalText() {
        return refusalText(this.intl, this.refusal);
    }

    get total() {
        return formatMoney(this.rating?.quote?.amount, this.rating?.quote?.currency);
    }

    get lines() {
        const { lines, currency } = this.rating?.quote ?? {};

        return (lines ?? []).map((line) => ({ name: line.name, amount: formatMoney(line.amount, currency) }));
    }

    get message() {
        return this.rating?.problem ? ratingMessage(this.intl, this.rating.problem) : this.intl.t(`extended-service-rates.order-rating.${this.status}`);
    }

    constructor(owner, args) {
        super(owner, args);
        // This component renders in Fleet-Ops' page, so it has the host's services and nothing of the engine's.
        this.ratingApi = ratingApiFor(owner);
        this.load();
    }

    get orderId() {
        const { resource } = this.args;

        return resource?.uuid ?? resource?.id ?? null;
    }

    get status() {
        return this.rating?.status ?? 'none';
    }

    get visible() {
        return this.failure !== null || ['priced', 'failed', 'skipped'].includes(this.status) || this.chargesVisible;
    }

    get chargesVisible() {
        return this.offered.length > 0 || this.charges.length > 0;
    }

    get currency() {
        return this.rating?.quote?.currency ?? 'USD';
    }

    // The active charges, each with its price and whether an invoice already carries it.
    get chargeRows() {
        return this.charges
            .filter((charge) => charge.state === 'active')
            .map((charge) => ({ uuid: charge.uuid, name: charge.line_name ?? charge.charge_key, amount: formatMoney(charge.amount, this.currency), billed: Boolean(charge.invoice_uuid) }));
    }

    get chosen() {
        return this.offered.find((charge) => charge.key === this.choice) ?? null;
    }

    get chargeRefusalText() {
        return refusalText(this.intl, this.chargeRefusal);
    }

    // A skip because rating is off or no profile is chosen can be fixed and retried; the other
    // reasons (already purchased, unsupported customer) can't. The reason is the last segment of
    // the problem's key.
    get canRetry() {
        const reason = String(this.rating?.problem?.key ?? '')
            .split('.')
            .pop();

        return this.status === 'failed' || (this.status === 'skipped' && ['disabled', 'no-profile'].includes(reason));
    }

    @action async load() {
        this.failure = null;
        try {
            this.rating = await this.ratingApi.orderRating(this.orderId);
        } catch (refusal) {
            this.failure = refusal?.refused === 'forbidden' ? null : refusal;
        }
        await this.loadCharges();
    }

    // A failed or refused read just leaves the charges section out; the rating above is the card.
    @action async loadCharges() {
        try {
            const answer = await this.ratingApi.orderCharges(this.orderId);
            this.charges = answer?.charges ?? [];
            this.offered = answer?.offered ?? [];
        } catch {
            this.charges = [];
            this.offered = [];
        }
    }

    @action choose(event) {
        this.choice = event.target.value;
        this.quantity = '';
        this.amount = '';
        this.chargeRefusal = null;
    }

    @action setField(field, event) {
        this[field] = event.target.value;
    }

    @action async addCharge() {
        const charge = this.chosen;
        if (charge === null || this.chargeBusy) {
            return;
        }
        const body = { charge_key: charge.key };
        if (charge.quantity) {
            body.quantity = this.quantity.trim();
        }
        if (charge.entered) {
            const parsed = decimalToMinor(this.amount, this.currency);
            if (parsed.error || parsed.value === null) {
                this.chargeRefusal = { refused: 'error', message: this.intl.t('extended-service-rates.console.input.money-invalid') };

                return;
            }
            body.amount = parsed.value;
        }
        if (this.note.trim() !== '') {
            body.note = this.note.trim();
        }
        this.chargeBusy = true;
        this.chargeRefusal = null;
        try {
            await this.ratingApi.addOrderCharge(this.orderId, body);
            this.choice = '';
            this.quantity = '';
            this.amount = '';
            this.note = '';
            await this.loadCharges();
        } catch (refusal) {
            this.chargeRefusal = refusal;
        } finally {
            this.chargeBusy = false;
        }
    }

    @action async removeCharge(uuid) {
        this.chargeRefusal = null;
        try {
            await this.ratingApi.removeCharge(uuid);
            await this.loadCharges();
        } catch (refusal) {
            this.chargeRefusal = refusal;
        }
    }

    @action async retry() {
        if (this.retrying) {
            return;
        }
        this.retrying = true;
        this.refusal = null;
        try {
            this.rating = await this.ratingApi.retryOrderRating(this.orderId);
        } catch (refusal) {
            this.refusal = refusal;
        } finally {
            this.retrying = false;
        }
    }
}
