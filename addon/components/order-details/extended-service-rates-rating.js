import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { ratingApiFor } from '../../services/rating-api';
import { ratingMessage, refusalText } from '../../utils/rating-text';
import { formatMoney } from '../../utils/money';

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
        return this.failure !== null || ['priced', 'failed', 'skipped'].includes(this.status);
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
